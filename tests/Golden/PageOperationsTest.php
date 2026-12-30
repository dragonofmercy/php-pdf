<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Golden;

use Closure;
use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Form\SignatureField;
use DragonOfMercy\PhpPdf\Modify\PageOperations\DestinationTarget;
use DragonOfMercy\PhpPdf\Outline\Destination;
use DragonOfMercy\PhpPdf\Outline\Link;
use DragonOfMercy\PhpPdf\PdfEditor;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Tests\Support\Qpdf;
use DragonOfMercy\PhpPdf\Unit;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNull;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageOperationsTest extends TestCase
{
    private static function sourceWithOutlinesAndLinks(): string
    {
        $doc = new Document(Unit::PT);
        $p1 = $doc->addPage();
        $p1->link(50, 90, 200, 14, Link::url('https://example.com'));         // URI (keep)
        $p1->link(50, 130, 200, 14, Link::destination(Destination::page(1))); // -> page 2 (deleted)
        $doc->addPage();
        $p3 = $doc->addPage();
        $p3->link(50, 130, 200, 14, Link::destination(Destination::page(0))); // -> page 1 (kept)

        $root = $doc->outline();
        $root->add('Chapter 1', Destination::page(0));
        $root->add('Chapter 2', Destination::page(1)); // -> page 2 (deleted)
        $root->add('Chapter 3', Destination::page(2));
        return $doc->output();
    }

    public function testDeletePagePrunesDanglingRefsAndKeepsOthers(): void
    {
        $src = self::sourceWithOutlinesAndLinks();
        $before = PdfReader::fromBytes($src);
        $deletedPageObj = $before->page(2)->objectNumber;
        self::assertNotNull($deletedPageObj);

        $out = PdfEditor::fromBytes($src)->deletePages(2)->output();
        $reader = PdfReader::fromBytes($out);

        self::assertSame(2, $reader->pageCount());
        self::assertFalse($this->anyDestinationTargets($reader, $deletedPageObj), 'A dangling reference to the deleted page survived');
        self::assertStringContainsString('/URI', $out, 'The external URI link must be preserved');
    }

    public function testReorderKeepsAllReferencesResolvable(): void
    {
        $src = self::sourceWithOutlinesAndLinks();
        $out = PdfEditor::fromBytes($src)->reorderPages([3, 2, 1])->output();
        $reader = PdfReader::fromBytes($out);
        self::assertSame(3, $reader->pageCount());
        self::assertStringContainsString('/S /GoTo', $out);
        self::assertStringContainsString('/URI', $out);
    }

    public function testDeleteOnEncryptedSourcePrunesRefs(): void
    {
        $doc = new Document(Unit::PT);
        $doc->encryption()->userPassword('u')->ownerPassword('o');
        $doc->addPage();
        $doc->addPage();
        $doc->addPage();
        $root = $doc->outline();
        $root->add('Chapter 2', Destination::page(1));
        $src = $doc->output();

        $before = PdfReader::fromBytes($src, 'u');
        $deletedPageObj = $before->page(2)->objectNumber;
        self::assertNotNull($deletedPageObj);

        $out = PdfEditor::fromBytes($src, 'u')->deletePages(2)->output();
        $reader = PdfReader::fromBytes($out, 'u');
        self::assertSame(2, $reader->pageCount());
        self::assertFalse($this->anyDestinationTargets($reader, $deletedPageObj));
    }

    public function testQpdfCheckOnDeletedOutput(): void
    {
        $out = PdfEditor::fromBytes(self::sourceWithOutlinesAndLinks())->deletePages(2)->reorderPages([3, 1])->output();
        $tmp = tempnam(sys_get_temp_dir(), 'phppdf_pageops_');
        self::assertIsString($tmp);
        try {
            file_put_contents($tmp, $out);
            Qpdf::assertCheck($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** @param Closure(PdfEditor): PdfEditor $edit */
    #[DataProvider('editsOfANestedPage')]
    public function testNestedPageKeepsEveryEditOfTheSameOperation(Closure $edit, string $annots, bool $flattened, int $position = 1): void
    {
        $source = self::nestedPageTreeSource();
        $out = $edit(PdfEditor::fromBytes($source))->output();

        self::assertSame(1, substr_count(substr($out, strlen($source)), "\n3 0 obj\n"), 'page 1 must be written once');
        $page = PdfReader::fromBytes($out)->page($position);
        self::assertSame(3, $page->objectNumber);
        self::assertSame('2 0 R', $page->dict->get(Name::of('Parent'))?->toBytes());
        self::assertSame([0.0, 0.0, 300.0, 400.0], $page->mediaBox);
        self::assertSame('<< /F1 9 0 R >>', $page->resources?->get(Name::of('Font'))?->toBytes());
        self::assertSame($flattened, $page->resources->get(Name::of('XObject')) !== null);
        self::assertSame($annots, $page->dict->get(Name::of('Annots'))?->toBytes());

        $tmp = tempnam(sys_get_temp_dir(), 'phppdf_pageops_');
        self::assertIsString($tmp);
        try {
            file_put_contents($tmp, $out);
            Qpdf::assertCheck($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return iterable<string, array{0: Closure(PdfEditor): PdfEditor, 1: string, 2: bool, 3?: int}> */
    public static function editsOfANestedPage(): iterable
    {
        $field = SignatureField::invisible('Client');
        yield 'delete' => [static fn (PdfEditor $e): PdfEditor => $e->deletePages(2), '[8 0 R]', false];
        yield 'flatten and delete' => [static fn (PdfEditor $e): PdfEditor => $e->flattenFields()->deletePages(2), '[]', true];
        yield 'flatten and reorder' => [static fn (PdfEditor $e): PdfEditor => $e->flattenFields()->reorderPages([2, 1]), '[7 0 R]', true, 2];
        yield 'fill, delete and add a signature field' => [
            static fn (PdfEditor $e): PdfEditor => $e->setField('name', 'Alice')->deletePages(2)->addSignatureField(1, $field),
            '[8 0 R 13 0 R]',
            false,
        ];
        yield 'flatten, delete and add a signature field' => [
            static fn (PdfEditor $e): PdfEditor => $e->flattenFields()->deletePages(2)->addSignatureField(1, $field),
            '[14 0 R]',
            true,
        ];
    }

    /**
     * Two pages below an intermediate /Pages node that holds their MediaBox and
     * Resources. Page 1 has a link to page 2 and a text field.
     */
    private static function nestedPageTreeSource(): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 4 0 R >>',
            2 => '<< /Type /Pages /Kids [5 0 R] /Count 2 >>',
            3 => '<< /Type /Page /Parent 5 0 R /Annots [7 0 R 8 0 R] >>',
            4 => '<< /Fields [8 0 R] /DA (/Helv 10 Tf 0 g) /DR << /Font << /Helv 9 0 R >> >> >>',
            5 => '<< /Type /Pages /Parent 2 0 R /Kids [3 0 R 6 0 R] /Count 2 /MediaBox [0 0 300 400] /Resources << /Font << /F1 9 0 R >> >> >>',
            6 => '<< /Type /Page /Parent 5 0 R >>',
            7 => '<< /Type /Annot /Subtype /Link /Rect [10 10 50 30] /Dest [6 0 R /Fit] >>',
            8 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /Rect [10 300 110 320] /AP << /N 10 0 R >> >>',
            9 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            10 => "<< /Type /XObject /Subtype /Form /BBox [0 0 100 20] /Length 3 >>\nstream\n0 g\nendstream",
        ];
        $bytes = "%PDF-1.7\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $number => $body) {
            $xref .= sprintf("%010d 00000 n \n", strlen($bytes));
            $bytes .= "{$number} 0 obj\n{$body}\nendobj\n";
        }
        $startxref = strlen($bytes);

        return $bytes . "xref\n0 11\n{$xref}trailer\n<< /Size 11 /Root 1 0 R >>\nstartxref\n{$startxref}\n%%EOF\n";
    }

    private function anyDestinationTargets(PdfReader $reader, int $pageObj): bool
    {
        $outlines = $reader->catalog()->get(Name::of('Outlines'));
        if ($outlines instanceof PdfReference) {
            $root = $reader->resolve($outlines);
            if ($root instanceof Dictionary && $this->outlineTargets($reader, $root->get(Name::of('First')), $pageObj, 0)) {
                return true;
            }
        }
        for ($i = 1; $i <= $reader->pageCount(); $i++) {
            $annots = $reader->resolve($reader->page($i)->dict->get(Name::of('Annots')) ?? PdfNull::instance());
            if (!$annots instanceof PdfArray) {
                continue;
            }
            foreach ($annots->elements() as $el) {
                $annot = $reader->resolve($el);
                if (!$annot instanceof Dictionary) {
                    continue;
                }
                $dest = $annot->get(Name::of('Dest')) ?? $annot->get(Name::of('A'));
                if ($dest !== null && DestinationTarget::pageObjectNumber($dest, $reader) === $pageObj) {
                    return true;
                }
            }
        }
        return false;
    }

    private function outlineTargets(PdfReader $reader, ?PdfObject $first, int $pageObj, int $depth): bool
    {
        if ($depth > 1000 || !$first instanceof PdfReference) {
            return false;
        }
        $cursor = $first;
        while ($cursor instanceof PdfReference) {
            $item = $reader->resolve($cursor);
            if (!$item instanceof Dictionary) {
                break;
            }
            $dest = $item->get(Name::of('Dest')) ?? $item->get(Name::of('A'));
            if ($dest !== null && DestinationTarget::pageObjectNumber($dest, $reader) === $pageObj) {
                return true;
            }
            if ($this->outlineTargets($reader, $item->get(Name::of('First')), $pageObj, $depth + 1)) {
                return true;
            }
            $cursor = $item->get(Name::of('Next'));
        }
        return false;
    }
}
