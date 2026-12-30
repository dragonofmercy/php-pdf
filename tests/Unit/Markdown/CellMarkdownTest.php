<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Markdown;

use DragonOfMercy\PhpPdf\{Document, Unit, Font, Border};
use DragonOfMercy\PhpPdf\Exception\PdfException;
use PHPUnit\Framework\TestCase;

final class CellMarkdownTest extends TestCase
{
    public function testExplicitHeightSurvivesAnAutoPageBreak(): void
    {
        $doc = (new Document())->setAutoPageBreak(true);
        $page = $doc->addPage()->setFont(Font::helvetica(), 10);

        $result = $page->cell(x: 20, y: $page->getPageHeight() - 20, w: 100, h: 60, text: 'one', markdown: true);

        self::assertNotSame($page, $result->page);
        self::assertEqualsWithDelta(60.0, $result->height, 1e-9);
    }

    public function testOversizedMarkdownCellAtPageTopDoesNotLeaveABlankPage(): void
    {
        $doc = (new Document())->setAutoPageBreak(true);
        $page = $doc->addPage()->setFont(Font::helvetica(), 10);

        $result = $page->cell(w: 100, text: str_repeat("para\n\n", 80), markdown: true);

        self::assertSame($page, $result->page);
        self::assertSame(1, $doc->pageCount());
    }

    public function testMarkdownCellAutoSizesAndReturnsResult(): void
    {
        $doc = new Document(Unit::PT);
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);
        $r = $page->cell(x: 20, y: 20, w: 200, text: "# Hi\n\nBody text that wraps onto enough lines.", border: Border::all(), markdown: true);
        self::assertGreaterThan(0.0, $r->height);
    }

    public function testMarkdownCellDoesNotLeakFont(): void
    {
        $doc = new Document(Unit::PT);
        $page = $doc->addPage();
        $page->setFont(Font::times(), 14.0);
        $page->cell(x: 20, y: 20, w: 200, text: "**bold**", markdown: true);
        self::assertSame(Font::times()->pdfName(), $page->getFont()->pdfName());
        self::assertSame(14.0, $page->getFontSize());
    }

    public function testMarkdownCellRequiresWidth(): void
    {
        $doc = new Document(Unit::PT);
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Markdown cell requires an explicit width (w)');
        $page->cell(x: 20, y: 20, text: "# Hi", markdown: true);
    }
}
