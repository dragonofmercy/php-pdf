<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Golden;

use DragonOfMercy\PhpPdf\Border;
use DragonOfMercy\PhpPdf\Color;
use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\Markdown\MarkdownStyle;
use DragonOfMercy\PhpPdf\Page;
use DragonOfMercy\PhpPdf\Tests\Support\Qpdf;
use DragonOfMercy\PhpPdf\Unit;
use PHPUnit\Framework\TestCase;

final class MarkdownCellTest extends TestCase
{
    public function testMarkdownCellMatchesFixtureBytes(): void
    {
        $expected = file_get_contents(__DIR__ . '/fixtures/markdown/cell.pdf');
        self::assertIsString($expected);
        self::assertSame(
            $expected,
            self::buildPdfBytes(),
            'Output diverges from fixture. If the change is intentional, run: php tests/Golden/regenerate.php',
        );
    }

    public function testMarkdownCellPassesQpdfCheck(): void
    {
        Qpdf::assertCheck(__DIR__ . '/fixtures/markdown/cell.pdf');
    }

    public static function buildPdfBytes(): string
    {
        $doc = new Document(Unit::MM);
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11);
        $page->cell(
            x: 20,
            y: 20,
            w: 120,
            text: MarkdownSample::TEXT,
            border: Border::all(),
            fill: Color::rgb(250, 250, 250),
            markdown: true,
        );

        return $doc->output();
    }

    public function testMarkdownStyleAppliesToTheCell(): void
    {
        $page = self::page(new Document(Unit::PT));
        $plain = $page->cell(x: 20, y: 20, w: 200, text: 'one', padding: 0, markdown: true, markdownStyle: MarkdownStyle::default()->withParagraphSpacing(0.0));
        $styled = $page->cell(x: 20, y: 60, w: 200, text: 'one', padding: 0, markdown: true, markdownStyle: self::redDoubleSpaced());

        self::assertEqualsWithDelta(2 * $plain->height, $styled->height, 1e-6);
        self::assertStringContainsString("1 0 0 rg\n", $page->contentStream()->bytes());
    }

    public function testMarkdownStyleSurvivesAnAutoPageBreak(): void
    {
        $doc = (new Document(Unit::PT))->setAutoPageBreak(true);
        $page = self::page($doc);
        $result = $page->cell(x: 20, y: $page->getPageHeight() - 5, w: 200, text: 'one', markdown: true, markdownStyle: self::redDoubleSpaced());

        self::assertNotSame($page, $result->page);
        self::assertStringContainsString("1 0 0 rg\n", $result->page->contentStream()->bytes());
    }

    public function testMarkdownStyleRequiresMarkdown(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('cell() markdownStyle requires markdown: true');
        self::page(new Document())->cell(x: 20, y: 20, w: 50, text: 'one', markdownStyle: MarkdownStyle::default());
    }

    private static function page(Document $doc): Page
    {
        return $doc->addPage()->setFont(Font::helvetica(), 10);
    }

    private static function redDoubleSpaced(): MarkdownStyle
    {
        return MarkdownStyle::default()->withTextColor(Color::rgb(255, 0, 0))->withLineHeight(2.4)->withParagraphSpacing(0.0);
    }
}
