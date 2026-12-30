<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Signature\Ltv;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Signature\Ltv\HttpCrlValidationDataSource;
use DragonOfMercy\PhpPdf\Tests\Support\FakeHttp;
use DragonOfMercy\PhpPdf\Tests\Support\TestPki;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HttpCrlValidationDataSourceTest extends TestCase
{
    protected function tearDown(): void
    {
        FakeHttp::$response = null;
        FakeHttp::$redirects = [];
        FakeHttp::$urls = [];
    }

    public function testFetchesFirstHttpUrlAndIgnoresOtherSchemes(): void
    {
        $pki = $this->pki('URI:ldap://ldap.example.com/cn=ca, URI:file:///etc/passwd, URI:http://crl.example.com/a.crl, URI:http://crl.example.com/b.crl');
        $urls = [];
        $source = new HttpCrlValidationDataSource(static function (string $url) use (&$urls, $pki): string {
            $urls[] = $url;
            return $pki['crlDer'];
        });

        $material = $source->collect([$pki['leafPem'], $pki['rootPem']]);

        self::assertSame(['http://crl.example.com/a.crl'], $urls);
        self::assertCount(2, $material->certificates);
        self::assertSame([$pki['crlDer']], $material->crls);
    }

    public function testNeverReadsLocalFileNamedByCertificate(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'crl');
        try {
            file_put_contents($file, "\x30\x00");
            $pki = $this->pki('URI:file:///' . ltrim(str_replace('\\', '/', $file), '/'));

            $this->expectException(PdfException::class);
            $this->expectExceptionMessage("no http(s) CRL distribution point, got 'file:///");
            (new HttpCrlValidationDataSource())->collect([$pki['leafPem'], $pki['rootPem']]);
        } finally {
            @unlink($file);
        }
    }

    public function testConvertsPemCrlToDer(): void
    {
        $pki = $this->pki();
        $pem = "-----BEGIN X509 CRL-----\n" . chunk_split(base64_encode($pki['crlDer']), 64, "\n") . "-----END X509 CRL-----\n";

        $material = (new HttpCrlValidationDataSource(static fn(string $url): string => $pem))
            ->collect([$pki['leafPem'], $pki['rootPem']]);

        self::assertSame([$pki['crlDer']], $material->crls);
    }

    /** @return iterable<string, array{string}> */
    public static function nonCrlBodies(): iterable
    {
        yield 'html page' => ['<!DOCTYPE html><html><body>Not here</body></html>'];
        yield 'empty body' => [''];
        yield 'PEM armor around something else' => ["-----BEGIN X509 CRL-----\n" . base64_encode('hello') . "\n-----END X509 CRL-----\n"];
    }

    #[DataProvider('nonCrlBodies')]
    public function testRejectsBodyThatIsNotACrl(string $body): void
    {
        $pki = $this->pki();
        $source = new HttpCrlValidationDataSource(static fn(string $url): string => $body);

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('http://crl.example.com/leaf.crl is not a CRL');
        $source->collect([$pki['leafPem'], $pki['rootPem']]);
    }

    public function testDefaultFetchLeavesRedirectsToTheClass(): void
    {
        $pki = $this->pki();
        FakeHttp::$response = ['body' => $pki['crlDer'], 'statusLine' => 'HTTP/1.1 200 OK'];

        $material = (new HttpCrlValidationDataSource())->collect([$pki['leafPem'], $pki['rootPem']]);

        self::assertSame([$pki['crlDer']], $material->crls);
        self::assertSame(['http' => ['timeout' => 10, 'follow_location' => 0]], FakeHttp::$options);
    }

    /** @return iterable<string, array{string, string}> */
    public static function followedRedirects(): iterable
    {
        yield 'absolute' => ['https://cdn.example.com/x.crl', 'https://cdn.example.com/x.crl'];
        yield 'other host, same scheme' => ['//cdn.example.com/x.crl', 'http://cdn.example.com/x.crl'];
        yield 'absolute path' => ['/new/x.crl', 'http://crl.example.com/new/x.crl'];
        yield 'relative path' => ['x.crl', 'http://crl.example.com/x.crl'];
    }

    #[DataProvider('followedRedirects')]
    public function testDefaultFetchFollowsHttpRedirects(string $location, string $target): void
    {
        $pki = $this->pki();
        FakeHttp::$response = ['body' => $pki['crlDer'], 'statusLine' => 'HTTP/1.1 200 OK'];
        FakeHttp::$redirects = ['http://crl.example.com/leaf.crl' => $location];

        $material = (new HttpCrlValidationDataSource())->collect([$pki['leafPem'], $pki['rootPem']]);

        self::assertSame([$pki['crlDer']], $material->crls);
        self::assertSame(['http://crl.example.com/leaf.crl', $target], FakeHttp::$urls);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function refusedRedirects(): iterable
    {
        yield 'local file' => ['file:///etc/passwd', "redirected to 'file:///etc/passwd', which is not http(s)", 1];
        yield 'stream wrapper' => ['php://stdin', "redirected to 'php://stdin', which is not http(s)", 1];
        yield 'loop' => ['http://crl.example.com/leaf.crl', 'more than 5 redirects', 6];
    }

    #[DataProvider('refusedRedirects')]
    public function testDefaultFetchRefusesUnsafeRedirects(string $location, string $message, int $requests): void
    {
        $pki = $this->pki();
        FakeHttp::$response = ['body' => $pki['crlDer'], 'statusLine' => 'HTTP/1.1 200 OK'];
        FakeHttp::$redirects = ['http://crl.example.com/leaf.crl' => $location];

        try {
            (new HttpCrlValidationDataSource())->collect([$pki['leafPem'], $pki['rootPem']]);
            self::fail('The redirect was followed');
        } catch (PdfException $e) {
            self::assertSame("Failed to fetch CRL from http://crl.example.com/leaf.crl: {$message}", $e->getMessage());
        }
        self::assertCount($requests, FakeHttp::$urls);
    }

    public function testDefaultFetchRejectsRedirectWithoutTarget(): void
    {
        $pki = $this->pki();
        FakeHttp::$response = ['body' => $pki['crlDer'], 'statusLine' => 'HTTP/1.1 302 Found'];

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Failed to fetch CRL from http://crl.example.com/leaf.crl');
        (new HttpCrlValidationDataSource())->collect([$pki['leafPem'], $pki['rootPem']]);
    }

    /** @return array{rootPem: string, leafPem: string, leafP12: string, password: string, crlDer: string, dir: string} */
    private function pki(string $crlUrls = 'URI:http://crl.example.com/leaf.crl'): array
    {
        return TestPki::issueWithCrl($crlUrls) ?? self::markTestSkipped('openssl CLI unavailable');
    }
}
