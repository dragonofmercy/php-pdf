<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Golden;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Encryption\Reader\IncrementalObjectEncryptor;
use DragonOfMercy\PhpPdf\Form\TextField;
use DragonOfMercy\PhpPdf\Modify\RevisionWriter;
use DragonOfMercy\PhpPdf\PdfEditor;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\IndirectObject;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;
use DragonOfMercy\PhpPdf\Writer\Object\TextString;
use PHPUnit\Framework\TestCase;

/**
 * Flattening an ENCRYPTED form: the burned content streams and re-emitted page
 * objects of the appended revision must be re-encrypted under the source key,
 * so re-reading with the password yields a frozen form (no /AcroForm) whose page
 * content still decrypts.
 */
final class PdfEditorEncryptedFlattenTest extends TestCase
{
    private static function encryptedFormBytes(): string
    {
        $doc = new Document();
        $doc->encryption()->userPassword('test')->ownerPassword('test'); // AES-256 (the library's only write scheme)
        $page = $doc->addPage();
        $page->field(new TextField(20.0, 20.0, 80.0, 8.0, name: 'name'));
        return $doc->output();
    }

    public function testFlattenEncryptedFormRoundTrips(): void
    {
        $editor = PdfEditor::fromBytes(self::encryptedFormBytes(), 'test');
        $editor->setField('name', 'Hello');
        $editor->flattenFields();
        $out = $editor->output();

        $reader = PdfReader::fromBytes($out, 'test');
        self::assertTrue($reader->isEncrypted(), 'flattened file should stay encrypted');
        self::assertNull($reader->catalog()->get(Name::of('AcroForm')), '/AcroForm should be gone');

        // Page-1 content (burned appearance) decrypts and carries a Do operator.
        $page = $reader->page(1);
        $content = '';
        foreach ($page->contents as $ref) {
            $stream = $reader->resolve($ref);
            if ($stream instanceof ReadStream) {
                $content .= $reader->decodeStream($stream);
            }
        }
        self::assertStringContainsString('Do', $content, 'burned appearance must decrypt');
    }

    public function testFlattenNestedFieldKeepsEncryptedParentReadable(): void
    {
        $doc = new Document();
        $doc->encryption()->userPassword('test')->ownerPassword('test');
        $page = $doc->addPage();
        $page->field(new TextField(20.0, 20.0, 80.0, 8.0, name: 'name'));
        $page->field(new TextField(20.0, 40.0, 80.0, 8.0, name: 'city'));

        $out = PdfEditor::fromBytes(self::nestFieldsUnderParent($doc->output()), 'test')
            ->flattenFields(['form.name'])
            ->output();

        $names = array_map(static fn ($f) => $f->name, PdfEditor::fromBytes($out, 'test')->formFields());
        self::assertSame(['form.city'], $names);
    }

    /** Appends a revision that moves every top-level field under a parent named "form". */
    private static function nestFieldsUnderParent(string $bytes): string
    {
        $reader = PdfReader::fromBytes($bytes, 'test');
        $handler = $reader->securityHandler();
        self::assertNotNull($handler);
        $acroRef = $reader->catalog()->get(Name::of('AcroForm'));
        self::assertInstanceOf(PdfReference::class, $acroRef);
        $acroForm = $reader->resolve($acroRef);
        self::assertInstanceOf(Dictionary::class, $acroForm);
        $fields = $acroForm->get(Name::of('Fields'));
        self::assertInstanceOf(PdfArray::class, $fields);

        $parentNumber = $reader->maxObjectNumber() + 1;
        $parent = Dictionary::empty()
            ->withEntry(Name::of('T'), TextString::of('form'))
            ->withEntry(Name::of('Kids'), $fields);

        return (new RevisionWriter())->append(
            reader: $reader,
            priorBytes: $bytes,
            newObjects: [
                IndirectObject::of($parentNumber, 0, $parent),
                IndirectObject::of($acroRef->objectNumber, 0, $acroForm->withEntry(Name::of('Fields'), PdfArray::of(PdfReference::to($parentNumber, 0)))),
            ],
            trailerEntries: $reader->trailer(),
            size: $parentNumber + 1,
            encryptor: new IncrementalObjectEncryptor($handler, static fn (int $n): string => random_bytes(max(1, $n)), $handler->encryptMetadata()),
        );
    }
}
