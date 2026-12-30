<?php
declare(strict_types=1);
namespace DragonOfMercy\PhpPdf\Tests\Unit\Table;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\NextPosition;
use DragonOfMercy\PhpPdf\PageMargins;
use DragonOfMercy\PhpPdf\TextAlign;
use DragonOfMercy\PhpPdf\VerticalAlign;
use DragonOfMercy\PhpPdf\Table\Cell;
use DragonOfMercy\PhpPdf\Table\Column;
use DragonOfMercy\PhpPdf\Table\TableResult;
use DragonOfMercy\PhpPdf\Table\TableStyle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageTableTest extends TestCase
{
    public function testSimpleTableReturnsResult(): void
    {
        $doc = new Document(); // mm
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);

        $result = $page->table(
            columns: [
                Column::of('name', 'Nom')->fill(),
                Column::of('price', 'Prix')->width(30.0)->align(TextAlign::RIGHT),
            ],
            rows: [
                ['name' => 'Cafe', 'price' => '2.50'],
                ['name' => 'Croissant', 'price' => '1.20'],
            ],
            x: 20.0, y: 30.0, width: 170.0,
        );

        self::assertInstanceOf(TableResult::class, $result);
        self::assertSame(2, $result->rowCount);
        self::assertSame(1, $result->pageCount);
        self::assertGreaterThan(30.0, $result->y); // advanced below the start
    }

    public function testDefaultLnAdvancesCursorBelowTheTable(): void
    {
        // The default cursor behaviour is BELOW: after a table the cursor sits at
        // the table's left edge, just under the last row.
        $doc = new Document();
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);
        $page->table(
            columns: [Column::of('k', 'K')->fill()],
            rows: [['k' => 'a'], ['k' => 'b']],
            x: 20.0, y: 30.0, width: 170.0,
        );
        self::assertEqualsWithDelta(20.0, $page->getX(), 1e-9);
        self::assertGreaterThan(30.0, $page->getY());
    }

    public function testCursorAdvanceWithLnBelow(): void
    {
        $doc = new Document();
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);
        $page->setXY(20.0, 30.0);

        $page->table(
            columns: [Column::of('k', 'K')->fill()],
            rows: [['k' => 'a'], ['k' => 'b']],
            ln: NextPosition::BELOW,
        );
        // cursor Y should now sit below the table
        self::assertGreaterThan(30.0, $page->getY());
    }

    public function testLongTablePaginates(): void
    {
        $doc = new Document();
        $doc->setAutoPageBreak(true);
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);

        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $rows[] = ['n' => (string) $i, 'label' => 'Row number ' . $i];
        }

        $result = $page->table(
            columns: [Column::of('n', '#')->width(20.0), Column::of('label', 'Label')->fill()],
            rows: $rows,
            x: 20.0, y: 20.0, width: 170.0,
            style: TableStyle::default()->withRepeatHeader(true),
        );

        self::assertGreaterThan(1, $result->pageCount);
        self::assertSame(120, $result->rowCount);
    }

    /**
     * @param int $expectedPages pages the table spans when its only row is taller than a page
     */
    #[DataProvider('oversizedRowProvider')]
    public function testOversizedRowBreaksOnlyWhenANewPageGivesMoreRoom(?string $header, bool $repeatHeader, float $offset, int $expectedPages): void
    {
        $doc = new Document();
        $doc->setAutoPageBreak(true);
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);

        $result = $page->table(
            columns: [Column::of('k', $header)->fill()],
            rows: [['k' => str_repeat("line\n", 80)]],
            y: $doc->margins()->top + $offset,
            style: TableStyle::default()->withRepeatHeader($repeatHeader),
        );

        self::assertSame($expectedPages, $result->pageCount);
        self::assertSame($expectedPages, $doc->pageCount());
    }

    /** @return iterable<string, array{?string, bool, float, int}> */
    public static function oversizedRowProvider(): iterable
    {
        yield 'at the page top' => [null, true, 0.0, 1];
        yield 'under a repeated header at the page top' => ['K', true, 0.0, 1];
        yield 'under a header that is not repeated' => ['K', false, 0.0, 2];
        yield 'lower on the page' => [null, true, 30.0, 2];
        yield 'lower on the page with a repeated header' => ['K', true, 30.0, 2];
    }

    public function testRowTooTallForAnAppendedSmallPageMovesToAFullSizePage(): void
    {
        $source = new Document();
        $source->addPage([80, 60]);
        $doc = (new Document())->setAutoPageBreak(true);
        $doc->appendPdf($doc->importPdfBytes($source->output()));
        $page = $doc->getCurrentPage()->setFont(Font::helvetica(), 11.0);

        $result = $page->table(
            columns: [Column::of('k', 'K')->fill()],
            rows: [['k' => str_repeat("line\n", 12)]],
            style: TableStyle::default()->withRepeatHeader(true),
        );

        self::assertSame(2, $result->pageCount);
        self::assertSame(2, $doc->pageCount());
    }

    public function testRowAtPageTopBreaksWhenTheBottomMarginWasLoweredSince(): void
    {
        $doc = (new Document())->setAutoPageBreak(true);
        $doc->setMargins(PageMargins::sides(top: 10.0, right: 10.0, bottom: 250.0, left: 10.0));
        $page = $doc->addPage()->setFont(Font::helvetica(), 11.0);
        $doc->setMargins(10.0);

        $result = $page->table(columns: [Column::of('k')->fill()], rows: [['k' => str_repeat("line\n", 12)]]);

        self::assertSame(2, $result->pageCount);
    }

    public function testImageCellDoesNotThrow(): void
    {
        $doc = new Document();
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);

        $result = $page->table(
            columns: [Column::of('avatar', '')->width(14.0), Column::of('name', 'Nom')->fill()],
            rows: [
                [
                    'avatar' => Cell::image(__DIR__ . '/../../Golden/assets/png-alpha-rgba-16x16.png', w: 10.0, h: 10.0),
                    'name' => 'Alice',
                ],
            ],
            x: 20.0, y: 30.0, width: 170.0,
        );
        self::assertSame(1, $result->rowCount);
        self::assertStringContainsString('%PDF-', $doc->output());
    }

    public function testTextCellVerticalAlignOverrideIsHonored(): void
    {
        // VO level: the wither must preserve the value.
        $cell = Cell::of('x')->verticalAlign(VerticalAlign::BOTTOM);
        self::assertSame(VerticalAlign::BOTTOM, $cell->verticalAlign);

        // Scalar-sourced cells fall back to null (column default applies).
        self::assertNull(Cell::of('scalar')->verticalAlign);

        // Smoke render: a text cell with verticalAlign BOTTOM in a row that is
        // taller than the cell's own content must not throw and must produce a
        // valid PDF byte string.
        $doc = new Document();
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);

        $result = $page->table(
            columns: [
                Column::of('label', 'Label')->fill(),
                Column::of('tall', 'Tall')->width(30.0),
            ],
            rows: [
                [
                    'label' => Cell::of('bottom-aligned text')->verticalAlign(VerticalAlign::BOTTOM),
                    // Force the row to be taller by using a multi-line cell in the other column.
                    'tall' => Cell::of("line1\nline2\nline3"),
                ],
            ],
            x: 20.0, y: 30.0, width: 170.0,
        );

        self::assertSame(1, $result->rowCount);
        $pdf = $doc->output();
        self::assertStringContainsString('%PDF-', $pdf);
        self::assertGreaterThan(0, strlen($pdf));
    }

    public function testColSpanOverflowThrows(): void
    {
        $doc = new Document();
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);

        $this->expectException(\DragonOfMercy\PhpPdf\Exception\PdfException::class);
        $this->expectExceptionMessage('colSpan');
        $page->table(
            columns: [
                Column::of('a', 'A')->width(30.0),
                Column::of('b', 'B')->width(30.0),
            ],
            rows: [
                ['a' => Cell::of('too wide')->colSpan(3)],
            ],
            x: 10.0, y: 20.0, width: 60.0,
        );
    }

    public function testColSpanRendersWithoutError(): void
    {
        $doc = new Document();
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);
        $result = $page->table(
            columns: [
                Column::of('a', 'A')->width(30.0),
                Column::of('b', 'B')->width(30.0),
                Column::of('c', 'C')->width(30.0),
            ],
            rows: [
                ['a' => Cell::of('full width banner')->colSpan(3)],
                ['a' => '1', 'b' => '2', 'c' => '3'],
            ],
            x: 10.0, y: 20.0, width: 90.0,
        );
        self::assertSame(2, $result->rowCount);
    }

    public function testColumnGroupsSpanMismatchThrows(): void
    {
        $doc = new \DragonOfMercy\PhpPdf\Document();
        $page = $doc->addPage();
        $page->setFont(\DragonOfMercy\PhpPdf\Font::helvetica(), 11.0);

        $this->expectException(\DragonOfMercy\PhpPdf\Exception\PdfException::class);
        $this->expectExceptionMessage('Column groups span');
        $page->table(
            columns: [
                \DragonOfMercy\PhpPdf\Table\Column::of('a', 'A')->width(30.0),
                \DragonOfMercy\PhpPdf\Table\Column::of('b', 'B')->width(30.0),
            ],
            rows: [['a' => '1', 'b' => '2']],
            x: 10.0, y: 20.0, width: 60.0,
            style: \DragonOfMercy\PhpPdf\Table\TableStyle::default()
                ->withColumnGroups(\DragonOfMercy\PhpPdf\Table\ColumnGroup::of('G', 3)),
        );
    }

    public function testGroupedHeaderRenders(): void
    {
        $doc = new \DragonOfMercy\PhpPdf\Document();
        $page = $doc->addPage();
        $page->setFont(\DragonOfMercy\PhpPdf\Font::helvetica(), 11.0);
        $result = $page->table(
            columns: [
                \DragonOfMercy\PhpPdf\Table\Column::of('name', 'Name')->width(40.0),
                \DragonOfMercy\PhpPdf\Table\Column::of('jan', 'Jan')->width(20.0),
                \DragonOfMercy\PhpPdf\Table\Column::of('feb', 'Feb')->width(20.0),
            ],
            rows: [['name' => 'Alice', 'jan' => '1', 'feb' => '2']],
            x: 10.0, y: 20.0, width: 80.0,
            style: \DragonOfMercy\PhpPdf\Table\TableStyle::default()->withColumnGroups(
                \DragonOfMercy\PhpPdf\Table\ColumnGroup::spacer(),
                \DragonOfMercy\PhpPdf\Table\ColumnGroup::of('Q1', 2),
            ),
        );
        self::assertSame(1, $result->rowCount);
    }
}
