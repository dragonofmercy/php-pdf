<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Writer\Object;

use DragonOfMercy\PhpPdf\Writer\Object\TextString;
use PHPUnit\Framework\TestCase;

final class TextStringTest extends TestCase
{
    public function testAsciiIsUtf16BeEncodedWithBom(): void
    {
        self::assertSame('<FEFF00410042>', TextString::of('AB')->toBytes());
    }

    public function testEmptyStringIsJustBom(): void
    {
        self::assertSame('<FEFF>', TextString::of('')->toBytes());
    }

    public function testAccentedCharactersAreEncoded(): void
    {
        self::assertSame('<FEFF00E9>', TextString::of('é')->toBytes());
    }

    public function testCjkCharactersAreEncoded(): void
    {
        self::assertSame('<FEFF4E2D>', TextString::of('中')->toBytes());
    }

    public function testLiteralOrUtf16KeepsAsciiAsALiteral(): void
    {
        self::assertSame('(a \\(b\\))', TextString::literalOrUtf16('a (b)')->toBytes());
        self::assertSame('()', TextString::literalOrUtf16('')->toBytes());
        self::assertSame('<FEFF00E9>', TextString::literalOrUtf16("\u{E9}")->toBytes());
    }

    public function testLiteralOrUtf16KeepsAlreadyEncodedBytes(): void
    {
        self::assertSame("(\xE9)", TextString::literalOrUtf16("\xE9")->toBytes());
        self::assertSame("(\xFE\xFF\x00\xE9)", TextString::literalOrUtf16("\xFE\xFF\x00\xE9")->toBytes());
    }
}
