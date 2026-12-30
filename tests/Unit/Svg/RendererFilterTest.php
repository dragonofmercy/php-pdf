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
        $result = (new Renderer(300))->render($meta);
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
        $result = (new Renderer(300))->render(Parser::parse($svg));
        self::assertSame(2000, $result['embeddedFilters'][0]->widthPx);
    }

    #[DataProvider('expensiveFilters')]
    public function testFilterWorkBeyondTheBudgetThrows(string $primitives, string $size): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000">'
            . '<filter id="f" x="0" y="0" width="1" height="1">' . $primitives . '</filter>'
            . '<rect ' . $size . ' filter="url(#f)"/></svg>';
        $meta = Parser::parse($svg);

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('the limit is 16000000; lower the resolution with Document::setSvgFilterResolution()');
        (new Renderer())->render($meta);
    }

    /** @return iterable<string, array{string, string}> */
    public static function expensiveFilters(): iterable
    {
        yield 'many primitives' => [str_repeat('<feOffset/>', 12), 'width="1000" height="1000"'];
        yield 'many merge inputs' => ['<feMerge>' . str_repeat('<feMergeNode/>', 12) . '</feMerge>', 'width="1000" height="1000"'];
        // 2000 x 2 px, but 10001 passes.
        yield 'many passes on a thin region' => [str_repeat('<feOffset/>', 10000), 'width="1000" height="1"'];
    }

    public function testFilterBudgetIsCumulativePerRender(): void
    {
        // The second region alone uses exactly the budget (2000 x 2000 px x 4 passes);
        // the 50 x 50 px of the first one push the total over it.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000">'
            . '<filter id="a" x="0" y="0" width="1" height="1"/>'
            . '<filter id="b" x="0" y="0" width="1" height="1">' . str_repeat('<feOffset/>', 3) . '</filter>'
            . '<rect width="12" height="12" fill="none" filter="url(#a)"/>'
            . '<rect width="1000" height="1000" fill="none" filter="url(#b)"/></svg>';

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('SVG filters are too heavy to rasterize: 16002500 pixel operations');
        (new Renderer(300))->render(Parser::parse($svg));
    }

    public function testDropShadowOnA1200PxElementIsWithinTheBudget(): void
    {
        // Filters are charged in document order before any is drawn: the second one
        // exceeds the budget by itself, so nothing is rasterized and the message
        // gives what the shadow cost.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000">'
            . '<filter id="shadow"><feGaussianBlur in="SourceAlpha" stdDeviation="3"/><feOffset dx="2" dy="2" result="o"/>'
            . '<feMerge><feMergeNode in="o"/><feMergeNode in="SourceGraphic"/></feMerge></filter>'
            . '<filter id="heavy" x="0" y="0" width="1" height="1">' . str_repeat('<feOffset/>', 4) . '</filter>'
            . '<rect x="50" y="50" width="288" height="288" fill="red" stroke="blue" stroke-width="4" filter="url(#shadow)"/>'
            . '<rect width="1000" height="1000" filter="url(#heavy)"/></svg>';
        $heavyCost = 2000 * 2000 * 5;

        $memoryLimit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '-1'); // the budget alone, whatever memory the machine allows
        try {
            (new Renderer(300))->render(Parser::parse($svg));
            self::fail('Expected a PdfException');
        } catch (PdfException $e) {
            $prefix = 'SVG filters are too heavy to rasterize: ';
            self::assertStringStartsWith($prefix, $e->getMessage());
            $shadowCost = (int) substr($e->getMessage(), strlen($prefix)) - $heavyCost;
            self::assertGreaterThan(1440 * 1440 * 5, $shadowCost); // the filter region, plus the shape
            self::assertLessThan(16_000_000, $shadowCost);
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }
    }

    public function testFilterThatDoesNotFitInMemoryThrows(): void
    {
        $svg = static fn (int $size): string => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">'
            . '<filter id="f"><feOffset/></filter><rect width="' . $size . '" height="' . $size . '" filter="url(#f)"/></svg>';
        $renderer = new Renderer(300);
        $memoryLimit = (string) ini_get('memory_limit');
        $limit = memory_get_usage(true) + 64 * 1024 * 1024;
        ini_set('memory_limit', (string) $limit);
        try {
            self::assertCount(1, $renderer->render(Parser::parse($svg(10)))['embeddedFilters']);

            // 1000 x 1000 px.
            $this->expectException(PdfException::class);
            $this->expectExceptionMessage(
                "memory_limit ({$limit}) allows; lower the resolution with Document::setSvgFilterResolution() or raise memory_limit",
            );
            $renderer->render(Parser::parse($svg(200)));
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }
    }

    /**
     * Everything is charged before anything is drawn, so these throw at once.
     */
    #[DataProvider('expensiveFilteredContent')]
    public function testDrawingWorkInsideAFilterBeyondTheBudgetThrows(string $defs, string $content): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000">'
            . '<filter id="f" filterUnits="userSpaceOnUse" x="0" y="0" width="1000" height="1000"/>'
            . '<defs>' . $defs . '</defs><g filter="url(#f)">' . $content . '</g></svg>';
        $meta = Parser::parse($svg);

        $start = hrtime(true);
        $memoryLimit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '-1'); // the budget alone, whatever memory the machine allows
        try {
            (new Renderer())->render($meta);
            self::fail('Expected a PdfException');
        } catch (PdfException $e) {
            self::assertStringContainsString('SVG filters are too heavy', $e->getMessage());
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    /** @return iterable<string, array{string, string}> */
    public static function expensiveFilteredContent(): iterable
    {
        $uses = '<g id="g0"><rect width="1000" height="1000"/></g>';
        for ($i = 1; $i <= 3; $i++) {
            $uses .= '<g id="g' . $i . '">' . str_repeat('<use href="#g' . ($i - 1) . '"/>', 10) . '</g>';
        }
        yield 'nested use' => [$uses, '<use href="#g3"/>'];

        $zigzag = 'M0 0' . str_repeat('L500 1000L1000 0', 30);
        yield 'many filtered elements' => ['', str_repeat('<rect width="240" height="240" filter="url(#f)"/>', 50)];

        yield 'path with many edges' => ['', '<path d="' . $zigzag . '"/>'];
        yield 'stroke with many edges' => ['', '<path fill="none" stroke="red" d="' . $zigzag . '"/>'];

        $gradient = '<linearGradient id="g"><stop stop-color="red"/><stop offset="1" stop-color="blue"/></linearGradient>';
        yield 'gradient fills' => [$gradient, str_repeat('<rect width="1000" height="1000" fill="url(#g)"/>', 20)];

        $png = base64_encode((string) file_get_contents(__DIR__ . '/../../Golden/assets/png-opaque-rgb-24x12.png'));
        yield 'images' => ['', str_repeat('<image width="1000" height="1000" preserveAspectRatio="none" href="data:image/png;base64,' . $png . '"/>', 20)];
    }
}
