<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Reader\Filter;

use DragonOfMercy\PhpPdf\Exception\PdfParseException;
use DragonOfMercy\PhpPdf\Reader\Filter\FlateDecoder;
use DragonOfMercy\PhpPdf\Reader\Filter\PredictorDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use DragonOfMercy\PhpPdf\Reader\Filter\OutputLimit;
use PHPUnit\Framework\TestCase;

final class FlateDecoderTest extends TestCase
{
    public function testDecodesZlibStream(): void
    {
        $compressed = gzcompress('hello stream', 9);
        self::assertIsString($compressed);
        self::assertSame('hello stream', FlateDecoder::decode($compressed));
    }

    public function testDecodesRawDeflateWithoutZlibHeader(): void
    {
        $raw = gzdeflate('payload', 9);
        self::assertIsString($raw);
        self::assertSame('payload', FlateDecoder::decode($raw));
    }

    public function testThrowsOnGarbage(): void
    {
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('FlateDecode');
        FlateDecoder::decode('definitely not deflate');
    }

    public function testAppliesPngUpPredictor(): void
    {
        // 2 rows of 4 columns, 1 byte per pixel; PNG predictor "Up" (filter byte 2)
        $row1 = "\x02" . "\x01\x02\x03\x04";  // Up with no prior row = literal
        $row2 = "\x02" . "\x01\x01\x01\x01";  // adds to previous row
        $compressed = gzcompress($row1 . $row2, 9);
        self::assertIsString($compressed);
        $decoded = FlateDecoder::decode($compressed, predictor: 12, colors: 1, bitsPerComponent: 8, columns: 4);
        self::assertSame("\x01\x02\x03\x04\x02\x03\x04\x05", $decoded);
    }

    public function testPngSubPredictor(): void
    {
        $row = "\x01" . "\x05\x01\x01";  // Sub: each byte adds the byte one pixel left
        self::assertSame("\x05\x06\x07", PredictorDecoder::apply($row, 11, 1, 8, 3));
    }

    public function testPngAveragePredictor(): void
    {
        $row1 = "\x00" . "\x02\x04";              // None: literal 02 04
        $row2 = "\x03" . "\x02\x02";              // Average: byte + floor((left+up)/2)
        // row2: first byte: 2 + floor((0+2)/2) = 3 ; second: 2 + floor((3+4)/2) = 5
        self::assertSame("\x02\x04\x03\x05", PredictorDecoder::apply($row1 . $row2, 13, 1, 8, 2));
    }

    public function testPngPaethPredictor(): void
    {
        $row1 = "\x00" . "\x0A\x14";              // literal 10 20
        $row2 = "\x04" . "\x01\x01";              // Paeth
        // row2 b1: paeth(left=0, up=10, upLeft=0) = 10 -> 1+10 = 11
        //      b2: paeth(left=11, up=20, upLeft=10) -> p=21, pa=|21-11|=10, pb=|21-20|=1, pc=|21-10|=11 -> up=20 -> 1+20=21
        self::assertSame("\x0A\x14\x0B\x15", PredictorDecoder::apply($row1 . $row2, 14, 1, 8, 2));
    }

    public function testTiffPredictor2(): void
    {
        // 1 row, 4 columns, 1 color, 8 bpc: cumulative sum
        self::assertSame("\x01\x03\x06\x0A", PredictorDecoder::apply("\x01\x02\x03\x04", 2, 1, 8, 4));
    }

    public function testMultiBytePixelsUseBytesPerPixelStride(): void
    {
        // colors=3 (RGB), Sub predictor: left reference is 3 bytes back
        $row = "\x01" . "\x01\x02\x03\x01\x01\x01";
        self::assertSame("\x01\x02\x03\x02\x03\x04", PredictorDecoder::apply($row, 11, 3, 8, 2));
    }

    public function testPixelsNarrowerThanWholeBytesRoundTheStrideUp(): void
    {
        // 3 colors x 4 bits = 12 bits per pixel, so Sub refers 2 bytes back
        self::assertSame("\x10\x20\x15", PredictorDecoder::apply("\x01" . "\x10\x20\x05", 11, 3, 4, 2));
    }

    public function testTruncatedPredictorRowThrows(): void
    {
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('predictor');
        PredictorDecoder::apply("\x02\x01", 12, 1, 8, 4);
    }

    public function testTiffPredictorRequires8Bpc(): void
    {
        $this->expectException(PdfParseException::class);
        PredictorDecoder::apply("\x01", 2, 1, 4, 2);
    }

    /** @return iterable<string, array{int, int, int, int, string}> */
    public static function invalidPredictorParameters(): iterable
    {
        yield 'zero columns' => [2, 1, 8, 0, 'columns'];
        yield 'negative columns' => [12, 1, 8, -1, 'columns'];
        yield 'zero colors' => [2, 0, 8, 1, 'colors'];
        yield 'odd bits per component' => [12, 1, 3, 1, 'bits per component'];
        yield 'row longer than the data (PNG)' => [12, 1, 8, 400_000_000, 'row'];
        yield 'row longer than the data (TIFF)' => [2, 1, 8, 400_000_000, 'row'];
        yield 'row length overflowing an integer' => [12, PHP_INT_MAX, 16, PHP_INT_MAX, 'row'];
    }

    #[DataProvider('invalidPredictorParameters')]
    public function testInvalidPredictorParametersThrow(int $predictor, int $colors, int $bitsPerComponent, int $columns, string $message): void
    {
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage($message);
        PredictorDecoder::apply("\x00\x01\x02", $predictor, $colors, $bitsPerComponent, $columns);
    }

    public function testEmptyDataWithPredictorStaysEmpty(): void
    {
        self::assertSame('', PredictorDecoder::apply('', 12, 1, 8, 4));
    }

    public function testStreamInflatingPastAvailableMemoryThrows(): void
    {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        self::assertNotFalse($deflate);
        $bomb = '';
        for ($i = 0; $i < 24; $i++) {
            $bomb .= deflate_add($deflate, str_repeat("\x00", 1 << 20), ZLIB_NO_FLUSH);
        }
        $bomb .= deflate_add($deflate, '', ZLIB_FINISH);

        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + (24 << 20)));
        try {
            $this->expectException(PdfParseException::class);
            $this->expectExceptionMessage('inflates past');
            FlateDecoder::decode($bomb);
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    public function testCapMessageNamesMemoryLimitAndCorruptDataDoesNot(): void
    {
        $data = gzcompress(str_repeat("\x00", 8 << 20));
        self::assertIsString($data);
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + (12 << 20)));
        try {
            FlateDecoder::decode($data);
            self::fail('Expected the output cap to be hit');
        } catch (PdfParseException $e) {
            self::assertStringContainsString('memory_limit', $e->getMessage());
            self::assertStringContainsString('at most 512 MB', $e->getMessage());
            self::assertStringNotContainsString('not valid', $e->getMessage());
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->expectExceptionObject(new PdfParseException('FlateDecode failed: data is not valid zlib or raw deflate'));
        FlateDecoder::decode('definitely not deflate');
    }

    public function testCapNeverDropsBelowOneMegabyte(): void
    {
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + (2 << 20)));
        try {
            self::assertSame(1 << 20, OutputLimit::bytes(5));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }
}
