<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Form;

use DragonOfMercy\PhpPdf\Color;
use DragonOfMercy\PhpPdf\Svg\Format;

/**
 * Generates the /On and /Off appearance stream contents for a Radio widget.
 * The /On state draws a filled circle (4 cubic Bezier approximation) at 50%
 * of the available radius so the /MK /BC border (if any) remains visible
 * around the dot. The /Off state is intentionally empty.
 *
 * @internal
 */
final class RadioAppearance
{
    /** Bezier circle approximation constant. */
    private const float K = 0.5522847498;

    /**
     * @return array{onContent: string, offContent: string, bbox: array{float, float, float, float}}
     */
    public static function generate(float $widthPt, float $heightPt, Color $textColor): array
    {
        $cx = $widthPt / 2.0;
        $cy = $heightPt / 2.0;
        $r = min($widthPt, $heightPt) / 2.0 * 0.5;
        $k = $r * self::K;

        $colorOp = self::colorOp($textColor);
        $onContent = sprintf(
            "q\n%s rg\n%s %s m\n%s %s %s %s %s %s c\n%s %s %s %s %s %s c\n%s %s %s %s %s %s c\n%s %s %s %s %s %s c\n f\nQ\n",
            $colorOp,
            Format::num($cx - $r), Format::num($cy),
            Format::num($cx - $r), Format::num($cy + $k),
            Format::num($cx - $k), Format::num($cy + $r),
            Format::num($cx),       Format::num($cy + $r),
            Format::num($cx + $k), Format::num($cy + $r),
            Format::num($cx + $r), Format::num($cy + $k),
            Format::num($cx + $r), Format::num($cy),
            Format::num($cx + $r), Format::num($cy - $k),
            Format::num($cx + $k), Format::num($cy - $r),
            Format::num($cx),       Format::num($cy - $r),
            Format::num($cx - $k), Format::num($cy - $r),
            Format::num($cx - $r), Format::num($cy - $k),
            Format::num($cx - $r), Format::num($cy),
        );

        return [
            'onContent' => $onContent,
            'offContent' => '',
            'bbox' => [0.0, 0.0, $widthPt, $heightPt],
        ];
    }

    private static function colorOp(Color $c): string
    {
        $components = $c->rgbComponents();
        return sprintf('%s %s %s', Format::num($components[0]), Format::num($components[1]), Format::num($components[2]));
    }
}
