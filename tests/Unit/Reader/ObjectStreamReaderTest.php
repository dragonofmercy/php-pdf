<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Reader;

use DragonOfMercy\PhpPdf\Exception\PdfParseException;
use DragonOfMercy\PhpPdf\Reader\ObjectStreamReader;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNumber;
use DragonOfMercy\PhpPdf\Writer\Object\PdfString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ObjectStreamReaderTest extends TestCase
{
    /** "12 -> (a string), 14 -> << /T /V >>, 20 -> 42" packed as an ObjStm payload. */
    private static function reader(): ObjectStreamReader
    {
        $objects = "(a string)\n<< /T /V >>\n42";
        // offsets: object 12 at 0, object 14 at 11, object 20 at 23
        $header = '12 0 14 11 20 23 ';
        return new ObjectStreamReader($header . $objects, count: 3, first: strlen($header));
    }

    public function testReadsObjectsByIndex(): void
    {
        $reader = self::reader();
        self::assertEquals(PdfString::of('a string'), $reader->objectAt(0));
        $dict = $reader->objectAt(1);
        self::assertInstanceOf(Dictionary::class, $dict);
        self::assertEquals(Name::of('V'), $dict->get(Name::of('T')));
        self::assertEquals(PdfNumber::ofInt(42), $reader->objectAt(2));
    }

    public function testExposesObjectNumbers(): void
    {
        $reader = self::reader();
        self::assertSame(12, $reader->objectNumberAt(0));
        self::assertSame(14, $reader->objectNumberAt(1));
        self::assertSame(20, $reader->objectNumberAt(2));
    }

    public function testIndexOutOfRangeThrows(): void
    {
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('index 3');
        self::reader()->objectAt(3);
    }

    public function testMalformedHeaderThrows(): void
    {
        $reader = new ObjectStreamReader('12 /NotANumber x', count: 1, first: 16);
        $this->expectException(PdfParseException::class);
        $reader->objectAt(0);
    }

    /** @return iterable<string, array{string, int}> */
    public static function outOfRangeOffsets(): iterable
    {
        yield 'negative offset' => ['12 -4000000 42', 12];
        yield 'overflowing offset' => ['12 9223372036854775807 42', 23];
        yield 'negative first' => ['12 0 42', -4000000];
        yield 'overflowing first' => ['12 1 42', PHP_INT_MAX];
        yield 'sum past the end' => ['12 6 42', 5];
    }

    #[DataProvider('outOfRangeOffsets')]
    public function testOutOfRangeObjectOffsetThrows(string $data, int $first): void
    {
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('outside the object stream');
        (new ObjectStreamReader($data, count: 1, first: $first))->objectAt(0);
    }

    public function testObjectTooLargeForAvailableMemoryThrows(): void
    {
        $reader = new ObjectStreamReader('12 0 [' . str_repeat('0 ', 1 << 18) . ']', count: 1, first: 5);
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + (12 << 20)));
        try {
            $this->expectException(PdfParseException::class);
            $this->expectExceptionMessage('memory_limit');
            $reader->objectAt(0);
        } finally {
            ini_set('memory_limit', $limit);
        }
    }
}
