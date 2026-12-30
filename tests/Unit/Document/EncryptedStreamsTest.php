<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Document;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\PdfEditor;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Tests\Support\Qpdf;
use DragonOfMercy\PhpPdf\Tests\Support\TestImageFactory;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\HexString;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Streams of an encrypted document must decrypt back to what was written.
 */
final class EncryptedStreamsTest extends TestCase
{
    private const string FONTS_DIR = __DIR__ . '/../../Golden/assets/fonts';

    private ?string $paletteFile = null;

    /**
     * @return iterable<string, array{string, string, non-empty-string}>
     */
    public static function fonts(): iterable
    {
        yield 'TrueType' => ['FreeSans.ttf', 'FontFile2', "\x00\x01\x00\x00"];
        yield 'OpenType CFF' => ['IBMPlexSans-Regular.otf', 'FontFile3', 'OTTO'];
    }

    /**
     * @param non-empty-string $header
     */
    #[DataProvider('fonts')]
    public function testEmbeddedFontIsReadableAfterDecryption(string $file, string $fontFileKey, string $header): void
    {
        $reader = PdfReader::fromBytes($this->encryptedDocumentWithFont($file), 'user');

        $fontFiles = $this->streamsReferencedBy($reader, $fontFileKey);
        self::assertCount(1, $fontFiles);
        self::assertStringStartsWith($header, $fontFiles[0]);

        $cmaps = $this->streamsReferencedBy($reader, 'ToUnicode');
        self::assertCount(1, $cmaps);
        self::assertStringContainsString('begincmap', $cmaps[0]);
    }

    #[DataProvider('fonts')]
    public function testEncryptedDocumentWithFontPassesQpdfCheck(string $file): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phppdf');
        self::assertIsString($path);
        try {
            file_put_contents($path, $this->encryptedDocumentWithFont($file));
            Qpdf::assertCheck($path, 'user');
        } finally {
            unlink($path);
        }
    }

    public function testPaletteImageKeepsItsColorsAfterEncryption(): void
    {
        $doc = new Document();
        $doc->addPage()->image($this->palettePngFile(), 10, 10, w: 20);
        $doc->encryption()->userPassword('user')->ownerPassword('owner');

        self::assertSame(["\xFF\x00\x00\x00\xFF\x00"], $this->palettes(PdfReader::fromBytes($doc->output(), 'user')));
    }

    public function testPaletteImageAddedToAnEncryptedPdfKeepsItsColors(): void
    {
        $doc = new Document();
        $doc->addPage();
        $doc->encryption()->userPassword('user')->ownerPassword('owner');

        $editor = PdfEditor::fromBytes($doc->output(), 'user');
        $editor->appendPage()->image($this->palettePngFile(), 10, 10, w: 20);

        self::assertSame(["\xFF\x00\x00\x00\xFF\x00"], $this->palettes(PdfReader::fromBytes($editor->output(), 'user')));
    }

    protected function tearDown(): void
    {
        if ($this->paletteFile !== null) {
            unlink($this->paletteFile);
        }
    }

    private function palettePngFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'phppdf');
        self::assertIsString($path);
        file_put_contents($path, TestImageFactory::pngPalette());
        return $this->paletteFile = $path;
    }

    private function encryptedDocumentWithFont(string $file): string
    {
        $path = self::FONTS_DIR . '/' . $file;
        if (!is_file($path)) {
            self::markTestSkipped("{$file} absent");
        }
        $doc = new Document();
        $doc->registerFontFamily('F', regular: $path);
        $page = $doc->addPage();
        $page->setFont(Font::custom('F'), 12);
        $page->text(20, 20, 'Hello');
        $doc->encryption()->userPassword('user')->ownerPassword('owner');
        return $doc->output();
    }

    /**
     * @return list<string> decoded streams found under $key in any dictionary object
     */
    private function streamsReferencedBy(PdfReader $reader, string $key): array
    {
        $found = [];
        for ($n = 1; $n <= $reader->maxObjectNumber(); $n++) {
            $object = $reader->object($n);
            $ref = $object instanceof Dictionary ? $object->get(Name::of($key)) : null;
            if ($ref !== null) {
                $stream = $reader->resolve($ref);
                self::assertInstanceOf(ReadStream::class, $stream);
                $found[] = $reader->decodeStream($stream);
            }
        }
        return $found;
    }

    /**
     * @return list<string> raw palette bytes of every indexed image
     */
    private function palettes(PdfReader $reader): array
    {
        $found = [];
        for ($n = 1; $n <= $reader->maxObjectNumber(); $n++) {
            $object = $reader->object($n);
            $colorSpace = $object instanceof ReadStream ? $object->dict->get(Name::of('ColorSpace')) : null;
            if ($colorSpace instanceof PdfArray) {
                $palette = $colorSpace->elements()[3];
                if ($palette instanceof HexString) {
                    $found[] = (string) hex2bin($palette->hex());
                } else {
                    self::assertInstanceOf(PdfString::class, $palette);
                    $found[] = $palette->value();
                }
            }
        }
        return $found;
    }
}
