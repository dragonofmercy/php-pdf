<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Svg\Filter;

use DragonOfMercy\PhpPdf\Svg\FillRule;

/**
 * Fills polygon rings into a RasterBuffer with anti-aliasing via fixed 4x4 integer supersampling.
 *
 * Rings are in device pixel coordinates. Output is byte-identical on every platform because the
 * 16 sub-sample positions are computed from fixed integer offsets, not platform floating-point AA.
 *
 * @internal
 */
final class PolygonFiller
{
    /**
     * Fill polygon rings into the buffer using the given fill rule and RGBA color.
     *
     * @param list<list<array{x: float, y: float}>> $rings
     */
    public static function fill(RasterBuffer $buf, array $rings, FillRule $rule, float $r, float $g, float $b, float $a): void
    {
        if ($rings === []) {
            return;
        }

        $box = self::pixelBox($rings, $buf->width, $buf->height);
        if ($box === null) {
            return;
        }
        [$pxMin, $pyMin, $pxMax, $pyMax] = $box;

        // Precompute flat edge list: [x1, y1, x2, y2] for all rings.
        /** @var list<array{float, float, float, float}> $edges */
        $edges = [];
        foreach ($rings as $ring) {
            $n = count($ring);
            if ($n < 2) {
                continue;
            }
            for ($i = 0; $i < $n; $i++) {
                $p1 = $ring[$i];
                $p2 = $ring[($i + 1) % $n];
                $edges[] = [$p1['x'], $p1['y'], $p2['x'], $p2['y']];
            }
        }

        if ($edges === []) {
            return;
        }

        $evenOdd = $rule === FillRule::EVENODD;
        $sampleCount = ($pxMax - $pxMin + 1) * 4;
        for ($py = $pyMin; $py <= $pyMax; $py++) {
            /** @var array<int, int> $coveredByColumn covered samples of each pixel, by column offset from $pxMin */
            $coveredByColumn = [];
            for ($sy = 0; $sy < 4; $sy++) {
                $sampleY = $py + ($sy + 0.5) / 4.0;
                // An edge crossing the sample line counts for the samples on its left, a
                // prefix of the line: record the winding change at the end of that prefix.
                $deltas = [0 => 0];
                foreach ($edges as $edge) {
                    if (($edge[1] > $sampleY) === ($edge[3] > $sampleY)) {
                        continue;
                    }
                    [$x1, $y1, $x2, $y2] = $edge;
                    $upward = $y1 <= $sampleY;
                    $dy = $y2 - $y1;
                    $cross = ($x2 - $x1) * ($sampleY - $y1);
                    $xIntersect = $cross / $dy + $x1;
                    // Bisect with the exact per-sample test, so rounding cannot move the boundary.
                    $low = 0;
                    $high = $sampleCount;
                    while ($low < $high) {
                        $middle = ($low + $high) >> 1;
                        $sampleX = $pxMin + ($middle + 0.5) / 4.0;
                        if ($evenOdd) {
                            $isLeft = $sampleX < $xIntersect;
                        } else {
                            $side = $cross - ($sampleX - $x1) * $dy;
                            $isLeft = $upward ? $side > 0.0 : $side < 0.0;
                        }
                        if ($isLeft) {
                            $low = $middle + 1;
                        } else {
                            $high = $middle;
                        }
                    }
                    $deltas[$low] = ($deltas[$low] ?? 0) + ($upward || $evenOdd ? 1 : -1);
                }

                krsort($deltas);
                $winding = 0;
                $end = 0;
                foreach ($deltas as $start => $delta) {
                    // $winding holds for the samples $start to $end - 1.
                    if ($evenOdd ? $winding % 2 !== 0 : $winding !== 0) {
                        for ($i = $start; $i < $end; $i = $next) {
                            $next = min($end, ($i | 3) + 1);
                            $coveredByColumn[$i >> 2] = ($coveredByColumn[$i >> 2] ?? 0) + $next - $i;
                        }
                    }
                    $winding += $delta;
                    $end = $start;
                }
            }

            foreach ($coveredByColumn as $column => $covered) {
                $px = $pxMin + $column;
                $coverage = $covered / 16.0;
                $srcA = $a * $coverage;

                // Source-over composite (straight RGBA).
                [$dstR, $dstG, $dstB, $dstA] = $buf->pixel($px, $py);
                $outA = $srcA + $dstA * (1.0 - $srcA);

                if ($outA > 0.0) {
                    $inv = 1.0 / $outA;
                    $outR = ($r * $srcA + $dstR * $dstA * (1.0 - $srcA)) * $inv;
                    $outG = ($g * $srcA + $dstG * $dstA * (1.0 - $srcA)) * $inv;
                    $outB = ($b * $srcA + $dstB * $dstA * (1.0 - $srcA)) * $inv;
                } else {
                    $outR = 0.0;
                    $outG = 0.0;
                    $outB = 0.0;
                }

                $buf->setPixel($px, $py, $outR, $outG, $outB, $outA);
            }
        }
    }

    /**
     * Estimates what fill() costs for these rings, in FilterBudget operations.
     * The weights come from timings: a pixel costs about half an operation,
     * plus a third per edge crossing its row.
     *
     * @param list<list<array{x: float, y: float}>> $rings
     */
    public static function cost(array $rings, int $width, int $height): int
    {
        $points = 0;
        foreach ($rings as $ring) {
            $points += count($ring);
        }
        $cost = 1 + intdiv($points, 4);
        $box = self::pixelBox($rings, $width, $height);
        if ($box === null) {
            return $cost;
        }

        [$pxMin, $pyMin, $pxMax, $pyMax] = $box;
        $crossedRows = 0.0;
        foreach ($rings as $ring) {
            $n = count($ring);
            for ($i = 0; $i < $n; $i++) {
                $y1 = $ring[$i]['y'];
                $y2 = $ring[($i + 1) % $n]['y'];
                $crossedRows += max(0.0, min(max($y1, $y2), $pyMax + 1.0) - max(min($y1, $y2), (float) $pyMin));
            }
        }
        $columns = $pxMax - $pxMin + 1;
        $rows = $pyMax - $pyMin + 1;

        return $cost + intdiv($columns * $rows, 2) + intdiv($columns * (int) $crossedRows, 3) + intdiv($points * $rows, 32);
    }

    /**
     * The pixels covered by the bounding box of the rings, clamped to the
     * buffer, or null when nothing falls inside it.
     *
     * @param list<list<array{x: float, y: float}>> $rings
     * @return array{int, int, int, int}|null first and last column and row: x min, y min, x max, y max
     */
    private static function pixelBox(array $rings, int $width, int $height): ?array
    {
        $minX = PHP_FLOAT_MAX;
        $minY = PHP_FLOAT_MAX;
        $maxX = -PHP_FLOAT_MAX;
        $maxY = -PHP_FLOAT_MAX;

        foreach ($rings as $ring) {
            foreach ($ring as $pt) {
                if ($pt['x'] < $minX) {
                    $minX = $pt['x'];
                }
                if ($pt['y'] < $minY) {
                    $minY = $pt['y'];
                }
                if ($pt['x'] > $maxX) {
                    $maxX = $pt['x'];
                }
                if ($pt['y'] > $maxY) {
                    $maxY = $pt['y'];
                }
            }
        }

        // Clamp to valid pixel indices.
        $pxMin = max(0, (int) floor($minX));
        $pyMin = max(0, (int) floor($minY));
        $pxMax = min($width - 1, (int) floor($maxX));
        $pyMax = min($height - 1, (int) floor($maxY));

        if ($pxMin > $pxMax || $pyMin > $pyMax) {
            return null;
        }

        return [$pxMin, $pyMin, $pxMax, $pyMax];
    }
}
