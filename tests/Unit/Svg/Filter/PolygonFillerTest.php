<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Svg\Filter;

use DragonOfMercy\PhpPdf\Svg\Filter\PolygonFiller;
use DragonOfMercy\PhpPdf\Svg\Filter\RasterBuffer;
use DragonOfMercy\PhpPdf\Svg\FillRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PolygonFillerTest extends TestCase
{
    public function testFillsInteriorOpaque(): void
    {
        $buf = new RasterBuffer(10, 10);
        $square = [[['x' => 2.0, 'y' => 2.0], ['x' => 8.0, 'y' => 2.0], ['x' => 8.0, 'y' => 8.0], ['x' => 2.0, 'y' => 8.0]]];
        PolygonFiller::fill($buf, $square, FillRule::NONZERO, 1.0, 0.0, 0.0, 1.0);
        self::assertEqualsWithDelta([1.0, 0.0, 0.0, 1.0], $buf->pixel(5, 5), 1e-9);
        self::assertSame([0.0, 0.0, 0.0, 0.0], $buf->pixel(0, 0));
    }

    public function testEvenOddLeavesHole(): void
    {
        $buf = new RasterBuffer(20, 20);
        $outer = [['x' => 2.0, 'y' => 2.0], ['x' => 18.0, 'y' => 2.0], ['x' => 18.0, 'y' => 18.0], ['x' => 2.0, 'y' => 18.0]];
        $inner = [['x' => 7.0, 'y' => 7.0], ['x' => 13.0, 'y' => 7.0], ['x' => 13.0, 'y' => 13.0], ['x' => 7.0, 'y' => 13.0]];
        PolygonFiller::fill($buf, [$outer, $inner], FillRule::EVENODD, 0.0, 0.0, 0.0, 1.0);
        self::assertSame(0.0, $buf->pixel(10, 10)[3]);
        self::assertEqualsWithDelta(1.0, $buf->pixel(4, 10)[3], 1e-9);
    }

    /**
     * @param list<list<array{x: float, y: float}>> $rings
     * @param list<list<float>> $nonZero expected alpha, by row then column
     * @param list<list<float>> $evenOdd
     */
    #[DataProvider('polygons')]
    public function testFillAndCost(array $rings, array $nonZero, array $evenOdd, int $cost): void
    {
        foreach ([[FillRule::NONZERO, $nonZero], [FillRule::EVENODD, $evenOdd]] as [$rule, $expected]) {
            $buf = new RasterBuffer(8, 4);
            PolygonFiller::fill($buf, $rings, $rule, 1.0, 0.0, 0.0, 1.0);
            $alpha = [];
            for ($y = 0; $y < 4; $y++) {
                for ($x = 0; $x < 8; $x++) {
                    $alpha[$y][$x] = $buf->pixel($x, $y)[3];
                }
            }
            self::assertSame($expected, $alpha, $rule->name);
        }
        self::assertSame($cost, PolygonFiller::cost($rings, 8, 4));
    }

    /** @return iterable<string, array{list<list<array{x: float, y: float}>>, list<list<float>>, list<list<float>>, int}> */
    public static function polygons(): iterable
    {
        $rect = static fn (float $x1, float $y1, float $x2, float $y2): array => [
            ['x' => $x1, 'y' => $y1], ['x' => $x2, 'y' => $y1], ['x' => $x2, 'y' => $y2], ['x' => $x1, 'y' => $y2],
        ];
        $empty = [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];

        yield 'overlapping rectangles' => [
            [$rect(0.0, 0.0, 4.0, 4.0), $rect(2.0, 0.0, 6.0, 4.0)],
            array_fill(0, 4, [1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 0.0, 0.0]),
            array_fill(0, 4, [1.0, 1.0, 0.0, 0.0, 1.0, 1.0, 0.0, 0.0]),
            55,
        ];

        $edge = [0.25, 0.5, 0.25, 0.0, 0.0, 0.0, 0.0, 0.0];
        $partial = [$edge, [0.5, 1.0, 0.5, 0.0, 0.0, 0.0, 0.0, 0.0], $edge, $empty];
        yield 'partly covered pixels' => [[$rect(0.5, 0.5, 2.5, 2.5)], $partial, $partial, 10];

        $slope = [
            [0.75, 0.25, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0],
            [1.0, 1.0, 0.75, 0.25, 0.0, 0.0, 0.0, 0.0],
            [1.0, 1.0, 1.0, 1.0, 0.75, 0.25, 0.0, 0.0],
            [1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 0.75, 0.25],
        ];
        yield 'triangle' => [[[['x' => 0.0, 'y' => 0.0], ['x' => 8.0, 'y' => 4.0], ['x' => 0.0, 'y' => 4.0]]], $slope, $slope, 38];

        $nothing = array_fill(0, 4, $empty);
        yield 'outside the buffer' => [[$rect(20.0, 0.0, 24.0, 4.0)], $nothing, $nothing, 2];
    }
}
