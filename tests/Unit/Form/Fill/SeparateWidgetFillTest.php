<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Form\Fill;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Form\Fill\FormFieldInfo;
use DragonOfMercy\PhpPdf\Form\TextField;
use DragonOfMercy\PhpPdf\PdfEditor;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Fills forms written by other tools, where the field and its widgets are separate objects. */
final class SeparateWidgetFillTest extends TestCase
{
    #[DataProvider('checkboxValues')]
    public function testCheckboxValueGoesOnTheFieldAndStateOnEveryWidget(bool $value, string $before, string $after): void
    {
        $widget = "<< /Subtype /Widget /Parent 10 0 R /Rect [10 700 30 720] /AS /{$before} /AP << /N << /Yes 13 0 R /Off 13 0 R >> >> >>";
        $out = PdfEditor::fromBytes(self::form("/FT /Btn /T (agree) /V /{$before}", $widget, $widget))
            ->setField('agree', $value)->output();

        self::assertSame($value, self::field($out, 'agree')->value);
        $reader = PdfReader::fromBytes($out);
        self::assertSame("/{$after}", self::dict($reader, 10)->get(Name::of('V'))?->toBytes());
        self::assertNull(self::dict($reader, 10)->get(Name::of('AS')));
        foreach ([11, 12] as $number) {
            self::assertSame("/{$after}", self::dict($reader, $number)->get(Name::of('AS'))?->toBytes());
            self::assertNull(self::dict($reader, $number)->get(Name::of('V')));
        }
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function checkboxValues(): iterable
    {
        yield 'check' => [true, 'Off', 'Yes'];
        yield 'uncheck' => [false, 'Yes', 'Off'];
    }

    #[DataProvider('drawnFields')]
    public function testEveryWidgetGetsAnAppearanceOfItsOwnSize(string $field, string $value): void
    {
        $out = PdfEditor::fromBytes(self::drawnForm($field))->setField('f', $value)->output();

        self::assertSame($value, self::field($out, 'f')->value);
        $reader = PdfReader::fromBytes($out);
        self::assertNull(self::dict($reader, 10)->get(Name::of('AP')), 'the field itself draws nothing');
        foreach ([11 => '[0 0 100 20]', 12 => '[0 0 200 40]'] as $number => $bbox) {
            $ap = self::dict($reader, $number)->get(Name::of('AP'));
            self::assertInstanceOf(Dictionary::class, $ap);
            self::assertAppearance($reader, $ap->get(Name::of('N')), $bbox, $value);
        }
    }

    #[DataProvider('drawnFields')]
    public function testFillThenFlattenBurnsTheNewValueForEveryWidget(string $field, string $value): void
    {
        $out = PdfEditor::fromBytes(self::drawnForm($field))->setField('f', $value)->flattenFields()->output();

        $reader = PdfReader::fromBytes($out);
        $xobjects = $reader->page(1)->resources?->get(Name::of('XObject'));
        self::assertInstanceOf(Dictionary::class, $xobjects);
        self::assertAppearance($reader, $xobjects->get(Name::of('PXFlat0')), '[0 0 100 20]', $value);
        self::assertAppearance($reader, $xobjects->get(Name::of('PXFlat1')), '[0 0 200 40]', $value);
    }

    /** @return iterable<string, array{string, string}> */
    public static function drawnFields(): iterable
    {
        yield 'text' => ['/FT /Tx', 'Hello'];
        yield 'combobox' => ['/FT /Ch /Ff 131072 /Opt [(red) (blue)]', 'blue'];
        yield 'listbox' => ['/FT /Ch /Opt [(red) (blue)]', 'blue'];
    }

    public function testLiteralStringNamesValuesAndOptionsAreDecoded(): void
    {
        $widget = '<< /Subtype /Widget /Parent 10 0 R /Rect [10 700 110 720] >>';
        $source = self::form('/FT /Ch /Ff 131072 /T (\376\377\000H\000i) /V (caf\351) /Opt [(caf\351) (th\351)]', $widget, $widget);

        $field = self::field($source, 'Hi');
        self::assertSame("caf\u{E9}", $field->value);
        self::assertSame(["caf\u{E9}", "th\u{E9}"], $field->options);

        $out = PdfEditor::fromBytes($source)->setField('Hi', "th\u{E9}")->output();
        self::assertSame("th\u{E9}", self::field($out, 'Hi')->value);
    }

    public function testNonAsciiFormWrittenByThisLibraryStaysReadable(): void
    {
        $doc = new Document();
        $doc->addPage()->field(new TextField(20, 20, 80, 8, name: "pr\u{E9}nom", value: "Zo\u{EB}"));

        self::assertSame("Zo\u{EB}", self::field($doc->output(), "pr\u{E9}nom")->value);
    }

    public function testDefaultAppearanceFontAliasIsMatchedAsRawBytes(): void
    {
        $widget = '<< /Subtype /Widget /Parent 10 0 R /Rect [10 700 110 720] >>';
        $source = self::form('/FT /Tx /T (f) /DA (/Ari\351 10 Tf 0 g)', $widget, $widget, "/Ari\xE9 5 0 R");

        $out = PdfEditor::fromBytes($source)->setField('f', 'Hello')->output();
        $reader = PdfReader::fromBytes($out);
        $ap = self::dict($reader, 11)->get(Name::of('AP'));
        self::assertInstanceOf(Dictionary::class, $ap);
        self::assertStringContainsString("/Ari\xE9 10 Tf", self::content($reader, $ap->get(Name::of('N'))));
    }

    private static function field(string $pdf, string $name): FormFieldInfo
    {
        return PdfEditor::fromBytes($pdf)->field($name) ?? self::fail("Field '{$name}' not found");
    }

    private static function drawnForm(string $field): string
    {
        return self::form(
            "{$field} /T (f)",
            '<< /Subtype /Widget /Parent 10 0 R /Rect [10 700 110 720] /AP << /N 13 0 R >> >>',
            '<< /Subtype /Widget /Parent 10 0 R /Rect [10 600 210 640] /AP << /N 13 0 R >> >>',
        );
    }

    private static function assertAppearance(PdfReader $reader, mixed $ref, string $bbox, string $text): void
    {
        self::assertInstanceOf(PdfReference::class, $ref);
        $stream = $reader->resolve($ref);
        self::assertInstanceOf(ReadStream::class, $stream);
        self::assertSame($bbox, $stream->dict->get(Name::of('BBox'))?->toBytes());
        self::assertStringContainsString("({$text}) Tj", self::content($reader, $ref));
    }

    private static function content(PdfReader $reader, mixed $ref): string
    {
        self::assertInstanceOf(PdfReference::class, $ref);
        $stream = $reader->resolve($ref);
        self::assertInstanceOf(ReadStream::class, $stream);
        return $reader->decodeStream($stream);
    }

    private static function dict(PdfReader $reader, int $number): Dictionary
    {
        $dict = $reader->object($number);
        self::assertInstanceOf(Dictionary::class, $dict);
        return $dict;
    }

    /** One-page form: field 10 with widgets 11 and 12; 13 is a stale appearance stream. */
    private static function form(string $field, string $widget1, string $widget2, string $fonts = '/Helv 5 0 R'): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 4 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Annots [11 0 R 12 0 R] >>',
            4 => "<< /Fields [10 0 R] /DA (/Helv 10 Tf 0 g) /DR << /Font << {$fonts} >> >> >>",
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            10 => "<< {$field} /Kids [11 0 R 12 0 R] >>",
            11 => $widget1,
            12 => $widget2,
            13 => "<< /Type /XObject /Subtype /Form /BBox [0 0 100 20] /Length 3 >>\nstream\n0 g\nendstream",
        ];
        $bytes = "%PDF-1.7\n";
        $xref = '';
        foreach ($objects as $number => $body) {
            $xref .= $number . " 1\n" . sprintf("%010d 00000 n \n", strlen($bytes));
            $bytes .= "{$number} 0 obj\n{$body}\nendobj\n";
        }
        $startxref = strlen($bytes);
        return $bytes . "xref\n0 1\n0000000000 65535 f \n{$xref}trailer\n<< /Size 14 /Root 1 0 R >>\nstartxref\n{$startxref}\n%%EOF\n";
    }
}
