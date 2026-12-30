<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Form\Fill\FormFieldType;
use DragonOfMercy\PhpPdf\Form\SignatureField;
use DragonOfMercy\PhpPdf\Form\TextField;
use DragonOfMercy\PhpPdf\Outline\Destination;
use DragonOfMercy\PhpPdf\PdfEditor;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Signature\SigningCertificate;
use DragonOfMercy\PhpPdf\Tests\Support\TestCertificate;
use DragonOfMercy\PhpPdf\Unit;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNumber;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;
use PHPUnit\Framework\TestCase;

final class PdfEditorSignatureFieldTest extends TestCase
{
    private static function plainBytes(int $pages = 1, ?string $password = null): string
    {
        $doc = new Document(Unit::PT);
        if ($password !== null) {
            $doc->encryption()->userPassword($password)->ownerPassword($password);
        }
        for ($i = 0; $i < $pages; $i++) {
            $doc->addPage([600.0, 800.0]);
        }
        return $doc->output();
    }

    private static function formBytes(): string
    {
        $doc = new Document();
        $doc->addPage()->field(new TextField(20.0, 20.0, 80.0, 8.0, name: 'name'));
        return $doc->output();
    }

    /** @return array<string, FormFieldType> */
    private static function fieldTypes(string $bytes, ?string $password = null): array
    {
        $types = [];
        foreach (PdfEditor::fromBytes($bytes, $password)->formFields() as $f) {
            $types[$f->name] = $f->type;
        }
        return $types;
    }

    private static function dict(PdfReader $reader, ?PdfObject $value): Dictionary
    {
        self::assertNotNull($value);
        $resolved = $reader->resolve($value);
        self::assertInstanceOf(Dictionary::class, $resolved);
        return $resolved;
    }

    /** @return list<PdfObject> */
    private static function elements(PdfReader $reader, ?PdfObject $value): array
    {
        self::assertNotNull($value);
        $resolved = $reader->resolve($value);
        self::assertInstanceOf(PdfArray::class, $resolved);
        return $resolved->elements();
    }

    /** @return list<float> */
    private static function numbers(PdfReader $reader, ?PdfObject $value): array
    {
        $out = [];
        foreach (self::elements($reader, $value) as $n) {
            self::assertInstanceOf(PdfNumber::class, $n);
            $out[] = (float) $n->value();
        }
        return $out;
    }

    private static function number(PdfReader $reader, ?PdfObject $value): float
    {
        self::assertNotNull($value);
        $resolved = $reader->resolve($value);
        self::assertInstanceOf(PdfNumber::class, $resolved);
        return (float) $resolved->value();
    }

    public function testAddsVisibleFieldToPdfWithoutForm(): void
    {
        $editor = PdfEditor::fromBytes(self::plainBytes(pages: 2));
        $editor->addSignatureField(2, SignatureField::visible(50.0, 100.0, 150.0, 40.0, name: 'Client', required: true));
        $out = $editor->output();

        self::assertSame(['Client' => FormFieldType::Signature], self::fieldTypes($out));

        $reader = PdfReader::fromBytes($out);
        $acroForm = self::dict($reader, $reader->catalog()->get(Name::of('AcroForm')));
        self::assertSame(3.0, self::number($reader, $acroForm->get(Name::of('SigFlags'))));
        self::assertCount(1, self::elements($reader, $acroForm->get(Name::of('Fields'))));

        self::assertNull($reader->page(1)->dict->get(Name::of('Annots')));
        $annots = self::elements($reader, $reader->page(2)->dict->get(Name::of('Annots')));
        self::assertCount(1, $annots);
        $widget = self::dict($reader, $annots[0]);
        // y is measured from the top of the 800pt page: 800 - 100 - 40 = 660.
        self::assertSame([50.0, 660.0, 200.0, 700.0], self::numbers($reader, $widget->get(Name::of('Rect'))));
        self::assertNull($widget->get(Name::of('V')), 'the field must stay unsigned');
        self::assertSame(2.0, self::number($reader, $widget->get(Name::of('Ff'))), 'Required flag');
    }

    public function testInvisibleFieldHasZeroRect(): void
    {
        $out = PdfEditor::fromBytes(self::plainBytes())
            ->addSignatureField(1, SignatureField::invisible('Hidden'))
            ->output();

        $reader = PdfReader::fromBytes($out);
        $annots = self::elements($reader, $reader->page(1)->dict->get(Name::of('Annots')));
        $widget = self::dict($reader, $annots[0]);
        self::assertSame([0.0, 0.0, 0.0, 0.0], self::numbers($reader, $widget->get(Name::of('Rect'))));
    }

    public function testKeepsExistingFieldsAndCanBeSignedLater(): void
    {
        $out = PdfEditor::fromBytes(self::formBytes())
            ->addSignatureField(1, SignatureField::visible(20.0, 60.0, 120.0, 40.0, name: 'Client'))
            ->addSignatureField(1, SignatureField::visible(160.0, 60.0, 120.0, 40.0, name: 'Agent'))
            ->output();

        self::assertSame(
            ['name' => FormFieldType::Text, 'Client' => FormFieldType::Signature, 'Agent' => FormFieldType::Signature],
            self::fieldTypes($out),
        );

        $gen = TestCertificate::generate();
        $signed = PdfEditor::fromBytes($out)
            ->sign(SigningCertificate::fromPkcs12Bytes($gen['p12'], $gen['password']), field: 'Client')
            ->output();
        $reader = PdfReader::fromBytes($signed);
        $fields = self::elements($reader, self::dict($reader, $reader->catalog()->get(Name::of('AcroForm')))->get(Name::of('Fields')));
        self::assertCount(3, $fields, 'signing in place must not add a field');
        $signedWidgets = 0;
        foreach ($fields as $ref) {
            if (self::dict($reader, $ref)->get(Name::of('V')) !== null) {
                $signedWidgets++;
            }
        }
        self::assertSame(1, $signedWidgets);
    }

    public function testSurvivesFlatteningInTheSameOperation(): void
    {
        $out = PdfEditor::fromBytes(self::formBytes())
            ->setField('name', 'Alice')
            ->flattenFields()
            ->addSignatureField(1, SignatureField::visible(20.0, 60.0, 120.0, 40.0, name: 'Client'))
            ->output();

        self::assertSame(['Client' => FormFieldType::Signature], self::fieldTypes($out));
        $reader = PdfReader::fromBytes($out);
        self::assertCount(1, self::elements($reader, $reader->page(1)->dict->get(Name::of('Annots'))));
    }

    public function testSurvivesFillingOneFieldAndFlatteningAnother(): void
    {
        $doc = new Document(Unit::PT);
        $page = $doc->addPage();
        $page->field(new TextField(20.0, 20.0, 80.0, 20.0, name: 'a'));
        $page->field(new TextField(20.0, 50.0, 80.0, 20.0, name: 'b'));
        $out = PdfEditor::fromBytes($doc->output())
            ->setField('a', 'Alice')
            ->flattenFields(['b'])
            ->addSignatureField(1, SignatureField::invisible('Client'))
            ->output();

        self::assertSame(['a' => FormFieldType::Text, 'Client' => FormFieldType::Signature], self::fieldTypes($out));
    }

    public function testSurvivesFlatteningAFormWhoseCatalogWasAlreadyRewritten(): void
    {
        $doc = new Document(Unit::PT);
        $doc->addPage()->field(new TextField(20.0, 20.0, 80.0, 20.0, name: 'a'));
        $doc->addPage();
        $doc->outline()->add('Page 2', Destination::page(1));
        $out = PdfEditor::fromBytes($doc->output())
            ->deletePages(2)
            ->flattenFields()
            ->addSignatureField(1, SignatureField::invisible('Client'))
            ->output();

        self::assertSame(['Client' => FormFieldType::Signature], self::fieldTypes($out));
    }

    public function testSigningAnotherFieldInTheSameOperationKeepsTheNewField(): void
    {
        $gen = TestCertificate::generate();
        $out = PdfEditor::fromBytes(self::plainBytes())
            ->addSignatureField(1, SignatureField::visible(20.0, 60.0, 120.0, 40.0, name: 'Client'))
            ->sign(SigningCertificate::fromPkcs12Bytes($gen['p12'], $gen['password']), field: 'Author')
            ->output();

        self::assertSame(['Client' => FormFieldType::Signature, 'Author' => FormFieldType::Signature], self::fieldTypes($out));
        $reader = PdfReader::fromBytes($out);
        self::assertCount(2, self::elements($reader, $reader->page(1)->dict->get(Name::of('Annots'))));
    }

    public function testWorksOnEncryptedPdf(): void
    {
        $out = PdfEditor::fromBytes(self::plainBytes(password: 'secret'), 'secret')
            ->addSignatureField(1, SignatureField::visible(20.0, 60.0, 120.0, 40.0, name: 'Client'))
            ->output();

        self::assertTrue(PdfReader::fromBytes($out, 'secret')->isEncrypted());
        self::assertSame(['Client' => FormFieldType::Signature], self::fieldTypes($out, 'secret'));
    }

    public function testShiftsRectOnPageWithOffsetMediaBox(): void
    {
        // Same-length patch: the page box starts at (10, 20) instead of the origin.
        $bytes = str_replace('/MediaBox [0 0 600 800]', '/MediaBox [10 20 610 820]', self::plainBytes(), $count);
        self::assertSame(1, $count);

        $out = PdfEditor::fromBytes($bytes)
            ->addSignatureField(1, SignatureField::visible(50.0, 100.0, 150.0, 40.0, name: 'Client'))
            ->output();
        $reader = PdfReader::fromBytes($out);
        $widget = self::dict($reader, self::elements($reader, $reader->page(1)->dict->get(Name::of('Annots')))[0]);
        self::assertSame([60.0, 680.0, 210.0, 720.0], self::numbers($reader, $widget->get(Name::of('Rect'))));
        self::assertInstanceOf(PdfReference::class, $widget->get(Name::of('P')));
    }

    public function testRejectsPageOutOfRange(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('on page 3: the PDF has 2 page(s)');
        PdfEditor::fromBytes(self::plainBytes(pages: 2))->addSignatureField(3, SignatureField::invisible('Client'));
    }

    public function testRejectsNameOfAnExistingField(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage("A form field named 'name' already exists");
        PdfEditor::fromBytes(self::formBytes())->addSignatureField(1, SignatureField::invisible('name'));
    }

    public function testRejectsTheSameNameTwice(): void
    {
        $editor = PdfEditor::fromBytes(self::plainBytes())->addSignatureField(1, SignatureField::invisible('Client'));
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage("A signature field named 'Client' was already added");
        $editor->addSignatureField(1, SignatureField::invisible('Client'));
    }

    public function testRejectsAFieldOnADeletedPage(): void
    {
        $editor = PdfEditor::fromBytes(self::plainBytes(pages: 2))
            ->addSignatureField(2, SignatureField::invisible('Client'))
            ->deletePages(2);
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('that page is being deleted');
        $editor->output();
    }

    public function testRejectsSigningTheNewFieldInTheSameOperation(): void
    {
        $gen = TestCertificate::generate();
        $editor = PdfEditor::fromBytes(self::plainBytes())
            ->addSignatureField(1, SignatureField::invisible('Client'))
            ->sign(SigningCertificate::fromPkcs12Bytes($gen['p12'], $gen['password']), field: 'Client');
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('in the same operation that adds it');
        $editor->output();
    }
}
