<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Font\Custom;

use DragonOfMercy\PhpPdf\Font\Custom\ParsedTtf;
use DragonOfMercy\PhpPdf\Font\Custom\ToUnicodeCMap;
use PHPUnit\Framework\TestCase;

final class ToUnicodeCMapTest extends TestCase
{
    /** @param array<int, int> $cmap */
    private function makeFont(array $cmap): ParsedTtf
    {
        return new ParsedTtf(
            bytes: '', postScriptName: 'Test', unitsPerEm: 1000,
            ascent: 800, descent: -200, capHeight: 700, xHeight: 500,
            bbox: [0, 0, 1000, 1000], italicAngle: 0, weight: 400, flags: 32,
            cmap: $cmap, advanceWidthsByGid: [],
        );
    }

    public function testHeaderAndFooterAreValidPostscript(): void
    {
        $cmap = ToUnicodeCMap::generate($this->makeFont([0x41 => 36]));
        self::assertStringContainsString('/CIDInit /ProcSet findresource begin', $cmap);
        self::assertStringContainsString('begincmap', $cmap);
        self::assertStringContainsString('1 begincodespacerange', $cmap);
        self::assertStringContainsString('<0000> <FFFF>', $cmap);
        self::assertStringContainsString('endcodespacerange', $cmap);
        self::assertStringContainsString('endcmap', $cmap);
    }

    public function testEmitsOneBfcharEntryPerGid(): void
    {
        $cmap = ToUnicodeCMap::generate($this->makeFont([
            0x41 => 36,
            0x42 => 37,
            0xE9 => 233,
        ]));
        self::assertStringContainsString('3 beginbfchar', $cmap);
        self::assertStringContainsString('<0024> <0041>', $cmap);
        self::assertStringContainsString('<0025> <0042>', $cmap);
        self::assertStringContainsString('<00E9> <00E9>', $cmap);
        self::assertStringContainsString('endbfchar', $cmap);
    }

    public function testGid0IsNotEmitted(): void
    {
        $cmap = ToUnicodeCMap::generate($this->makeFont([
            0x41 => 36,
            0x42 => 0,
        ]));
        self::assertStringNotContainsString('<0000> <0042>', $cmap);
        self::assertStringContainsString('1 beginbfchar', $cmap);
    }

    public function testNonBmpCodepointEncodedAsSurrogatePair(): void
    {
        $cmap = ToUnicodeCMap::generate($this->makeFont([0x1F600 => 9000]));
        self::assertStringContainsString('<2328> <D83DDE00>', $cmap);
    }

    public function testHexUppercase(): void
    {
        $cmap = ToUnicodeCMap::generate($this->makeFont([0xab => 200]));
        self::assertStringContainsString('<00C8> <00AB>', $cmap);
    }

    public function testRestrictsEntriesToGivenCids(): void
    {
        $cmap = ToUnicodeCMap::generate($this->makeFont([0x41 => 36, 0x42 => 37, 0x43 => 38]), [0, 37]);

        self::assertStringContainsString("1 beginbfchar\n<0025> <0042>\nendbfchar", $cmap);
        self::assertStringNotContainsString('<0024>', $cmap);
        self::assertStringNotContainsString('<0026>', $cmap);
    }

    public function testSharedGlyphMapsToTheCodepointUsedInTheDocument(): void
    {
        // As in Noto Sans CJK: U+2F00/U+4E00 share a glyph, and so do U+0020/U+00A0.
        $font = $this->makeFont([0x20 => 1, 0xA0 => 1, 0x2F00 => 2, 0x4E00 => 2]);

        $cmap = ToUnicodeCMap::generate($font, usedCodepointByGid: [0 => 0x2603, 1 => 0x20, 2 => 0x4E00]);

        self::assertStringContainsString("2 beginbfchar\n<0001> <0020>\n<0002> <4E00>\nendbfchar", $cmap);
    }

    public function testSharedGlyphNotUsedInTheDocumentMapsToTheLowestCodepoint(): void
    {
        $cmap = ToUnicodeCMap::generate($this->makeFont([0xA0 => 1, 0x20 => 1, 0x3000 => 1]));

        self::assertStringContainsString("1 beginbfchar\n<0001> <0020>\nendbfchar", $cmap);
    }
}
