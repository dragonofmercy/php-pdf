<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Document;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\PdfA\AFRelationship;
use DragonOfMercy\PhpPdf\PdfA\PdfALevel;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Signature\SigningCertificate;
use DragonOfMercy\PhpPdf\Tests\Support\TestCertificate;
use DragonOfMercy\PhpPdf\Unit;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\HexString;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use DragonOfMercy\PhpPdf\Writer\Object\PdfString;
use PHPUnit\Framework\TestCase;

final class AttachFileTest extends TestCase
{
    private const string FONTS_DIR = __DIR__ . '/../../Golden/assets/fonts';

    public function testAttachFileIsFluent(): void
    {
        $doc = new Document();
        self::assertSame($doc, $doc->attachFile('<x/>', 'a.xml', mime: 'text/xml'));
    }

    public function testA2RejectsAttachment(): void
    {
        if (!is_file(self::FONTS_DIR . '/FreeSans.ttf')) {
            self::markTestSkipped('FreeSans fixtures absent');
        }
        $doc = new Document(Unit::PT);
        $doc->registerFontFamily('FS', regular: self::FONTS_DIR . '/FreeSans.ttf');
        $page = $doc->addPage();
        $page->setFont(Font::custom('FS'), 12);
        $page->text(50, 50, 'x');
        $doc->attachFile('<x/>', 'a.xml', mime: 'text/xml');
        $doc->enablePdfA(PdfALevel::A2B);

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('forbids embedded files');
        $doc->output();
    }

    public function testA3DoesNotThrow(): void
    {
        if (!is_file(self::FONTS_DIR . '/FreeSans.ttf')) {
            self::markTestSkipped('FreeSans fixtures absent');
        }
        $doc = new Document(Unit::PT);
        $doc->registerFontFamily('FS', regular: self::FONTS_DIR . '/FreeSans.ttf');
        $page = $doc->addPage();
        $page->setFont(Font::custom('FS'), 12);
        $page->text(50, 50, 'x');
        $doc->attachFile('<invoice/>', 'factur-x.xml', mime: 'text/xml');
        $doc->enablePdfA(PdfALevel::A3B);

        // Should not throw (full /AF emission is verified in a later task / golden test).
        $bytes = $doc->output();
        self::assertStringContainsString('<pdfaid:part>3</pdfaid:part>', $bytes);
    }

    public function testA3EmitsEmbeddedFileStructures(): void
    {
        if (!is_file(self::FONTS_DIR . '/FreeSans.ttf')) {
            self::markTestSkipped('FreeSans fixtures absent');
        }
        $doc = new \DragonOfMercy\PhpPdf\Document(\DragonOfMercy\PhpPdf\Unit::PT);
        $doc->registerFontFamily('FS', regular: self::FONTS_DIR . '/FreeSans.ttf');
        $page = $doc->addPage();
        $page->setFont(\DragonOfMercy\PhpPdf\Font::custom('FS'), 12);
        $page->text(50, 50, 'x');
        $doc->attachFile('<invoice/>', 'factur-x.xml', \DragonOfMercy\PhpPdf\PdfA\AFRelationship::Data, 'text/xml', 'Invoice');
        $doc->enablePdfA(\DragonOfMercy\PhpPdf\PdfA\PdfALevel::A3B);

        $bytes = $doc->output();
        self::assertStringContainsString('/AF', $bytes);
        self::assertStringContainsString('/EmbeddedFiles', $bytes);
        self::assertStringContainsString('/Type /Filespec', $bytes);
        self::assertStringContainsString('/Type /EmbeddedFile', $bytes);
        self::assertStringContainsString('/OutputIntents', $bytes);
    }

    public function testAttachmentSurvivesEncryption(): void
    {
        $doc = $this->documentWithTwoAttachments();
        $doc->encryption()->userPassword('user')->ownerPassword('owner');

        $bytes = $doc->output();

        self::assertStringNotContainsString('HELLO', $bytes);
        $this->assertAttachmentsReadable(PdfReader::fromBytes($bytes, 'user'));
    }

    public function testAttachmentSurvivesAppendedSignature(): void
    {
        if (!function_exists('openssl_pkcs12_read')) {
            self::markTestSkipped('openssl unavailable');
        }
        $gen = TestCertificate::generate();
        $doc = $this->documentWithTwoAttachments();
        $doc->addSignature(SigningCertificate::fromPkcs12Bytes($gen['p12'], $gen['password']));

        $this->assertAttachmentsReadable(PdfReader::fromBytes($doc->output()));
    }

    private function documentWithTwoAttachments(): Document
    {
        $doc = new Document();
        $doc->addPage();
        $doc->attachFile('HELLO', 'a.txt', mime: 'text/plain');
        $doc->attachFile('WORLD', 'b.txt', mime: 'text/plain');
        return $doc;
    }

    private function assertAttachmentsReadable(PdfReader $reader): void
    {
        $catalog = $reader->catalog();
        $af = $reader->resolve($catalog->get(Name::of('AF')) ?? self::fail('No /AF in catalog'));
        self::assertInstanceOf(PdfArray::class, $af);
        self::assertCount(2, $af->elements());

        $tree = $this->dictEntry($reader, $this->dictEntry($reader, $catalog, 'Names'), 'EmbeddedFiles');
        $names = $reader->resolve($tree->get(Name::of('Names')) ?? self::fail('No /Names in the name tree'));
        self::assertInstanceOf(PdfArray::class, $names);

        $found = [];
        foreach (array_chunk($names->elements(), 2) as [$name, $ref]) {
            $filespec = $reader->resolve($ref);
            self::assertInstanceOf(Dictionary::class, $filespec);
            $stream = $reader->resolve(
                $this->dictEntry($reader, $filespec, 'EF')->get(Name::of('F')) ?? self::fail('No /F in /EF'),
            );
            self::assertInstanceOf(ReadStream::class, $stream);
            $content = $reader->decodeStream($stream);
            $checkSum = $this->dictEntry($reader, $stream->dict, 'Params')->get(Name::of('CheckSum'));
            self::assertSame(md5($content, true), $this->stringBytes($checkSum));
            $found[$this->stringBytes($name)] = $content;
        }
        self::assertSame(['a.txt' => 'HELLO', 'b.txt' => 'WORLD'], $found);
    }

    private function dictEntry(PdfReader $reader, Dictionary $dict, string $key): Dictionary
    {
        $value = $reader->resolve($dict->get(Name::of($key)) ?? self::fail("No /{$key} entry"));
        self::assertInstanceOf(Dictionary::class, $value);
        return $value;
    }

    private function stringBytes(?PdfObject $value): string
    {
        if ($value instanceof HexString) {
            return (string) hex2bin($value->hex());
        }
        self::assertInstanceOf(PdfString::class, $value);
        return $value->value();
    }
}
