<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Form;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNumber;

/**
 * Size check shared by the form field value objects.
 *
 * @internal
 */
final class FieldSize
{
    public static function assertPositive(float $width, float $height): void
    {
        if ($width <= 0 || $height <= 0) {
            throw new PdfException(sprintf(
                'Field width and height must be positive, got w=%s h=%s',
                PdfNumber::forMessage($width),
                PdfNumber::forMessage($height),
            ));
        }
    }
}
