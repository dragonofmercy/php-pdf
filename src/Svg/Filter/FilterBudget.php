<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Svg\Filter;

use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * Work allowance shared by all the filters of one SVG render, bounding both
 * CPU time and memory. One operation is roughly one filter primitive applied
 * to one pixel.
 *
 * @internal
 */
final class FilterBudget
{
    private const int MAX_OPERATIONS = 16_000_000;

    private int $spent = 0;

    /** Call before doing the work. */
    public function spend(int $operations): void
    {
        $this->spent += $operations;
        if ($this->spent > self::MAX_OPERATIONS) {
            throw new PdfException(
                'SVG filters are too heavy to rasterize: ' . $this->spent . ' pixel operations or more, the limit is '
                . self::MAX_OPERATIONS . '; lower the resolution with Document::setSvgFilterResolution()',
            );
        }
    }
}
