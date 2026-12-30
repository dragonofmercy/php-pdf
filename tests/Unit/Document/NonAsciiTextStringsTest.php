<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Document;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Form\Action\FieldActions;
use DragonOfMercy\PhpPdf\Form\ButtonAction;
use DragonOfMercy\PhpPdf\Form\Checkbox;
use DragonOfMercy\PhpPdf\Form\Combobox;
use DragonOfMercy\PhpPdf\Form\Listbox;
use DragonOfMercy\PhpPdf\Form\PushButton;
use DragonOfMercy\PhpPdf\Form\TextField;
use DragonOfMercy\PhpPdf\Outline\Destination;
use DragonOfMercy\PhpPdf\PdfEditor;
use DragonOfMercy\PhpPdf\Reader\DictReader;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Text a viewer displays must be stored as UTF-16 with a BOM: raw UTF-8 shows as mojibake. */
final class NonAsciiTextStringsTest extends TestCase
{
    private const string TEXT = "R\u{E9}sum\u{E9} \u{4E2D}";

    #[DataProvider('passwords')]
    public function testBookmarkTitle(?string $password): void
    {
        $doc = self::document();
        $doc->outline()->add(self::TEXT, Destination::page(0));
        if ($password !== null) {
            $doc->encryption()->userPassword($password)->ownerPassword('owner');
        }

        $reader = PdfReader::fromBytes($doc->output(), $password);

        self::assertUtf16(self::TEXT, self::at($reader, 'Outlines', 'First', 'Title'));
    }

    /** @return iterable<string, array{?string}> */
    public static function passwords(): iterable
    {
        yield 'plain' => [null];
        yield 'encrypted' => ['secret'];
    }

    public function testTextFieldEntries(): void
    {
        $doc = new Document();
        $doc->addPage()->field(new TextField(
            x: 10,
            y: 10,
            width: 60,
            height: 8,
            name: self::TEXT,
            value: self::TEXT . ' value',
            tooltip: self::TEXT . ' tooltip',
            actions: FieldActions::new()->onFocus('var a = "' . self::TEXT . '";'),
            defaultValue: self::TEXT . ' default',
        ));

        $reader = PdfReader::fromBytes($doc->output());

        self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 0, 'T'));
        self::assertUtf16(self::TEXT . ' value', self::at($reader, 'AcroForm', 'Fields', 0, 'V'));
        self::assertUtf16(self::TEXT . ' default', self::at($reader, 'AcroForm', 'Fields', 0, 'DV'));
        self::assertUtf16(self::TEXT . ' tooltip', self::at($reader, 'AcroForm', 'Fields', 0, 'TU'));
        self::assertUtf16('var a = "' . self::TEXT . '";', self::at($reader, 'AcroForm', 'Fields', 0, 'AA', 'Fo', 'JS'));
    }

    public function testChoiceOptionsAndButtonCaption(): void
    {
        $doc = new Document();
        $page = $doc->addPage();
        $page->field(new Combobox(x: 10, y: 10, width: 60, height: 8, name: 'combo', options: ['a', self::TEXT], value: self::TEXT));
        $page->field(new Listbox(x: 10, y: 30, width: 60, height: 20, name: 'list', options: ["\u{E9}" => self::TEXT], value: "\u{E9}"));
        $page->field(new PushButton(x: 10, y: 60, width: 60, height: 8, name: 'button', caption: self::TEXT, action: ButtonAction::resetForm()));

        $reader = PdfReader::fromBytes($doc->output());

        self::assertSame('(a)', self::at($reader, 'AcroForm', 'Fields', 0, 'Opt', 0)->toBytes());
        self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 0, 'Opt', 1));
        self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 0, 'V'));
        self::assertUtf16("\u{E9}", self::at($reader, 'AcroForm', 'Fields', 1, 'Opt', 0, 0));
        self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 1, 'Opt', 0, 1));
        self::assertUtf16("\u{E9}", self::at($reader, 'AcroForm', 'Fields', 1, 'V'));
        self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 2, 'MK', 'CA'));
    }

    public function testLinkedFieldsShareOneNonAsciiParent(): void
    {
        $doc = new Document();
        $page = $doc->addPage();
        foreach ([10, 100] as $x) {
            $page->field(new TextField(x: $x, y: 10, width: 60, height: 8, name: self::TEXT . ' text', value: self::TEXT, tooltip: self::TEXT));
            $page->field(new Checkbox(x: $x, y: 30, width: 6, height: 6, name: self::TEXT . ' check', tooltip: self::TEXT));
            $page->field(new Combobox(x: $x, y: 50, width: 60, height: 8, name: self::TEXT . ' combo', options: [self::TEXT], value: self::TEXT, tooltip: self::TEXT));
            $page->field(new Listbox(x: $x, y: 70, width: 60, height: 20, name: self::TEXT . ' list', options: [self::TEXT], value: [self::TEXT], multiSelect: true, tooltip: self::TEXT));
        }

        $reader = PdfReader::fromBytes($doc->output());

        foreach (['text', 'check', 'combo', 'list'] as $i => $suffix) {
            self::assertInstanceOf(PdfArray::class, self::at($reader, 'AcroForm', 'Fields', $i, 'Kids'));
            self::assertUtf16(self::TEXT . " {$suffix}", self::at($reader, 'AcroForm', 'Fields', $i, 'T'));
            self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', $i, 'TU'));
        }
        foreach (['V', 'DV'] as $key) {
            self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 0, $key));
            self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 2, $key));
            self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 3, $key, 0));
        }
        self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 2, 'Opt', 0));
        self::assertUtf16(self::TEXT, self::at($reader, 'AcroForm', 'Fields', 3, 'Opt', 0));
    }

    public function testGeneratedFormCanBeFilledByFieldName(): void
    {
        $doc = new Document();
        $doc->addPage()->field(new TextField(x: 10, y: 10, width: 60, height: 8, name: self::TEXT, value: "\u{E9}t\u{E9}"));

        $editor = PdfEditor::fromBytes($doc->output());
        self::assertSame("\u{E9}t\u{E9}", $editor->field(self::TEXT)?->value);
        $filled = PdfEditor::fromBytes($editor->setField(self::TEXT, "\u{E0} jour")->output());

        self::assertSame("\u{E0} jour", $filled->field(self::TEXT)?->value);
        self::assertCount(1, $filled->formFields());
    }

    public function testAttachmentNameAndDescription(): void
    {
        $doc = self::document();
        $doc->attachFile('x', self::TEXT . '.txt', mime: 'text/plain', description: self::TEXT);

        $reader = PdfReader::fromBytes($doc->output());

        self::assertUtf16(self::TEXT . '.txt', self::at($reader, 'Names', 'EmbeddedFiles', 'Names', 0));
        self::assertUtf16(self::TEXT . '.txt', self::at($reader, 'AF', 0, 'F'));
        self::assertUtf16(self::TEXT . '.txt', self::at($reader, 'AF', 0, 'UF'));
        self::assertUtf16(self::TEXT, self::at($reader, 'AF', 0, 'Desc'));
    }

    /** Some viewers compare stored bytes, others the decoded text: one encoding per tree suits both. */
    public function testNameTreeKeysAreSortedAsStored(): void
    {
        // U+FF21 sorts before U+1F600 in UTF-8 but after its surrogate pair in UTF-16.
        $names = ["a\u{E9}", 'b', "\u{FF21}", '10', "\u{1F600}"];
        $sorted = ['10', "a\u{E9}", 'b', "\u{1F600}", "\u{FF21}"];
        $doc = self::document();
        foreach ($names as $name) {
            $doc->addDocumentScript($name, "f('{$name}');");
            $doc->attachFile("content of {$name}", $name);
        }

        $reader = PdfReader::fromBytes($doc->output());

        foreach ($sorted as $i => $name) {
            self::assertUtf16($name, self::at($reader, 'Names', 'JavaScript', 'Names', 2 * $i));
            self::assertSame("f('{$name}');", DictReader::decodeText(self::at($reader, 'Names', 'JavaScript', 'Names', 2 * $i + 1, 'JS')));
            self::assertUtf16($name, self::at($reader, 'Names', 'EmbeddedFiles', 'Names', 2 * $i));
            self::assertSame($name, DictReader::decodeText(self::at($reader, 'Names', 'EmbeddedFiles', 'Names', 2 * $i + 1, 'UF')));
        }
    }

    private static function document(): Document
    {
        $doc = new Document();
        $doc->addPage();
        return $doc;
    }

    /** Follows dictionary keys and array indexes from the catalog, resolving references on the way. */
    private static function at(PdfReader $reader, string|int ...$path): PdfObject
    {
        $value = $reader->catalog();
        foreach ($path as $step) {
            $next = match (true) {
                $value instanceof Dictionary && is_string($step) => $value->get(Name::of($step)),
                $value instanceof PdfArray && is_int($step) => $value->elements()[$step] ?? null,
                default => null,
            };
            $value = $reader->resolve($next ?? self::fail("Nothing at '{$step}'"));
        }
        return $value;
    }

    private static function assertUtf16(string $expected, PdfObject $actual): void
    {
        self::assertStringStartsWith("\xFE\xFF", DictReader::stringBytes($actual) ?? '');
        self::assertSame($expected, DictReader::decodeText($actual));
    }
}
