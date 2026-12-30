<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Signature\Ltv;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Signature\Ltv\HttpOcspClient;
use DragonOfMercy\PhpPdf\Tests\Support\FakeHttp;
use PHPUnit\Framework\TestCase;

final class HttpOcspClientTest extends TestCase
{
    protected function tearDown(): void
    {
        FakeHttp::$response = null;
    }

    public function testRejectsNonHttpUrl(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('OCSP URL must be http(s)');
        (new HttpOcspClient())->request('ftp://ocsp.example.com/', "\x30\x00");
    }

    public function testStreamTransportDoesNotFollowRedirects(): void
    {
        FakeHttp::$response = ['body' => 'reply', 'statusLine' => 'HTTP/1.1 200 OK'];

        // Private: only reached when ext-curl is missing.
        $result = (new \ReflectionMethod(HttpOcspClient::class, 'postStream'))->invoke(new HttpOcspClient(), 'http://ocsp.example.com/', 'request', []);

        self::assertSame('reply', $result);
        self::assertIsArray(FakeHttp::$options['http']);
        self::assertSame(0, FakeHttp::$options['http']['follow_location'] ?? null);
    }
}
