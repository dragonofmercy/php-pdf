<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Signature\Ltv;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Signature\Asn1\CertificateFields;
use DragonOfMercy\PhpPdf\Signature\Asn1\OcspRequestBuilder;
use DragonOfMercy\PhpPdf\Signature\Ltv\CertificateChain;
use DragonOfMercy\PhpPdf\Signature\Ltv\HttpOcspValidationDataSource;
use DragonOfMercy\PhpPdf\Signature\Ltv\OcspClient;
use DragonOfMercy\PhpPdf\Tests\Support\TestCertificate;
use DragonOfMercy\PhpPdf\Tests\Support\TestPki;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class HttpOcspValidationDataSourceTest extends TestCase
{
    public function testCollectsCertsAndOcspResponse(): void
    {
        $pki = TestPki::issueWithOcsp();
        if ($pki === null) {
            self::markTestSkipped('openssl CLI unavailable');
        }
        $seenUrl = null;
        $stub = new class ($seenUrl) implements OcspClient {
            public function __construct(public ?string &$seenUrl) {}
            public function request(string $ocspUrl, string $derRequest): string
            {
                $this->seenUrl = $ocspUrl;
                return "\x30\x03\x0A\x01\x00";
            }
        };
        $source = new HttpOcspValidationDataSource($stub);

        $material = $source->collect([$pki['leafPem'], $pki['rootPem']]);

        self::assertSame('http://ocsp.example.com/', $seenUrl);
        self::assertSame([], $material->crls);
        self::assertCount(1, $material->ocsps);
        self::assertSame("\x30\x03\x0A\x01\x00", $material->ocsps[0]);
        self::assertSame(
            [CertificateChain::pemToDer($pki['leafPem']), CertificateChain::pemToDer($pki['rootPem'])],
            $material->certificates,
        );
    }

    public function testThrowsWhenLeafHasNoAia(): void
    {
        $pki = TestPki::issueWithCrl();
        if ($pki === null) {
            self::markTestSkipped('openssl CLI unavailable');
        }
        $stub = new class implements OcspClient {
            public function request(string $ocspUrl, string $derRequest): string
            {
                return 'unused';
            }
        };
        $source = new HttpOcspValidationDataSource($stub);

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('no OCSP responder URL');
        $source->collect([$pki['leafPem'], $pki['rootPem']]);
    }

    public function testPairsCertificateWithItsIssuerWhateverTheChainOrder(): void
    {
        $pki = $this->pki();
        $unrelated = TestCertificate::generate()['certPem'];
        $expected = OcspRequestBuilder::build(
            CertificateChain::pemToDer($pki['leafPem']),
            CertificateChain::pemToDer($pki['rootPem']),
        );

        foreach ([[$pki['leafPem'], $unrelated, $pki['rootPem']], [$pki['rootPem'], $pki['leafPem']]] as $chain) {
            $client = $this->client("\x30\x03\x0A\x01\x00");
            (new HttpOcspValidationDataSource($client))->collect($chain);
            self::assertSame([$expected], $client->requests);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function keyTypes(): iterable
    {
        yield 'RSA' => [['-newkey', 'rsa:2048']];
        yield 'EC' => [['-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1']];
    }

    /** @param list<string> $keyOptions */
    #[DataProvider('keyTypes')]
    public function testIgnoresAuthorityWithTheIssuerNameButAnotherKey(array $keyOptions): void
    {
        $pki = $this->pki();
        $rootDer = CertificateChain::pemToDer($pki['rootPem']);
        $namesake = (new Process(['openssl', 'req', '-x509', '-new', ...$keyOptions, '-nodes', '-keyout', $pki['dir'] . '/namesake.key',
            '-subj', '/CN=phppdf test root', '-config', $pki['dir'] . '/ca.cnf']))->mustRun()->getOutput();
        self::assertSame(
            CertificateFields::fromDer($rootDer)->subjectNameDer(),
            CertificateFields::fromDer(CertificateChain::pemToDer($namesake))->subjectNameDer(),
        );

        $client = $this->client("\x30\x03\x0A\x01\x00");
        $source = new HttpOcspValidationDataSource($client);
        $source->collect([$pki['leafPem'], $namesake, $pki['rootPem']]);
        self::assertSame([OcspRequestBuilder::build(CertificateChain::pemToDer($pki['leafPem']), $rootDer)], $client->requests);

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('has no issuer in chain');
        $source->collect([$pki['leafPem'], $namesake]);
    }

    public function testThrowsWhenIssuerIsNotInChain(): void
    {
        $pki = $this->pki();
        $client = $this->client("\x30\x03\x0A\x01\x00");

        $this->expectException(PdfException::class);
        $this->expectExceptionMessageMatches('~serial [0-9a-f]+ has no issuer in chain~');
        (new HttpOcspValidationDataSource($client))->collect([$pki['leafPem'], TestCertificate::generate()['certPem']]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unusableResponses(): iterable
    {
        yield 'unauthorized' => ["\x30\x03\x0A\x01\x06", 'status 6'];
        yield 'empty sequence' => ["\x30\x00", 'not an OCSP response'];
        yield 'status outside the sequence' => ["\x30\x00\x0A\x01\x00", 'not an OCSP response'];
        yield 'empty status' => ["\x30\x02\x0A\x00", 'not an OCSP response'];
        yield 'html page' => ['<html><body>' . str_repeat('x', 200) . '</body></html>', 'not an OCSP response'];
    }

    #[DataProvider('unusableResponses')]
    public function testRejectsUnusableResponse(string $response, string $message): void
    {
        $pki = $this->pki();

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage($message);
        (new HttpOcspValidationDataSource($this->client($response)))->collect([$pki['leafPem'], $pki['rootPem']]);
    }

    /** @return array{rootPem: string, leafPem: string, ocspSignerPem: string, leafP12: string, password: string, ocspResponseDer: string, dir: string} */
    private function pki(): array
    {
        return TestPki::issueWithOcsp() ?? self::markTestSkipped('openssl CLI unavailable');
    }

    /** @return OcspClient&object{requests: list<string>} */
    private function client(string $response): OcspClient
    {
        return new class ($response) implements OcspClient {
            /** @var list<string> */
            public array $requests = [];
            public function __construct(private readonly string $response) {}
            public function request(string $ocspUrl, string $derRequest): string
            {
                $this->requests[] = $derRequest;
                return $this->response;
            }
        };
    }
}
