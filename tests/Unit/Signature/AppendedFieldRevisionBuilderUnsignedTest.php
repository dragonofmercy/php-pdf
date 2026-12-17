<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Signature;

use DragonOfMercy\PhpPdf\Signature\AppendedFieldRevisionBuilder;
use DragonOfMercy\PhpPdf\Signature\RevisionContext;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\IndirectObject;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use PHPUnit\Framework\TestCase;

final class AppendedFieldRevisionBuilderUnsignedTest extends TestCase
{
    public function testUnsignedFieldHasRequiredGeometryAndNoValue(): void
    {
        $catalog = IndirectObject::of(1, 0, Dictionary::empty()->withEntry(Name::of('Type'), Name::of('Catalog')));
        $acro = IndirectObject::of(2, 0, Dictionary::empty()->withEntry(Name::of('Fields'), PdfArray::of()));
        $page = IndirectObject::of(3, 0, Dictionary::empty()->withEntry(Name::of('Type'), Name::of('Page')));
        $context = new RevisionContext($catalog, $acro, $page, 5, 'AABB');
        $result = (new AppendedFieldRevisionBuilder())->buildUnsigned($context, 'Rent Signature 1', $page, [10, 20, 110, 40]);
        $bytes = implode('', array_map(static fn ($object) => $object->toBytes(), $result['objects']));
        self::assertStringContainsString('/FT /Sig', $bytes);
        self::assertStringContainsString('/Rect [10 20 110 40]', $bytes);
        self::assertStringContainsString('/Ff 2', $bytes);
        self::assertStringContainsString('/T (Rent Signature 1)', $bytes);
        self::assertStringNotContainsString('/V ', $bytes);
        self::assertStringContainsString('/SigFlags 3', $bytes);
    }

    public function testInvalidRectangleIsRejected(): void
    {
        $object = IndirectObject::of(1, 0, Dictionary::empty());
        $this->expectException(\InvalidArgumentException::class);
        (new AppendedFieldRevisionBuilder())->buildUnsigned(new RevisionContext($object, null, $object, 1, ''), 'x', $object, [10, 10, 0, 0]);
    }
}
