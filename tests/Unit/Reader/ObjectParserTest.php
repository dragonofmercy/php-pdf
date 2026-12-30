<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Reader;

use DragonOfMercy\PhpPdf\Exception\PdfParseException;
use DragonOfMercy\PhpPdf\Reader\Lexer;
use DragonOfMercy\PhpPdf\Reader\ObjectParser;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\HexString;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfBoolean;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNull;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNumber;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;
use DragonOfMercy\PhpPdf\Writer\Object\PdfString;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ObjectParserTest extends TestCase
{
    private static function parse(string $pdf): PdfObject
    {
        return (new ObjectParser(new Lexer($pdf)))->parseObject();
    }

    public function testParsesScalars(): void
    {
        self::assertEquals(PdfNumber::ofInt(42), self::parse('42'));
        self::assertEquals(PdfNumber::ofFloat(-3.5), self::parse('-3.5'));
        self::assertEquals(Name::of('Type'), self::parse('/Type'));
        self::assertEquals(PdfString::of('hi'), self::parse('(hi)'));
        self::assertEquals(HexString::of('AB'), self::parse('<ab>'));
        self::assertEquals(PdfBoolean::true(), self::parse('true'));
        self::assertSame(PdfNull::instance(), self::parse('null'));
    }

    public function testParsesReference(): void
    {
        self::assertEquals(PdfReference::to(12, 0), self::parse('12 0 R'));
    }

    public function testTwoIntegersWithoutRAreJustNumbers(): void
    {
        $array = self::parse('[1 2 3]');
        self::assertInstanceOf(PdfArray::class, $array);
        self::assertCount(3, $array->elements());
        self::assertEquals(PdfNumber::ofInt(1), $array->elements()[0]);
    }

    public function testParsesMixedArrayWithReferences(): void
    {
        $array = self::parse('[/Name (str) 5 0 R 7]');
        self::assertInstanceOf(PdfArray::class, $array);
        $elements = $array->elements();
        self::assertEquals(Name::of('Name'), $elements[0]);
        self::assertEquals(PdfString::of('str'), $elements[1]);
        self::assertEquals(PdfReference::to(5, 0), $elements[2]);
        self::assertEquals(PdfNumber::ofInt(7), $elements[3]);
    }

    public function testParsesNestedDictionary(): void
    {
        $dict = self::parse('<< /Type /Page /Parent 3 0 R /Box [0 0 612 792] /Inner << /A 1 >> >>');
        self::assertInstanceOf(Dictionary::class, $dict);
        self::assertEquals(Name::of('Page'), $dict->get(Name::of('Type')));
        self::assertEquals(PdfReference::to(3, 0), $dict->get(Name::of('Parent')));
        $inner = $dict->get(Name::of('Inner'));
        self::assertInstanceOf(Dictionary::class, $inner);
        self::assertEquals(PdfNumber::ofInt(1), $inner->get(Name::of('A')));
    }

    public function testParsesIndirectObjectAt(): void
    {
        $pdf = "junk 7 0 obj\n<< /K (v) >>\nendobj\n";
        $parser = new ObjectParser(new Lexer($pdf));
        $object = $parser->parseIndirectObjectAt(5);
        self::assertSame(7, $object->objectNumber);
        self::assertSame(0, $object->generation);
        self::assertInstanceOf(Dictionary::class, $object->payload());
    }

    public function testIndirectObjectMissingEndobjIsTolerated(): void
    {
        $pdf = "7 0 obj 42 8 0 obj";
        $parser = new ObjectParser(new Lexer($pdf));
        $object = $parser->parseIndirectObjectAt(0);
        self::assertEquals(PdfNumber::ofInt(42), $object->payload());
    }

    public function testThrowsOnNonNameDictionaryKey(): void
    {
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('dictionary key');
        self::parse('<< 42 /V >>');
    }

    public function testThrowsOnUnexpectedKeyword(): void
    {
        $this->expectException(PdfParseException::class);
        self::parse('endobj');
    }

    public function testParsesDictionaryWithManyKeys(): void
    {
        $source = '<<';
        for ($i = 0; $i < 20_000; $i++) {
            $source .= " /K{$i} {$i}";
        }
        $dict = self::parse($source . ' /K0 -1 >>');
        self::assertInstanceOf(Dictionary::class, $dict);
        self::assertCount(20_000, $dict->entries());
        self::assertEquals(PdfNumber::ofInt(-1), $dict->get(Name::of('K0')));
        self::assertEquals(PdfNumber::ofInt(19_999), $dict->get(Name::of('K19999')));
    }

    public function testOverflowingStreamLengthFallsBackToEndstreamScan(): void
    {
        $stream = self::parse("<< /Length 9223372036854775807 >>\nstream\nabc\nendstream");
        self::assertInstanceOf(ReadStream::class, $stream);
        self::assertSame('abc', $stream->rawData());
    }

    /** @return iterable<string, array{string}> */
    public static function tooDeeplyNestedObjects(): iterable
    {
        yield 'arrays' => [str_repeat('[', 501) . str_repeat(']', 501)];
        yield 'dictionaries' => [str_repeat('<< /A ', 501) . '1' . str_repeat(' >>', 501)];
        yield 'mixed' => [str_repeat('[ << /A ', 251) . '1' . str_repeat(' >> ]', 251)];
    }

    #[DataProvider('tooDeeplyNestedObjects')]
    public function testTooDeeplyNestedObjectThrows(string $source): void
    {
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('nested deeper than 500');
        self::parse($source);
    }

    public function testNestingUpToTheLimitIsAccepted(): void
    {
        self::assertInstanceOf(PdfArray::class, self::parse(str_repeat('[', 500) . str_repeat(']', 500)));
    }

    /** @return iterable<string, array{string}> */
    public static function objectsTooLargeForMemory(): iterable
    {
        yield 'array' => ['[' . str_repeat('0 ', 1 << 18) . ']'];
        yield 'dictionary' => ['<<' . str_repeat('/A 0 ', 1 << 17) . '>>'];
        yield 'many small arrays' => ['[' . str_repeat('[0 0 0 0] ', 1 << 16) . ']'];
    }

    #[DataProvider('objectsTooLargeForMemory')]
    public function testObjectTooLargeForAvailableMemoryThrows(string $source): void
    {
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + (12 << 20)));
        try {
            $this->expectException(PdfParseException::class);
            $this->expectExceptionMessage('memory_limit');
            self::parse($source);
        } finally {
            ini_set('memory_limit', $limit);
        }
    }
}
