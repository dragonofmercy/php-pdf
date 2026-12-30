<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Svg;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Svg\EmbeddedFilter;
use DragonOfMercy\PhpPdf\Svg\Parser;
use DragonOfMercy\PhpPdf\Svg\Renderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RendererFilterTest extends TestCase
{
    public function testFilteredElementEmitsImageXObjectReference(): void
    {
        $svg = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">
          <filter id="f"><feGaussianBlur stdDeviation="3"/></filter>
          <rect x="20" y="20" width="60" height="60" fill="red" filter="url(#f)"/>
        </svg>
        SVG;
        $meta = Parser::parse($svg);
        $result = (new Renderer())->render($meta);
        self::assertArrayHasKey('embeddedFilters', $result);
        self::assertCount(1, $result['embeddedFilters']);
        $bytes = $result['bytes'];
        self::assertStringContainsString('/ImF0 Do', $bytes);

        // The 60-unit filter region must rasterize at the filter DPI alone
        // (60 * 300/72 = 250 px), NOT collapsed by the ~0.01 prologue ctm scale
        // (which previously yielded a ~3x3 px near-empty raster).
        $filter = $result['embeddedFilters'][0];
        self::assertInstanceOf(EmbeddedFilter::class, $filter);
        self::assertGreaterThanOrEqual(100, $filter->widthPx);
        self::assertGreaterThanOrEqual(100, $filter->heightPx);
    }

    public function testFilteredTextRendersSharpOnTop(): void
    {
        $svg = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">
          <filter id="f"><feGaussianBlur stdDeviation="3"/></filter>
          <g filter="url(#f)"><rect width="100" height="100" fill="blue"/><text x="10" y="50">Hi</text></g>
        </svg>
        SVG;
        $meta = Parser::parse($svg);
        $result = (new Renderer())->render($meta);
        $bytes = $result['bytes'];
        self::assertStringContainsString('/ImF0 Do', $bytes);
        self::assertStringContainsString('BT', $bytes);
    }

    public function testFilterResolutionIsCappedPerRegion(): void
    {
        // An empty filter over a 1000 x 1 unit region: 4167 px wide at 300 dpi.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000">'
            . '<filter id="f" x="0" y="0" width="1" height="1"/>'
            . '<rect width="1000" height="1" filter="url(#f)"/></svg>';
        $result = (new Renderer())->render(Parser::parse($svg));
        self::assertSame(800, $result['embeddedFilters'][0]->widthPx);
    }

    #[DataProvider('expensiveFilters')]
    public function testFilterWorkBeyondTheBudgetThrows(string $primitives, string $size): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000">'
            . '<filter id="f" x="0" y="0" width="1" height="1">' . $primitives . '</filter>'
            . '<rect ' . $size . ' filter="url(#f)"/></svg>';
        $meta = Parser::parse($svg);

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('the limit is 6000000');
        (new Renderer())->render($meta);
    }

    /** @return iterable<string, array{string, string}> */
    public static function expensiveFilters(): iterable
    {
        yield 'many primitives' => [str_repeat('<feOffset/>', 9), 'width="1000" height="1000"'];
        yield 'many merge inputs' => ['<feMerge>' . str_repeat('<feMergeNode/>', 9) . '</feMerge>', 'width="1000" height="1000"'];
        // 1 px high regions: 800 px x 7501 passes.
        yield 'many passes on a thin region' => [str_repeat('<feOffset/>', 7500), 'width="1000" height="1"'];
    }

    public function testFilterBudgetIsCumulativePerRender(): void
    {
        // The second region alone uses exactly the budget (800 x 750 px x 10 passes);
        // the 50 x 50 px of the first one push the total over it.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000">'
            . '<filter id="a" x="0" y="0" width="1" height="1"/>'
            . '<filter id="b" x="0" y="0" width="1" height="1">' . str_repeat('<feOffset/>', 9) . '</filter>'
            . '<rect width="12" height="12" filter="url(#a)"/>'
            . '<rect width="1000" height="937.5" filter="url(#b)"/></svg>';

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('SVG filters need 6002500 pixel operations');
        (new Renderer())->render(Parser::parse($svg));
    }
}
