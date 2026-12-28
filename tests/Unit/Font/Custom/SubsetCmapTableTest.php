<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Font\Custom;

use DragonOfMercy\PhpPdf\Font\Custom\SfntReader;
use DragonOfMercy\PhpPdf\Font\Custom\SubsetCmapTable;
use PHPUnit\Framework\TestCase;

final class SubsetCmapTableTest extends TestCase
{
    public function testKeepsOnlyCodepointsOfKeptGlyphsAndMergesConsecutiveRuns(): void
    {
        // A,B,C map to consecutive new GIDs (one segment); 'x' is dropped; 'e' stands alone.
        $cmap = [0x41 => 36, 0x42 => 37, 0x43 => 38, 0x65 => 72, 0x78 => 91];
        $table = SubsetCmapTable::build($cmap, [0 => 0, 36 => 1, 37 => 2, 38 => 3, 72 => 4]);

        self::assertSame(1, SfntReader::u16($table, 2), 'one subtable for BMP-only input');
        self::assertSame([3, 1], [SfntReader::u16($table, 4), SfntReader::u16($table, 6)]);
        $sub = SfntReader::u32($table, 8);
        self::assertSame(4, SfntReader::u16($table, $sub));
        self::assertSame(
            [[0x41, 0x43, 1], [0x65, 0x65, 4], [0xFFFF, 0xFFFF, 0]],
            self::format4Segments($table, $sub),
        );
    }

    public function testAddsFormat12SubtableForSupplementaryCodepoints(): void
    {
        $table = SubsetCmapTable::build([0x41 => 10, 0x1F600 => 20], [0 => 0, 10 => 1, 20 => 2]);

        self::assertSame(2, SfntReader::u16($table, 2));
        self::assertSame([3, 10], [SfntReader::u16($table, 12), SfntReader::u16($table, 14)]);
        $sub = SfntReader::u32($table, 16);
        self::assertSame(12, SfntReader::u16($table, $sub));
        self::assertSame(2, SfntReader::u32($table, $sub + 12), 'two groups');
        self::assertSame([0x1F600, 0x1F600, 2], [
            SfntReader::u32($table, $sub + 28),
            SfntReader::u32($table, $sub + 32),
            SfntReader::u32($table, $sub + 36),
        ]);
    }

    public function testFallsBackToFormat12WhenRunsOverflowFormat4(): void
    {
        // Every other codepoint: one run each. 8188 runs is the most a uint16 length can describe.
        $cmap = [];
        for ($gid = 1; $gid <= 8189; $gid++) {
            $cmap[0x100 + 2 * $gid] = $gid;
        }
        $gids = range(0, 8189);

        $overflowing = SubsetCmapTable::build($cmap, $gids);
        self::assertSame(1, SfntReader::u16($overflowing, 2));
        $sub = SfntReader::u32($overflowing, 8);
        self::assertSame(12, SfntReader::u16($overflowing, $sub));
        self::assertSame(8189, SfntReader::u32($overflowing, $sub + 12));

        unset($gids[8189]);
        $fitting = SubsetCmapTable::build($cmap, $gids);
        $sub = SfntReader::u32($fitting, 8);
        self::assertSame(4, SfntReader::u16($fitting, $sub));
        self::assertSame(strlen($fitting) - $sub, SfntReader::u16($fitting, $sub + 2));
    }

    public function testEmptySubsetStillProducesAValidFormat4Subtable(): void
    {
        $table = SubsetCmapTable::build([0x41 => 36], [0 => 0]);

        self::assertSame([[0xFFFF, 0xFFFF, 0]], self::format4Segments($table, SfntReader::u32($table, 8)));
    }

    /**
     * @return list<array{int, int, int}> [startCode, endCode, glyph of startCode]
     */
    private static function format4Segments(string $table, int $offset): array
    {
        $segCount = intdiv(SfntReader::u16($table, $offset + 6), 2);
        $ends = $offset + 14;
        $starts = $ends + 2 * $segCount + 2;
        $deltas = $starts + 2 * $segCount;
        $segments = [];
        for ($i = 0; $i < $segCount; $i++) {
            $start = SfntReader::u16($table, $starts + 2 * $i);
            $segments[] = [
                $start,
                SfntReader::u16($table, $ends + 2 * $i),
                ($start + SfntReader::u16($table, $deltas + 2 * $i)) & 0xFFFF,
            ];
        }
        return $segments;
    }
}
