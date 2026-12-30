<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Image;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Image;
use DragonOfMercy\PhpPdf\Image\ImageEmbedder;
use DragonOfMercy\PhpPdf\Image\PngColorType;
use DragonOfMercy\PhpPdf\Image\PngMetadata;
use DragonOfMercy\PhpPdf\Tests\Support\TestImageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PngMetadataTest extends TestCase
{
    public function testParsesIhdrRgb(): void
    {
        $meta = PngMetadata::parse(TestImageFactory::pngRgb(width: 8, height: 4));
        self::assertSame(8, $meta->width);
        self::assertSame(4, $meta->height);
        self::assertSame(8, $meta->bitDepth);
        self::assertSame(PngColorType::RGB, $meta->colorType);
        self::assertNull($meta->palette);
        self::assertNull($meta->alphaBytes);
        self::assertNull($meta->colorBytes);
        self::assertNotSame('', $meta->idatBytes);
    }

    public function testParsesGrayscale(): void
    {
        $meta = PngMetadata::parse(TestImageFactory::pngGray(width: 4, height: 2));
        self::assertSame(PngColorType::GRAY, $meta->colorType);
        self::assertNull($meta->palette);
        self::assertNull($meta->alphaBytes);
    }

    public function testParsesPaletteWithoutTrns(): void
    {
        $meta = PngMetadata::parse(TestImageFactory::pngPalette(width: 4, height: 4));
        self::assertSame(PngColorType::PALETTE, $meta->colorType);
        self::assertNotNull($meta->palette);
        self::assertSame(6, strlen($meta->palette));   // 2 colors x 3 bytes
        self::assertNull($meta->alphaBytes);
    }

    public function testConcatenatesMultiIdat(): void
    {
        $singleBytes = TestImageFactory::pngRgb(width: 4, height: 4);
        $multiBytes = TestImageFactory::pngRgbMultiIdat(width: 4, height: 4, pieces: 3);
        $singleMeta = PngMetadata::parse($singleBytes);
        $multiMeta = PngMetadata::parse($multiBytes);
        // Concatenated IDAT must equal the single IDAT stream byte-for-byte.
        self::assertSame($singleMeta->idatBytes, $multiMeta->idatBytes);
    }

    public function testRejectsInvalidSignature(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('PNG signature');
        PngMetadata::parse('not-a-png-file-at-all-just-text-data');
    }

    public function testRejects16BitDepth(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('16-bit');
        PngMetadata::parse(TestImageFactory::pngRgb16Bit());
    }

    public function testRejectsAdam7Interlacing(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Adam7');
        PngMetadata::parse(TestImageFactory::pngRgbAdam7());
    }

    public function testRejectsMissingIhdr(): void
    {
        $bytes = TestImageFactory::PNG_SIGNATURE
            . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('PNG missing IHDR');
        PngMetadata::parse($bytes);
    }

    public function testRejectsPaletteWithoutPlte(): void
    {
        // IHDR colorType=3 but no PLTE chunk.
        $ihdr = pack('NN', 2, 2) . chr(8) . chr(3) . "\x00\x00\x00";
        $idatRaw = gzcompress("\x00\x00\x00\x00\x00\x00", 6);
        self::assertIsString($idatRaw, 'gzcompress failed');
        $idat = $idatRaw;
        $bytes = TestImageFactory::PNG_SIGNATURE
            . pack('N', strlen($ihdr)) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr))
            . pack('N', strlen($idat)) . 'IDAT' . $idat . pack('N', crc32('IDAT' . $idat))
            . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('PLTE');
        PngMetadata::parse($bytes);
    }

    public function testParsesGrayAlpha(): void
    {
        $meta = PngMetadata::parse(TestImageFactory::pngGrayAlpha(width: 2, height: 2));
        self::assertSame(PngColorType::GRAY_ALPHA, $meta->colorType);
        self::assertNotNull($meta->colorBytes);
        self::assertNotNull($meta->alphaBytes);
        // After zlib-decompress + unfilter, color stream should be 2x2 = 4 bytes and alpha 4 bytes.
        $color = gzuncompress($meta->colorBytes);
        $alpha = gzuncompress($meta->alphaBytes);
        self::assertNotFalse($color);
        self::assertNotFalse($alpha);
        // Each scanline = 1 filter byte + 2 data bytes => 6 bytes total per stream.
        self::assertSame(6, strlen($color));
        self::assertSame(6, strlen($alpha));
        // Color bytes (skip filter byte at start of each row).
        self::assertSame("\x80\x80", substr($color, 1, 2));
        self::assertSame("\x80\x80", substr($alpha, 1, 2));
    }

    public function testParsesRgbAlpha(): void
    {
        $meta = PngMetadata::parse(TestImageFactory::pngRgbAlpha(width: 2, height: 2));
        self::assertSame(PngColorType::RGB_ALPHA, $meta->colorType);
        self::assertNotNull($meta->colorBytes);
        self::assertNotNull($meta->alphaBytes);
        $color = gzuncompress($meta->colorBytes);
        $alpha = gzuncompress($meta->alphaBytes);
        self::assertNotFalse($color);
        self::assertNotFalse($alpha);
        // 2 rows; each row: 1 filter byte + 2 pixels of 3 RGB bytes = 7 color bytes.
        self::assertSame(2 * (1 + 6), strlen($color));
        // Alpha: 1 filter byte + 2 alpha bytes per row = 6 bytes.
        self::assertSame(2 * (1 + 2), strlen($alpha));
        // First color row data (skip filter byte): R=0xFF G=0x00 B=0x00 R=0xFF G=0x00 B=0x00.
        self::assertSame("\xFF\x00\x00\xFF\x00\x00", substr($color, 1, 6));
        self::assertSame("\xFF\xFF", substr($alpha, 1, 2));
    }

    public function testParsesPaletteWithTrnsGeneratesAlpha(): void
    {
        $meta = PngMetadata::parse(TestImageFactory::pngPaletteWithTrns(width: 2, height: 2));
        self::assertSame(PngColorType::PALETTE, $meta->colorType);
        self::assertNotNull($meta->palette);
        self::assertNotNull($meta->alphaBytes);
        // Color (idatBytes) is preserved verbatim.
        self::assertNotSame('', $meta->idatBytes);
        // Alpha stream: 1 filter byte + 2 alpha bytes per row, both index 0 -> tRNS[0] = 0x00.
        $alpha = gzuncompress($meta->alphaBytes);
        self::assertNotFalse($alpha);
        self::assertSame(2 * (1 + 2), strlen($alpha));
        self::assertSame("\x00\x00", substr($alpha, 1, 2));
    }

    public function testPaletteWithoutTrnsHasNoAlpha(): void
    {
        $meta = PngMetadata::parse(TestImageFactory::pngPalette());
        self::assertNull($meta->alphaBytes);
        self::assertNull($meta->colorBytes);
    }

    public function testRejectsZeroDimension(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('got 4x0');
        PngMetadata::parse(self::png(4, 0, 8, 2, ''));
    }

    public function testRejectsTooManyPixels(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('100000x100000');
        PngMetadata::parse(self::png(100000, 100000, 8, 2, ''));
    }

    public function testRejectsInvalidBitDepth(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('invalid bit depth: 3');
        PngMetadata::parse(self::png(1, 1, 3, 3, "\x00\x00"));
    }

    public function testRejectsIdatLargerThanTheAnnouncedSize(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('far more data than the image size');
        PngMetadata::parse(self::png(1, 1, 8, 6, str_repeat("\x00", 5_000_000)));
    }

    public function testIgnoresSurplusBytesAfterThePixels(): void
    {
        $pixels = "\x00\x10\x20\x30\x40\x50\x60\x70\x80";
        $clean = Image::fromBytes(self::png(2, 1, 8, 6, $pixels));
        $surplus = Image::fromBytes(self::png(2, 1, 8, 6, $pixels . str_repeat("\xAA", 10_000)));

        self::assertInstanceOf(PngMetadata::class, $clean->metadata);
        self::assertInstanceOf(PngMetadata::class, $surplus->metadata);
        self::assertSame("\x00\x40\x80", gzuncompress((string) $surplus->metadata->alphaBytes));
        self::assertSame($clean->metadata->colorBytes, $surplus->metadata->colorBytes);
        self::assertEquals((new ImageEmbedder())->embed($clean, 1), (new ImageEmbedder())->embed($surplus, 1));
    }

    public function testRejectsTransparentImageThatDoesNotFitInMemoryLimit(): void
    {
        $png = self::png(10000, 10000, 8, 6, '');
        $memoryLimit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1024 * 1024));
        try {
            $this->expectException(PdfException::class);
            $this->expectExceptionMessage('PNG image of 10000x10000 pixels needs more memory');
            PngMetadata::parse($png);
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }
    }

    #[DataProvider('packedPalettes')]
    public function testPackedPaletteWithTrnsGeneratesEightBitAlpha(int $colors, int $bitDepth): void
    {
        if (!function_exists('imagecreate')) {
            self::markTestSkipped('ext-gd is required to generate the PNG.');
        }
        $im = imagecreate(5, 2); // odd width: the last byte of each row is padded
        self::assertNotFalse($im);
        for ($c = 0; $c < $colors; $c++) {
            imagecolorallocatealpha($im, $c & 0xFF, 0, 0, $c === 1 ? 127 : 0);
        }
        imagesetpixel($im, 1, 0, 1);
        imagesetpixel($im, 4, 0, 1);
        imagesetpixel($im, 2, 1, 1);
        imagesetpixel($im, 3, 1, $colors - 1);
        ob_start();
        imagepng($im);
        $image = Image::fromBytes((string) ob_get_clean());

        $meta = $image->metadata;
        self::assertInstanceOf(PngMetadata::class, $meta);
        self::assertSame($bitDepth, $meta->bitDepth);
        self::assertNotNull($meta->alphaBytes);
        $last = $colors === 2 ? '00' : 'ff';
        self::assertSame('00' . 'ff00ffff00' . '00' . 'ffff00' . $last . 'ff', bin2hex((string) gzuncompress($meta->alphaBytes)));

        [$imageObject, $mask] = (new ImageEmbedder())->embed($image, firstObjectNumber: 1);
        self::assertStringContainsString("/BitsPerComponent {$bitDepth}", $imageObject->toBytes());
        self::assertSame(2, substr_count($mask->toBytes(), '/BitsPerComponent 8'));
    }

    /** @return iterable<string, array{int, int}> */
    public static function packedPalettes(): iterable
    {
        yield '1-bit' => [2, 1];
        yield '2-bit' => [4, 2];
        yield '4-bit' => [16, 4];
    }

    private static function png(int $width, int $height, int $bitDepth, int $colorType, string $scanlines): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        return PngMetadata::SIGNATURE
            . $chunk('IHDR', pack('NN', $width, $height) . chr($bitDepth & 0xFF) . chr($colorType & 0xFF) . "\x00\x00\x00")
            . $chunk('IDAT', (string) gzcompress($scanlines))
            . $chunk('IEND', '');
    }
}
