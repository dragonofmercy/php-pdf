<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Svg\Filter;

use DragonOfMercy\PhpPdf\Svg\Filter\BoxBlur;
use DragonOfMercy\PhpPdf\Svg\Filter\RasterBuffer;
use PHPUnit\Framework\TestCase;

final class BoxBlurTest extends TestCase
{
    public function testZeroStdDeviationIsIdentity(): void
    {
        $buf = new RasterBuffer(3, 3);
        $buf->setPixel(1, 1, 1.0, 1.0, 1.0, 1.0);
        $out = BoxBlur::apply($buf, 0.0, 0.0);
        self::assertSame([1.0, 1.0, 1.0, 1.0], $out->pixel(1, 1));
        self::assertSame([0.0, 0.0, 0.0, 0.0], $out->pixel(0, 0));
    }

    public function testBlurSpreadsAlpha(): void
    {
        $buf = new RasterBuffer(9, 9);
        $buf->setPixel(4, 4, 1.0, 1.0, 1.0, 1.0);
        $out = BoxBlur::apply($buf, 2.0, 2.0);
        $centerA = $out->pixel(4, 4)[3];
        $neighborA = $out->pixel(3, 4)[3];
        self::assertLessThan(1.0, $centerA);
        self::assertGreaterThan(0.0, $neighborA);
    }

    public function testBoxSizeFormula(): void
    {
        // 3*sqrt(2*pi)/4 ~= 1.8800; floor(2.0*1.8800 + 0.5) = floor(4.26) = 4
        self::assertSame(4, BoxBlur::boxSizeFor(2.0));
        self::assertSame(0, BoxBlur::boxSizeFor(0.0));
    }

    public function testBoxPassMatchesTheUnclampedSeedLoop(): void
    {
        $pass = new \ReflectionMethod(BoxBlur::class, 'boxPass1D');
        $data = [0.1, 0.7, 0.3, 0.0, 1.0, 0.9, 0.2];
        foreach ([[0, 0], [1, 0], [1, 1], [2, 3], [6, 6], [7, 6], [40, 40]] as [$left, $right]) {
            self::assertSame(self::referencePass($data, $left, $right), $pass->invoke(null, $data, $left, $right));
        }
    }

    public function testHugeStdDeviationIsNotSlowerAndDoesNotOverflow(): void
    {
        $buf = new RasterBuffer(5, 5);
        $buf->setPixel(2, 2, 1.0, 1.0, 1.0, 1.0);
        $start = hrtime(true);
        foreach ([2.0e6, 1.0e19, 1.0e300, INF] as $stdDeviation) {
            self::assertSame(str_repeat("\0", 25), BoxBlur::apply($buf, $stdDeviation, $stdDeviation)->alphaBytes());
        }
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * The original pass, seeding the sum over the whole box.
     *
     * @param list<float> $data
     * @return list<float>
     */
    private static function referencePass(array $data, int $left, int $right): array
    {
        $n = count($data);
        $sum = 0.0;
        for ($k = -$left; $k <= $right; $k++) {
            $sum += $data[$k] ?? 0.0;
        }
        $result = [];
        for ($i = 0; $i < $n; $i++) {
            $result[] = $sum / ($left + $right + 1);
            $sum += $data[$i + $right + 1] ?? 0.0;
            $sum -= $data[$i - $left] ?? 0.0;
        }
        return $result;
    }
}
