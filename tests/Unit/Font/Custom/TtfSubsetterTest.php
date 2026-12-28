<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Font\Custom;

use DragonOfMercy\PhpPdf\Font\Custom\GlyphClosure;
use DragonOfMercy\PhpPdf\Font\Custom\ParsedTtf;
use DragonOfMercy\PhpPdf\Font\Custom\SfntReader;
use DragonOfMercy\PhpPdf\Font\Custom\TtfParser;
use DragonOfMercy\PhpPdf\Font\Custom\TtfSubsetter;
use PHPUnit\Framework\TestCase;

final class TtfSubsetterTest extends TestCase
{
    private const string FREESANS = __DIR__ . '/../../../Golden/assets/fonts/FreeSans.ttf';
    private const int A_DIAERESIS = 0x00C4; // composite glyph in FreeSans (A + dieresis)

    private function freeSansBytes(): string
    {
        if (!is_file(self::FREESANS)) {
            self::markTestSkipped('FreeSans fixture absent');
        }
        $raw = file_get_contents(self::FREESANS);
        self::assertIsString($raw);
        return $raw;
    }

    /**
     * @param list<int> $codepoints
     * @return array<int, true>
     */
    private function closure(string $raw, array $codepoints): array
    {
        $ttf = TtfParser::parse($raw, 'FreeSans');
        $used = [];
        foreach ($codepoints as $cp) {
            $used[$ttf->cmap[$cp]] = true;
        }
        return GlyphClosure::expand($raw, $used, 'FreeSans');
    }

    /** @return array{ParsedTtf, array<int, true>, array{bytes: string, newGidByOldGid: array<int, int>}} */
    private function smallSubset(): array
    {
        $raw = $this->freeSansBytes();
        $original = TtfParser::parse($raw, 'FreeSans');
        $closure = $this->closure($raw, [ord('A'), ord('B'), ord('C'), ord('a'), ord('e'), self::A_DIAERESIS]);
        return [$original, $closure, TtfSubsetter::subset($raw, $closure, $original->cmap, 'FreeSans')];
    }

    public function testSubsetIsReparseableAndMuchSmaller(): void
    {
        $raw = $this->freeSansBytes();
        [, , $result] = $this->smallSubset();

        self::assertLessThan(strlen($raw) / 50, strlen($result['bytes']), 'subset should be far smaller');
        $reparsed = TtfParser::parse($result['bytes'], 'FreeSans-subset');
        self::assertSame('FreeSans', $reparsed->postScriptName);
    }

    public function testKeptTablesPresentDroppedTablesAbsent(): void
    {
        [, , $result] = $this->smallSubset();
        $dir = SfntReader::directory($result['bytes'], 'sub');

        foreach (['head', 'hhea', 'maxp', 'cmap', 'hmtx', 'name', 'OS/2', 'post', 'glyf', 'loca'] as $keep) {
            self::assertArrayHasKey($keep, $dir, "missing kept table {$keep}");
        }
        foreach (['fpgm', 'prep', 'cvt ', 'GSUB', 'GPOS', 'kern', 'GDEF'] as $dropped) {
            self::assertArrayNotHasKey($dropped, $dir, "dropped table {$dropped} still present");
        }
    }

    public function testLocaIsLongFormatAndHeadFlagPatched(): void
    {
        [, , $result] = $this->smallSubset();
        $sub = $result['bytes'];
        $dir = SfntReader::directory($sub, 'sub');
        self::assertSame(1, SfntReader::u16($sub, $dir['head']['offset'] + 50)); // head.indexToLocFormat
    }

    public function testHeadCheckSumAdjustmentIsValid(): void
    {
        [, , $result] = $this->smallSubset();
        $sub = $result['bytes'];
        $dir = SfntReader::directory($sub, 'sub');

        $headOff = $dir['head']['offset'];
        $adjustment = SfntReader::u32($sub, $headOff + 8);
        $zeroed = substr_replace($sub, "\x00\x00\x00\x00", $headOff + 8, 4);
        $words = unpack('N*', $zeroed);
        self::assertIsArray($words);
        $sum = 0;
        foreach ($words as $w) {
            $sum += is_int($w) ? $w : 0;
        }
        self::assertSame(0xB1B0AFBA, ($sum + $adjustment) & 0xFFFFFFFF);
    }

    public function testGlyphsAreRenumberedInAscendingOriginalOrder(): void
    {
        [, $closure, $result] = $this->smallSubset();
        $oldGids = array_keys($closure);
        sort($oldGids);

        self::assertSame(array_flip($oldGids), $result['newGidByOldGid']);
        self::assertSame(0, $result['newGidByOldGid'][0], '.notdef must stay GID 0');

        $sub = $result['bytes'];
        $dir = SfntReader::directory($sub, 'sub');
        self::assertSame(count($oldGids), SfntReader::u16($sub, $dir['maxp']['offset'] + 4), 'maxp.numGlyphs');
        self::assertSame(count($oldGids), SfntReader::u16($sub, $dir['hhea']['offset'] + 34), 'hhea.numberOfHMetrics');
        self::assertSame(4 * count($oldGids), $dir['hmtx']['length']);
        self::assertSame(4 * (count($oldGids) + 1), $dir['loca']['length']);
    }

    public function testCmapAndWidthsFollowTheRenumbering(): void
    {
        [$original, , $result] = $this->smallSubset();
        $reparsed = TtfParser::parse($result['bytes'], 'FreeSans-subset');
        $map = $result['newGidByOldGid'];

        // Every codepoint whose glyph survived (including composite components such as the
        // dieresis) is kept, pointing at its new GID; all other codepoints are gone.
        $expectedCmap = [];
        foreach ($original->cmap as $cp => $oldGid) {
            if (isset($map[$oldGid]) && $oldGid !== 0) {
                $expectedCmap[$cp] = $map[$oldGid];
            }
        }
        ksort($expectedCmap);
        self::assertSame($expectedCmap, $reparsed->cmap, 'cmap keeps only the subset codepoints, at new GIDs');
        self::assertSame($map[$original->cmap[self::A_DIAERESIS]], $reparsed->cmap[self::A_DIAERESIS]);

        foreach ($map as $oldGid => $newGid) {
            self::assertSame($original->advanceWidthsByGid[$oldGid], $reparsed->advanceWidthsByGid[$newGid]);
        }
    }

    public function testCompositeComponentsPointAtNewGids(): void
    {
        $raw = $this->freeSansBytes();
        [$original, , $result] = $this->smallSubset();
        $map = $result['newGidByOldGid'];
        $composite = $original->cmap[self::A_DIAERESIS];

        $originalComponents = self::components($raw, $composite);
        self::assertNotSame([], $originalComponents, 'fixture glyph must be a composite');
        self::assertSame(
            array_map(static fn (int $gid): int => $map[$gid], $originalComponents),
            self::components($result['bytes'], $map[$composite]),
        );
    }

    public function testPostIsReducedToVersion3Header(): void
    {
        [, , $result] = $this->smallSubset();
        $sub = $result['bytes'];
        $dir = SfntReader::directory($sub, 'sub');

        self::assertSame(32, $dir['post']['length']);
        self::assertSame(0x00030000, SfntReader::u32($sub, $dir['post']['offset']));
    }

    public function testSubsetIsByteDeterministic(): void
    {
        $raw = $this->freeSansBytes();
        $original = TtfParser::parse($raw, 'FreeSans');
        $closure = $this->closure($raw, [ord('A'), ord('e')]);
        self::assertSame(
            TtfSubsetter::subset($raw, $closure, $original->cmap, 'FreeSans'),
            TtfSubsetter::subset($raw, $closure, $original->cmap, 'FreeSans'),
        );
    }

    /**
     * Component glyph indices of a composite glyph, in order ([] for simple glyphs).
     *
     * @return list<int>
     */
    private static function components(string $ttf, int $gid): array
    {
        ['loca' => $loca, 'glyfBase' => $glyfBase] = SfntReader::glyfTables($ttf, 'test');
        $p = $glyfBase + $loca[$gid];
        if ($loca[$gid + 1] === $loca[$gid] || SfntReader::i16($ttf, $p) >= 0) {
            return [];
        }
        $p += 10;
        $components = [];
        do {
            $flags = SfntReader::u16($ttf, $p);
            $components[] = SfntReader::u16($ttf, $p + 2);
            $p += 4 + (($flags & GlyphClosure::ARG_1_AND_2_ARE_WORDS) !== 0 ? 4 : 2);
            $p += match (true) {
                ($flags & GlyphClosure::WE_HAVE_A_SCALE) !== 0 => 2,
                ($flags & GlyphClosure::WE_HAVE_AN_X_AND_Y_SCALE) !== 0 => 4,
                ($flags & GlyphClosure::WE_HAVE_A_TWO_BY_TWO) !== 0 => 8,
                default => 0,
            };
        } while (($flags & GlyphClosure::MORE_COMPONENTS) !== 0);
        return $components;
    }
}
