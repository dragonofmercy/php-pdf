<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Support;

use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use PHPUnit\Framework\Assert;

final class AppearanceStream
{
    /** Decoded /AP /N stream of the first form field that has one, or null. */
    public static function first(PdfReader $reader): ?string
    {
        $catalog = $reader->catalog();
        $acroFormRaw = $catalog->get(Name::of('AcroForm'));
        Assert::assertNotNull($acroFormRaw, '/AcroForm must exist in filled PDF catalog');

        $acroForm = $reader->resolve($acroFormRaw);
        Assert::assertInstanceOf(Dictionary::class, $acroForm);

        $fieldsRaw = $acroForm->get(Name::of('Fields'));
        Assert::assertNotNull($fieldsRaw, '/AcroForm must have /Fields');
        $fields = $reader->resolve($fieldsRaw);
        Assert::assertInstanceOf(PdfArray::class, $fields, '/AcroForm /Fields must resolve to an array');

        foreach ($fields->elements() as $fieldRef) {
            $field = $reader->resolve($fieldRef);
            if (!$field instanceof Dictionary) {
                continue;
            }
            $apRaw = $field->get(Name::of('AP'));
            if ($apRaw === null) {
                continue;
            }
            $ap = $reader->resolve($apRaw);
            if (!$ap instanceof Dictionary) {
                continue;
            }
            $nRaw = $ap->get(Name::of('N'));
            if ($nRaw === null) {
                continue;
            }
            $n = $reader->resolve($nRaw);
            if (!$n instanceof ReadStream) {
                continue;
            }
            return $reader->decodeStream($n);
        }
        return null;
    }
}
