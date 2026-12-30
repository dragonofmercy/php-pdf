<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Golden;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Form\SignatureField;
use DragonOfMercy\PhpPdf\PdfEditor;
use DragonOfMercy\PhpPdf\Reader\DictReader;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Signature\SignatureAppearance;
use DragonOfMercy\PhpPdf\Signature\SigningCertificate;
use DragonOfMercy\PhpPdf\Tests\Support\TestCertificate;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class PdfSignExistingTest extends TestCase
{
    private function sourcePdf(): string
    {
        $doc = new Document();
        $doc->addPage();
        return $doc->output();
    }

    /** @return array{0: SigningCertificate, 1: string} */
    private function cred(): array
    {
        $gen = TestCertificate::generate();
        return [SigningCertificate::fromPkcs12Bytes($gen['p12'], $gen['password']), $gen['certPem']];
    }

    private function assertSignatureVerifies(string $openssl, string $bytes, string $certPem): void
    {
        if (preg_match('~/ByteRange \[0 (\d{10}) (\d{10}) (\d{10})\]~', $bytes, $m) !== 1) {
            self::fail('ByteRange not found');
        }
        $a = (int) $m[1];
        $start2 = (int) $m[2];
        $len2 = (int) $m[3];
        $signed = substr($bytes, 0, $a) . substr($bytes, $start2, $len2);
        $der = hex2bin(substr($bytes, $a + 1, ($start2 - 1) - ($a + 1)));
        self::assertNotFalse($der);
        $derF = (string) tempnam(sys_get_temp_dir(), 'der');
        $cntF = (string) tempnam(sys_get_temp_dir(), 'cnt');
        $crtF = (string) tempnam(sys_get_temp_dir(), 'crt');
        try {
            file_put_contents($derF, $der);
            file_put_contents($cntF, $signed);
            file_put_contents($crtF, $certPem);
            $p = new Process([$openssl, 'cms', '-verify', '-binary', '-inform', 'DER',
                '-in', $derF, '-content', $cntF, '-certfile', $crtF, '-noverify']);
            $p->run();
            self::assertSame(0, $p->getExitCode(), 'cms verify failed: ' . $p->getErrorOutput());
        } finally {
            @unlink($derF); @unlink($cntF); @unlink($crtF);
        }
    }

    public function testSignOpenedPdfCreatesVerifiableSignature(): void
    {
        $openssl = (new ExecutableFinder())->find('openssl');
        if ($openssl === null || !function_exists('openssl_cms_sign')) {
            self::markTestSkipped('openssl unavailable');
        }
        $source = $this->sourcePdf();
        [$cred, $certPem] = $this->cred();
        $pdf = PdfEditor::fromBytes($source);
        $pdf->sign($cred, field: 'SignatureExisting', reason: 'Approved');
        $bytes = $pdf->output();

        self::assertSame($source, substr($bytes, 0, strlen($source)), 'source preserved verbatim');
        self::assertStringContainsString('/FT /Sig', $bytes);
        self::assertStringContainsString('/SigFlags 3', $bytes);
        $this->assertSignatureVerifies($openssl, $bytes, $certPem);
    }

    public function testAddSignatureAutoNames(): void
    {
        if (!function_exists('openssl_pkcs12_read')) {
            self::markTestSkipped('openssl unavailable');
        }
        [$cred] = $this->cred();
        $pdf = PdfEditor::fromBytes($this->sourcePdf());
        self::assertSame($pdf, $pdf->addSignature($cred));
    }

    #[DataProvider('signingPaths')]
    public function testNonAsciiSignatureTextIsReadableAndStillVerifies(string $path): void
    {
        $openssl = (new ExecutableFinder())->find('openssl');
        if ($openssl === null || !function_exists('openssl_cms_sign')) {
            self::markTestSkipped('openssl unavailable');
        }
        [$cred, $certPem] = $this->cred();
        $expected = [
            'Reason' => "Approuv\u{E9}",
            'Location' => "Gen\u{E8}ve \u{4E2D}",
            'ContactInfo' => "Zo\u{E9}",
        ];
        [$reason, $location, $contact] = array_values($expected);
        $field = "Signature approuv\u{E9}e";

        if ($path === 'generated document') {
            $signer = new Document();
            $signer->addPage()->field(SignatureField::visible(20, 20, 80, 20, name: $field));
            $signer->sign($cred, $field, $reason, $location, $contact);
        } else {
            $signer = PdfEditor::fromBytes($this->sourcePdf());
            $signer->sign($cred, $field, $reason, $location, $contact, appearance: $path === 'opened PDF, visible'
                ? new SignatureAppearance(0, 20.0, 20.0, 120.0, 40.0, 'Signed')
                : null);
        }
        $bytes = $signer->output();

        $this->assertSignatureVerifies($openssl, $bytes, $certPem);
        $reader = PdfReader::fromBytes($bytes);
        $acroForm = DictReader::dictionary($reader->catalog(), 'AcroForm', $reader->resolve(...));
        self::assertNotNull($acroForm);
        $fieldRef = DictReader::array($acroForm, 'Fields', $reader->resolve(...))?->elements()[0] ?? self::fail('No signature field');
        $fieldDict = $reader->resolve($fieldRef);
        self::assertInstanceOf(Dictionary::class, $fieldDict);
        $signature = DictReader::dictionary($fieldDict, 'V', $reader->resolve(...));
        self::assertNotNull($signature);
        self::assertStringStartsWith("\xFE\xFF", DictReader::stringBytes($fieldDict->get(Name::of('T'))) ?? '');
        self::assertSame($field, DictReader::decodeText($fieldDict->get(Name::of('T'))));
        foreach ($expected as $key => $text) {
            self::assertStringStartsWith("\xFE\xFF", DictReader::stringBytes($signature->get(Name::of($key))) ?? '', $key);
            self::assertSame($text, DictReader::decodeText($signature->get(Name::of($key))));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function signingPaths(): iterable
    {
        yield 'generated document' => ['generated document'];
        yield 'opened PDF, invisible' => ['opened PDF, invisible'];
        yield 'opened PDF, visible' => ['opened PDF, visible'];
    }
}
