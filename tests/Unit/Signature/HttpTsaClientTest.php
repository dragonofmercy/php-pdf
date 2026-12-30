<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Signature;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Signature\Asn1\Der;
use DragonOfMercy\PhpPdf\Signature\HttpTsaClient;
use DragonOfMercy\PhpPdf\Signature\TsaHashAlgorithm;
use DragonOfMercy\PhpPdf\Tests\Support\FakeHttp;
use PHPUnit\Framework\TestCase;

final class HttpTsaClientTest extends TestCase
{
    protected function tearDown(): void
    {
        FakeHttp::$response = null;
    }

    public function testRejectsNonHttpUrl(): void
    {
        $client = new HttpTsaClient('ftp://example.invalid/tsr', null);
        $this->expectException(PdfException::class);
        $this->expectExceptionMessageMatches('~http~i');
        $client->timestamp(hash('sha256', 'x', true), TsaHashAlgorithm::SHA256->oid());
    }

    public function testReturnsTokenMatchingTheRequest(): void
    {
        // The nonce is random: enough rounds to cover a first byte with the high bit set and clear.
        for ($i = 0; $i < 64; $i++) {
            $token = '';
            $client = $this->client(function (string $request) use (&$token): string {
                [$imprint, $nonce] = $this->imprintAndNonce($request);
                $token = $this->token($imprint, $nonce);
                return $this->granted($token);
            });

            $result = $client->timestamp(hash('sha256', 'x', true), TsaHashAlgorithm::SHA256->oid());

            self::assertSame($token, $result);
        }
    }

    public function testAcceptsTokenThatOmitsTheHashAlgorithmNullParameters(): void
    {
        $token = '';
        $client = $this->client(function (string $request) use (&$token): string {
            $imprint = Der::sequence(
                Der::sequence(Der::oid(TsaHashAlgorithm::SHA256->oid())),
                Der::octetString(hash('sha256', 'x', true)),
            );
            $token = $this->token($imprint, $this->imprintAndNonce($request)[1]);
            return $this->granted($token);
        });

        $result = $client->timestamp(hash('sha256', 'x', true), TsaHashAlgorithm::SHA256->oid());

        self::assertSame($token, $result);
    }

    public function testStreamTransportDoesNotFollowRedirects(): void
    {
        FakeHttp::$response = ['body' => 'reply', 'statusLine' => 'HTTP/1.1 200 OK'];

        // Private: only reached when ext-curl is missing.
        $result = (new \ReflectionMethod(HttpTsaClient::class, 'postStream'))->invoke(new HttpTsaClient('https://tsa.example.com/tsr', null), 'request', []);

        self::assertSame('reply', $result);
        self::assertIsArray(FakeHttp::$options['http']);
        self::assertSame(0, FakeHttp::$options['http']['follow_location'] ?? null);
    }

    public function testRejectsTokenForAnotherImprint(): void
    {
        $client = $this->client(function (string $request): string {
            [$imprint, $nonce] = $this->imprintAndNonce($request);
            $other = str_replace(hash('sha256', 'x', true), hash('sha256', 'y', true), $imprint);
            return $this->granted($this->token($other, $nonce));
        });

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('does not cover the requested digest ' . hash('sha256', 'x'));
        $client->timestamp(hash('sha256', 'x', true), TsaHashAlgorithm::SHA256->oid());
    }

    public function testRejectsTokenForAnotherNonce(): void
    {
        $client = $this->client(function (string $request): string {
            return $this->granted($this->token($this->imprintAndNonce($request)[0], Der::integer(42)));
        });

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('does not contain the requested nonce');
        $client->timestamp(hash('sha256', 'x', true), TsaHashAlgorithm::SHA256->oid());
    }

    /** @param \Closure(string): string $transport */
    private function client(\Closure $transport): HttpTsaClient
    {
        return new HttpTsaClient('https://tsa.example.com/tsr', null, transport: $transport);
    }

    /** @return array{string, string} the messageImprint and nonce TLVs of a TimeStampReq */
    private function imprintAndNonce(string $request): array
    {
        $version = Der::readHeader($request, Der::readHeader($request, 0)['valueStart']);
        $imprint = Der::readHeader($request, $version['end']);
        $nonce = Der::readHeader($request, $imprint['end']);
        self::assertSame(0x02, $nonce['tag']);
        return [
            substr($request, $imprint['start'], $imprint['end'] - $imprint['start']),
            substr($request, $nonce['start'], $nonce['end'] - $nonce['start']),
        ];
    }

    private function token(string $imprintDer, string $nonceDer): string
    {
        $tstInfo = Der::sequence(Der::integer(1), Der::oid('1.2.3.4.1'), $imprintDer, Der::integer(1), $nonceDer);
        return Der::sequence(
            Der::oid('1.2.840.113549.1.7.2'),
            Der::contextConstructed(0, Der::sequence(Der::integer(3), Der::octetString($tstInfo))),
        );
    }

    private function granted(string $token): string
    {
        return Der::sequence(Der::sequence(Der::integer(0)), $token);
    }
}
