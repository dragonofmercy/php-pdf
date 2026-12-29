<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Import;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\Page;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Tests\Support\Qpdf;
use DragonOfMercy\PhpPdf\Unit;
use PHPUnit\Framework\TestCase;

final class AppendPdfTest extends TestCase
{
    /** Three pages, 100x200, 200x200 and 300x200 pt, all drawing the same image. */
    private static function sourceBytes(): string
    {
        $doc = new Document(Unit::PT);
        foreach ([100, 200, 300] as $width) {
            $doc->addPage([$width, 200])->image(__DIR__ . '/../../Golden/assets/jpeg-rgb-32x16.jpg', 10, 10, 50);
        }
        return $doc->output();
    }

    /** @return list<int> page widths in points */
    private static function widths(Document $doc): array
    {
        $reader = PdfReader::fromBytes($doc->output());
        $widths = [];
        for ($i = 1; $i <= $reader->pageCount(); $i++) {
            $box = $reader->page($i)->box();
            $widths[] = (int) round($box[2] - $box[0]);
        }
        return $widths;
    }

    public function testAppendsAllPagesFromPathsInMillimetreDocument(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phppdf_append_');
        self::assertIsString($path);
        try {
            file_put_contents($path, self::sourceBytes());
            $doc = (new Document())->appendPdf($path)->appendPdf($path, [2]);
            self::assertSame([100, 200, 300, 200], self::widths($doc));
            file_put_contents($path, $doc->output());
            Qpdf::assertCheck($path);
        } finally {
            @unlink($path);
        }
    }

    public function testSelectedPagesKeepTheGivenOrderAndSourceIsReusable(): void
    {
        $source = (new Document())->importPdfBytes(self::sourceBytes());

        self::assertSame([300, 100, 300], self::widths((new Document())->appendPdf($source, [3, 1, 3])));
        self::assertSame([200], self::widths((new Document())->appendPdf($source, [2])));
    }

    public function testInvalidPageLeavesDocumentUntouched(): void
    {
        $doc = new Document(Unit::PT);
        $doc->addPage([50, 50]);
        try {
            $doc->appendPdf($doc->importPdfBytes(self::sourceBytes()), [1, 4]);
            self::fail('Expected a PdfException');
        } catch (PdfException $e) {
            self::assertStringContainsString('Page 4 is out of range', $e->getMessage());
        }
        self::assertSame([50], self::widths($doc));
    }

    public function testNextAddPageKeepsItsOwnFormat(): void
    {
        $doc = new Document(Unit::PT);
        $doc->addPage([50, 50]);
        $doc->appendPdf($doc->importPdfBytes(self::sourceBytes()), [1]);
        $doc->addPage();

        self::assertSame([50, 100, 50], self::widths($doc));
    }

    public function testHeaderAndFooterAreDrawnOverTheSourcePage(): void
    {
        $doc = new Document(Unit::PT);
        $doc->setHeader(function (Page $page): void {
            $page->setFont(Font::helvetica(), 10);
            $page->text(10, 20, 'Top');
        });
        $doc->setFooter(function (Page $page, int $number, int $total): void {
            $page->setFont(Font::helvetica(), 10);
            $page->text(10, 190, "{$number} of {$total}");
        });
        $doc->appendPdf($doc->importPdfBytes(self::sourceBytes()), [1]);

        $reader = PdfReader::fromBytes($doc->output());
        $stream = $reader->resolve($reader->page(1)->contents[0]);
        self::assertInstanceOf(ReadStream::class, $stream);
        self::assertMatchesRegularExpression('~/Tpl1 Do.*\(Top\).*\(1 of 1\)~s', $reader->decodeStream($stream));
    }

    public function testPagesOfOneSourceShareTheirImages(): void
    {
        $doc = new Document();
        $doc->appendPdf($doc->importPdfBytes(self::sourceBytes()));

        self::assertSame(1, substr_count($doc->output(), '/Subtype /Image'));
    }
}
