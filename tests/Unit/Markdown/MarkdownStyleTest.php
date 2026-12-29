<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Markdown;

use DragonOfMercy\PhpPdf\Markdown\MarkdownStyle;
use DragonOfMercy\PhpPdf\{Color, Font};
use DragonOfMercy\PhpPdf\Exception\PdfException;
use PHPUnit\Framework\TestCase;

final class MarkdownStyleTest extends TestCase
{
    public function testDefaultHasSixHeadingSizesDescending(): void
    {
        $s = MarkdownStyle::default();
        self::assertCount(6, $s->headingSizes);
        self::assertGreaterThan($s->headingSizes[6], $s->headingSizes[1]);
        self::assertNull($s->bodySize);
    }

    public function testWithersReturnNewInstance(): void
    {
        $s = MarkdownStyle::default();
        $s2 = $s->withLinkColor(Color::rgb(255, 0, 0));
        self::assertNotSame($s, $s2);
        self::assertNotEquals($s->linkColor, $s2->linkColor);
        self::assertEquals(Color::rgb(255, 0, 0), $s2->linkColor);
    }

    public function testRejectsNonPositiveHeadingSize(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Markdown heading size for level 1 must be positive, got 0');
        MarkdownStyle::default()->withHeadingSize(1, 0.0);
    }

    public function testCodeFontDefaultsToCourier(): void
    {
        self::assertSame(Font::courier()->pdfName(), MarkdownStyle::default()->codeFont->pdfName());
    }

    public function testWithHeadingSizeReplacesOnlyOneLevel(): void
    {
        $s = MarkdownStyle::default()->withHeadingSize(2, 30.0);
        self::assertSame(30.0, $s->headingSizes[2]);
        self::assertSame(24.0, $s->headingSizes[1]);
    }

    public function testWithBodySizeRejectsNonPositive(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Markdown body size must be positive, got 0');
        MarkdownStyle::default()->withBodySize(0.0);
    }

    public function testWithBlockQuoteBarKeepsCurrentOnNull(): void
    {
        $s = MarkdownStyle::default();
        $s2 = $s->withBlockQuoteBar(Color::rgb(10, 20, 30));
        self::assertSame($s->blockQuoteBarWidth, $s2->blockQuoteBarWidth);
        self::assertSame($s->blockQuoteIndent, $s2->blockQuoteIndent);
        self::assertEquals(Color::rgb(10, 20, 30), $s2->blockQuoteBarColor);
    }

    public function testRejectsNegativeParagraphSpacing(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Markdown paragraph spacing cannot be negative, got -1');
        MarkdownStyle::default()->withParagraphSpacing(-1.0);
    }

    public function testNewWithersSetTheirValueAndKeepTheRest(): void
    {
        $gray = Color::rgb(26, 26, 26);
        $blue = Color::rgb(11, 61, 145);
        $s = MarkdownStyle::default()
            ->withTextColor($gray)
            ->withHeadingColor($blue)
            ->withLineHeight(1.4)
            ->withBulletGlyphs(['o'])
            ->withHeadingSpacing(before: 6.0, after: 2.5)
            ->withListItemSpacing(0.5)
            ->withBlockSpacing(4.0)
            ->withCodeBlockPadding(1.5);

        self::assertSame($gray, $s->textColor);
        self::assertSame($blue, $s->headingColor);
        self::assertSame(1.4, $s->lineHeight);
        self::assertSame(['o'], $s->bulletGlyphs);
        self::assertSame([6.0, 2.5], [$s->headingSpacingBefore, $s->headingSpacingAfter]);
        self::assertSame([0.5, 4.0, 1.5], [$s->listItemSpacing, $s->blockSpacing, $s->codeBlockPadding]);
        self::assertSame(MarkdownStyle::default()->headingSizes, $s->headingSizes);
        self::assertNull($s->withHeadingColor(null)->headingColor);
    }

    public function testWithHeadingSpacingKeepsCurrentOnNull(): void
    {
        $s = MarkdownStyle::default()->withHeadingSpacing(after: 5.0);
        self::assertSame([4.0, 5.0], [$s->headingSpacingBefore, $s->headingSpacingAfter]);
    }

    public function testRejectsNonPositiveLineHeight(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Markdown line height must be positive, got 0');
        MarkdownStyle::default()->withLineHeight(0.0);
    }

    public function testRejectsEmptyBulletGlyphList(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Markdown bullet glyphs cannot be empty');
        MarkdownStyle::default()->withBulletGlyphs([]);
    }

    public function testRejectsEmptyBulletGlyph(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Markdown bullet glyph for depth 1 cannot be an empty string');
        MarkdownStyle::default()->withBulletGlyphs(['-', '']);
    }
}
