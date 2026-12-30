<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Golden;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Form\Checkbox;
use DragonOfMercy\PhpPdf\Form\TextField;
use DragonOfMercy\PhpPdf\PdfEditor;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class FlattenFieldsTest extends TestCase
{
    /** A form with a text field and a checkbox. */
    public static function formBytes(): string
    {
        $doc = new Document();
        $page = $doc->addPage();
        $page->field(new TextField(20.0, 20.0, 80.0, 8.0, name: 'name'));
        $page->field(new Checkbox(20.0, 35.0, 5.0, 5.0, name: 'agree'));
        return $doc->output();
    }

    public function testFillThenFlattenRemovesAcroForm(): void
    {
        $editor = PdfEditor::fromBytes(self::formBytes());
        $editor->setField('name', 'Hello');
        $editor->setField('agree', true);
        $editor->flattenFields();
        $out = $editor->output();

        $reader = PdfReader::fromBytes($out);

        // The catalog no longer carries /AcroForm (all fields flattened).
        self::assertNull($reader->catalog()->get(Name::of('AcroForm')), '/AcroForm should be gone');

        // The page content references a burned XObject (the appearance Do).
        $page = $reader->page(1);
        $content = '';
        foreach ($page->contents as $ref) {
            $stream = $reader->resolve($ref);
            if ($stream instanceof \DragonOfMercy\PhpPdf\Reader\ReadStream) {
                $content .= $reader->decodeStream($stream);
            }
        }
        self::assertStringContainsString('Do', $content, 'burned appearance Do operator expected');
    }

    public function testFlattenSubsetKeepsOtherFieldInteractive(): void
    {
        $editor = PdfEditor::fromBytes(self::formBytes());
        $editor->setField('name', 'Hello');
        $editor->setField('agree', true);
        $editor->flattenFields(['name']); // flatten only the text field
        $out = $editor->output();

        $reader = PdfReader::fromBytes($out);

        // /AcroForm survives with the checkbox still present.
        $acro = $reader->catalog()->get(Name::of('AcroForm'));
        self::assertNotNull($acro, '/AcroForm must remain for the un-flattened field');

        // The remaining field is the checkbox.
        $editor2 = PdfEditor::fromBytes($out);
        $names = array_map(static fn ($f) => $f->name, $editor2->formFields());
        self::assertContains('agree', $names);
        self::assertNotContains('name', $names, 'flattened field must be gone');
    }

    public function testFlattenRegeneratesStaleAppearanceWhenNeedAppearancesIsTrue(): void
    {
        // Filling generates an /AP showing "Old" and sets /NeedAppearances false.
        $filler = PdfEditor::fromBytes(self::formBytes());
        $filler->setField('name', 'Old');
        $bytes = $filler->output();
        // Same-length patches keep xref offsets valid: /V becomes "New" (UTF-16BE)
        // while the /AP still shows "Old", and the form asks viewers to regenerate.
        $stale = str_replace(
            ['/V <FEFF004F006C0064>', '/NeedAppearances false'],
            ['/V <FEFF004E00650077>', '/NeedAppearances true '],
            $bytes,
            $count,
        );
        self::assertSame(2, $count);

        $editor = PdfEditor::fromBytes($stale);
        $editor->flattenFields();
        $reader = PdfReader::fromBytes($editor->output());

        $burned = $reader->page(1)->dict;
        foreach (['Resources', 'XObject', 'PXFlat0'] as $key) {
            self::assertInstanceOf(Dictionary::class, $burned);
            $entry = $burned->get(Name::of($key));
            self::assertNotNull($entry, "missing /{$key}");
            $burned = $reader->resolve($entry);
        }
        self::assertInstanceOf(ReadStream::class, $burned);
        $appearance = $reader->decodeStream($burned);
        self::assertStringContainsString('(New)', $appearance);
        self::assertStringNotContainsString('(Old)', $appearance);
    }

    public function testNeedAppearancesFalseOnPartialFlatten(): void
    {
        $editor = PdfEditor::fromBytes(self::formBytes());
        $editor->flattenFields(['name']);
        $out = $editor->output();
        self::assertStringContainsString('/NeedAppearances false', $out);
    }

    /** A form with a text field plus an (unsigned) signature field. */
    public static function formWithSignatureBytes(): string
    {
        $doc = new Document();
        $page = $doc->addPage();
        $page->field(new TextField(20.0, 20.0, 80.0, 8.0, name: 'name'));
        $page->field(\DragonOfMercy\PhpPdf\Form\SignatureField::visible(20.0, 40.0, 60.0, 20.0, 'sig1'));
        return $doc->output();
    }

    public function testFlattenAllPreservesSignatureField(): void
    {
        $editor = PdfEditor::fromBytes(self::formWithSignatureBytes());
        $editor->setField('name', 'Hello');
        $editor->flattenFields();            // flatten-all
        $out = $editor->output();

        // /AcroForm must survive because the signature field is not flattened.
        $reader = PdfReader::fromBytes($out);
        self::assertNotNull($reader->catalog()->get(Name::of('AcroForm')), '/AcroForm must remain for the signature field');

        $editor2 = PdfEditor::fromBytes($out);
        $names = array_map(static fn ($f) => $f->name, $editor2->formFields());
        self::assertContains('sig1', $names, 'signature field must be preserved');
        self::assertNotContains('name', $names, 'text field must be flattened away');
    }

    public function testNamingASignatureFieldForFlattenIsRejected(): void
    {
        $editor = PdfEditor::fromBytes(self::formWithSignatureBytes());
        $this->expectException(\DragonOfMercy\PhpPdf\Exception\PdfException::class);
        $this->expectExceptionMessageMatches('/Signature.*cannot be flattened/');
        $editor->flattenFields(['sig1']);
    }

    public function testPikepdfSeesNoAcroFormAfterFlattenAll(): void
    {
        $python = (new ExecutableFinder())->find('python') ?? (new ExecutableFinder())->find('python3');
        if ($python === null) {
            self::markTestSkipped('python not on PATH; cross-tool pikepdf anchor skipped');
        }
        $pikepdfPath = getenv('PHPPDF_PIKEPDF_PATH') ?: 'C:/Temp/PhpPdf/pyenc';
        if (!is_dir($pikepdfPath)) {
            self::markTestSkipped("pikepdf install absent at {$pikepdfPath}; cross-tool anchor skipped");
        }

        $editor = PdfEditor::fromBytes(self::formBytes());
        $editor->setField('name', 'Hello');
        $editor->setField('agree', true);
        $editor->flattenFields();
        $out = $editor->output();

        $tmpPdf = (string) tempnam(sys_get_temp_dir(), 'phppdf_flat_');
        $tmpScript = (string) tempnam(sys_get_temp_dir(), 'phppdf_flatpy_');
        try {
            file_put_contents($tmpPdf, $out);
            file_put_contents($tmpScript, <<<'PY'
                import sys
                import pikepdf
                with pikepdf.open(sys.argv[1]) as pdf:
                    root = pdf.Root
                    has_form = '/AcroForm' in root and len(getattr(root.AcroForm, 'Fields', [])) > 0
                    print('FORM=' + ('yes' if has_form else 'no'))
                    page = pdf.pages[0]
                    annots = page.get('/Annots', [])
                    print('ANNOTS=' + str(len(annots)))
                PY);

            $process = new Process([$python, $tmpScript, $tmpPdf], env: ['PYTHONPATH' => $pikepdfPath]);
            $process->run();
            $stdout = $process->getOutput();
            $stderr = $process->getErrorOutput();

            if (str_contains($stderr, 'ModuleNotFoundError') || str_contains($stderr, 'ImportError')) {
                self::markTestSkipped('pikepdf module not importable; cross-tool anchor skipped: ' . trim($stderr));
            }

            self::assertSame(0, $process->getExitCode(), "pikepdf failed. stdout=[{$stdout}] stderr=[{$stderr}]");
            self::assertStringContainsString('FORM=no', $stdout, "pikepdf should see no interactive form. stdout=[{$stdout}]");
            self::assertStringContainsString('ANNOTS=0', $stdout, "pikepdf should see no widget annotations. stdout=[{$stdout}]");
        } finally {
            @unlink($tmpPdf);
            @unlink($tmpScript);
        }
    }

    public function testFlattenKeepsImagesOfAnIndirectXObjectDictionary(): void
    {
        $out = self::flattenHandBuiltForm('10 0 R', '10 0 R', [
            10 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /V (x) /Rect [10 700 110 720] /AP << /N 13 0 R >> >>',
            14 => '<< /Im0 13 0 R >>',
        ], '/Resources << /XObject 14 0 R >>');

        $resources = PdfReader::fromBytes($out)->page(1)->resources;
        self::assertNotNull($resources);
        $xobjects = $resources->get(Name::of('XObject'));
        self::assertInstanceOf(Dictionary::class, $xobjects);
        self::assertNotNull($xobjects->get(Name::of('Im0')), 'existing image must survive');
        self::assertNotNull($xobjects->get(Name::of('PXFlat0')), 'burned appearance must be registered');
    }

    #[DataProvider('invisibleWidgetFlags')]
    public function testFlattenStripsButDoesNotBurnInvisibleWidgets(string $flags): void
    {
        $out = self::flattenHandBuiltForm('10 0 R 11 0 R', '10 0 R', [
            10 => "<< /Type /Annot /Subtype /Widget /F {$flags} /FT /Tx /T (secret) /V (x) /Rect [10 700 110 720] /AP << /N 13 0 R >> >>",
            11 => '<< /Type /Annot /Subtype /Link /Rect [0 0 10 10] >>',
            14 => '34',
        ]);

        self::assertFlattenedWithoutBurn($out, '[11 0 R]');
    }

    /** @return iterable<string, array{string}> */
    public static function invisibleWidgetFlags(): iterable
    {
        yield 'hidden' => ['2'];
        yield 'no view' => ['32'];
        yield 'print and no view' => ['36'];
        yield 'indirect flags' => ['14 0 R'];
    }

    #[DataProvider('uncheckedButtonsWithoutOffAppearance')]
    public function testFlattenUncheckedButtonWithoutOffAppearanceDrawsNothing(string $entries): void
    {
        $out = self::flattenHandBuiltForm('10 0 R', '10 0 R', [
            10 => "<< /Type /Annot /Subtype /Widget /FT /Btn /T (agree) /Rect [10 700 30 720] {$entries} >>",
            14 => '<< /Yes 13 0 R >>',
        ]);

        self::assertFlattenedWithoutBurn($out, '[]');
    }

    /** @return iterable<string, array{string}> */
    public static function uncheckedButtonsWithoutOffAppearance(): iterable
    {
        yield 'checkbox' => ['/V /Off /AS /Off /AP << /N << /Yes 13 0 R >> >>'];
        yield 'checkbox, indirect state dictionary' => ['/V /Off /AS /Off /AP << /N 14 0 R >>'];
        yield 'checkbox without any appearance' => ['/V /Off'];
        yield 'radio without any appearance' => ['/Ff 32768'];
        yield 'radio, other option chosen' => ['/Ff 32768 /V /Other /AS /Off /AP << /N << /Yes 13 0 R >> >>'];
    }

    public function testFlattenCheckedButtonWithIndirectStateDictionaryIsBurned(): void
    {
        $out = self::flattenHandBuiltForm('10 0 R', '10 0 R', [
            10 => '<< /Type /Annot /Subtype /Widget /FT /Btn /T (agree) /V /Yes /AS /Yes /Rect [10 700 30 720] /AP << /N 14 0 R >> >>',
            14 => '<< /Yes 13 0 R >>',
        ]);

        $resources = PdfReader::fromBytes($out)->page(1)->resources;
        self::assertSame('<< /XObject << /PXFlat0 13 0 R >> >>', $resources?->toBytes());
    }

    #[DataProvider('needAppearances')]
    public function testFlattenBurnsTheStateTheWidgetShowsWhenTheFieldHasNoValue(string $formEntries): void
    {
        $out = self::flattenHandBuiltForm('10 0 R', '10 0 R', [
            4 => "<< /Fields [10 0 R] {$formEntries} >>",
            10 => '<< /Type /Annot /Subtype /Widget /FT /Btn /T (agree) /AS /Yes /Rect [10 700 30 720] /AP << /N << /Yes 13 0 R >> >> >>',
        ]);

        self::assertSame('<< /XObject << /PXFlat0 13 0 R >> >>', PdfReader::fromBytes($out)->page(1)->resources?->toBytes());
    }

    /** @return iterable<string, array{string}> */
    public static function needAppearances(): iterable
    {
        yield 'appearances up to date' => [''];
        yield 'stale appearances' => ['/NeedAppearances true'];
    }

    /** @param array<string, string|bool> $fill */
    #[DataProvider('twoWidgetCheckboxes')]
    public function testFlattenBurnsOneOfTwoCheckboxWidgetsWithDifferentStates(string $value, string $formEntries, array $fill, string $burned): void
    {
        $out = self::flattenHandBuiltForm('10 0 R 11 0 R', '9 0 R', [
            4 => "<< /Fields [9 0 R] {$formEntries} >>",
            9 => "<< /FT /Btn /T (agree) {$value} /Kids [10 0 R 11 0 R] >>",
            10 => '<< /Type /Annot /Subtype /Widget /Parent 9 0 R /Rect [10 700 30 720] /AP << /N << /A 13 0 R >> >> >>',
            11 => '<< /Type /Annot /Subtype /Widget /Parent 9 0 R /Rect [40 700 60 720] /AP << /N << /B 14 0 R >> >> >>',
            14 => "<< /Type /XObject /Subtype /Form /BBox [0 0 100 20] /Length 3 >>\nstream\n1 g\nendstream",
        ], fill: $fill);

        self::assertSame("<< /XObject << /PXFlat0 {$burned} >> >>", PdfReader::fromBytes($out)->page(1)->resources?->toBytes());
    }

    /** @return iterable<string, array{string, string, array<string, string|bool>, string}> */
    public static function twoWidgetCheckboxes(): iterable
    {
        yield 'filled: the state setField() picks' => ['/V /Off', '', ['agree' => true], '13 0 R'];
        yield 'not filled: the stored value' => ['/V /B', '', [], '14 0 R'];
        yield 'not filled, stale appearances' => ['/V /B', '/NeedAppearances true', [], '14 0 R'];
    }

    public function testFlattenCheckedButtonWithoutAnyAppearanceStateStillThrows(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage("Cannot flatten field 'agree': widget has no appearance stream to burn");
        self::flattenHandBuiltForm('10 0 R', '10 0 R', [
            10 => '<< /Type /Annot /Subtype /Widget /FT /Btn /T (agree) /V /Yes /AS /Yes /Rect [10 700 30 720] /AP << /N << >> >> >>',
        ]);
    }

    public function testFlattenNestedFieldDropsEmptiedParentsAndAcroForm(): void
    {
        $out = self::flattenHandBuiltForm('10 0 R', '8 0 R', [
            8 => '<< /T (form) /Kids [9 0 R] >>',
            9 => '<< /T (address) /Parent 8 0 R /Kids [10 0 R] >>',
            10 => '<< /Type /Annot /Subtype /Widget /Parent 9 0 R /FT /Tx /T (city) /V (x) /Rect [10 700 110 720] /AP << /N 13 0 R >> >>',
        ]);

        self::assertSame([], PdfEditor::fromBytes($out)->formFields());
        self::assertNull(PdfReader::fromBytes($out)->catalog()->get(Name::of('AcroForm')));
    }

    public function testFlattenNestedFieldKeepsSiblingsOfTheRemovedField(): void
    {
        $text = '/Type /Annot /Subtype /Widget /FT /Tx /V (x) /Rect [10 700 110 720] /AP << /N 13 0 R >>';
        $out = self::flattenHandBuiltForm('10 0 R 11 0 R', '8 0 R', [
            8 => '<< /T (form) /Kids [9 0 R 11 0 R] >>',
            9 => '<< /T (address) /Parent 8 0 R /Kids [10 0 R] >>',
            10 => "<< {$text} /Parent 9 0 R /T (city) >>",
            11 => "<< {$text} /Parent 8 0 R /T (name) >>",
        ], names: ['form.address.city']);

        $names = array_map(static fn ($f) => $f->name, PdfEditor::fromBytes($out)->formFields());
        self::assertSame(['form.name'], $names);
        self::assertSame('<< /T (form) /Kids [11 0 R] >>', PdfReader::fromBytes($out)->object(8)->toBytes());
    }

    private static function assertFlattenedWithoutBurn(string $out, string $expectedAnnots): void
    {
        $reader = PdfReader::fromBytes($out);
        $page = $reader->page(1);
        self::assertSame($expectedAnnots, $page->dict->get(Name::of('Annots'))?->toBytes());
        self::assertSame([], $page->contents, 'nothing may be drawn');
        self::assertNull($reader->catalog()->get(Name::of('AcroForm')));
    }

    /**
     * Flattens a one-page form written by hand, as another tool would produce it.
     * Object 13 is an appearance stream.
     *
     * @param array<int, string> $objects extra objects, number => body
     * @param ?list<string> $names
     * @param array<string, string|bool> $fill field values set before flattening
     */
    private static function flattenHandBuiltForm(string $annots, string $fields, array $objects, string $pageExtra = '', ?array $names = null, array $fill = []): string
    {
        $objects += [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 4 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Annots [{$annots}] {$pageExtra} >>",
            4 => "<< /Fields [{$fields}] >>",
            13 => "<< /Type /XObject /Subtype /Form /BBox [0 0 100 20] /Length 3 >>\nstream\n0 g\nendstream",
        ];
        $bytes = "%PDF-1.7\n";
        $xref = '';
        foreach ($objects as $number => $body) {
            $xref .= $number . " 1\n" . sprintf("%010d 00000 n \n", strlen($bytes));
            $bytes .= "{$number} 0 obj\n{$body}\nendobj\n";
        }
        $startxref = strlen($bytes);
        $bytes .= "xref\n0 1\n0000000000 65535 f \n{$xref}trailer\n<< /Size 15 /Root 1 0 R >>\nstartxref\n{$startxref}\n%%EOF\n";

        $pdf = PdfEditor::fromBytes($bytes);
        foreach ($fill as $name => $value) {
            $pdf->setField($name, $value);
        }
        return $pdf->flattenFields($names)->output();
    }
}
