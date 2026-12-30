<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Form\TextField;
use DragonOfMercy\PhpPdf\PdfEditor;
use PHPUnit\Framework\TestCase;

final class PdfEditorFlattenApiTest extends TestCase
{
    private static function formBytes(): string
    {
        $doc = new Document();
        $page = $doc->addPage();
        $page->field(new TextField(20.0, 20.0, 80.0, 8.0, name: 'name'));
        return $doc->output();
    }

    public function testFlattenAllIsChainable(): void
    {
        $editor = PdfEditor::fromBytes(self::formBytes());
        self::assertSame($editor, $editor->flattenFields());
    }

    public function testUnknownNamedFieldThrowsWithHint(): void
    {
        $editor = PdfEditor::fromBytes(self::formBytes());
        $this->expectException(PdfException::class);
        $this->expectExceptionMessageMatches('/Unknown form field .nam3./');
        $editor->flattenFields(['nam3']);
    }

    public function testNamedExistingFieldIsAccepted(): void
    {
        $editor = PdfEditor::fromBytes(self::formBytes());
        self::assertSame($editor, $editor->flattenFields(['name']));
    }

    /** Fields written inline in /Fields have no object number of their own. */
    public function testInlineCheckboxesKeepTheirOwnCheckedState(): void
    {
        $widget = static fn (string $state, int $appearance): string => "<< /Type /Annot /Subtype /Widget /Rect [10 10 30 30] /AP << /N << /{$state} {$appearance} 0 R >> >> >>";
        $appearance = "<< /Type /XObject /Subtype /Form /BBox [0 0 10 10] /Length 1 >>\nstream\nn\nendstream";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R /AcroForm 8 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Annots [4 0 R 5 0 R] >>',
            $widget('A', 6),
            $widget('B', 7),
            $appearance,
            $appearance,
            '<< /NeedAppearances true /Fields [<< /FT /Btn /T (one) /V /A /Kids [4 0 R] >> << /FT /Btn /T (two) /V /B /Kids [5 0 R] >>] >>',
        ];
        $pdf = "%PDF-1.7\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $i => $body) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1) . " 0 obj\n{$body}\nendobj\n";
        }
        $start = strlen($pdf);
        $pdf .= "xref\n0 9\n{$xref}trailer\n<< /Size 9 /Root 1 0 R >>\nstartxref\n{$start}\n%%EOF\n";

        $flattened = PdfEditor::fromBytes($pdf)->flattenFields()->output();

        self::assertStringContainsString('/XObject << /PXFlat0 6 0 R /PXFlat1 7 0 R >>', $flattened);
    }
}
