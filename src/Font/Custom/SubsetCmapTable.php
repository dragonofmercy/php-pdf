<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

/**
 * Builds the 'cmap' table of a compact TrueType subset: only the codepoints
 * whose glyph survived subsetting, pointing at the renumbered GIDs.
 *
 * PDF readers select glyphs of a CIDFontType2 through /CIDToGIDMap, not through
 * this table (ISO 32000-1 9.7.4.2), so it only keeps the embedded program a
 * well-formed sfnt that {@see TtfParser} (and the form-fill reader) can parse.
 *
 * Emits a (3,1) format 4 subtable for BMP codepoints, plus a (3,10) format 12
 * subtable when a supplementary-plane codepoint is kept. Format 12 stands alone
 * when the BMP runs overflow format 4. Runs of consecutive codepoints with
 * consecutive GIDs share one segment / group.
 *
 * @internal
 */
final class SubsetCmapTable
{
    private const int BMP_LAST = 0xFFFF;

    /** Format 4 stores its length (16 + 8 per segment, final segment included) as a uint16. */
    private const int FORMAT_4_MAX_RUNS = 8188;

    /**
     * @param array<int, int> $cmap unicode codepoint => original GID
     * @param array<int, int> $newGidByOldGid kept original GID => new GID
     */
    public static function build(array $cmap, array $newGidByOldGid): string
    {
        $kept = [];
        foreach ($cmap as $codepoint => $oldGid) {
            if ($oldGid !== 0 && isset($newGidByOldGid[$oldGid])) {
                $kept[$codepoint] = $newGidByOldGid[$oldGid];
            }
        }
        ksort($kept);

        $bmp = array_filter($kept, static fn (int $cp): bool => $cp < self::BMP_LAST, ARRAY_FILTER_USE_KEY);
        $bmpRuns = self::runs($bmp);
        $fitsFormat4 = count($bmpRuns) <= self::FORMAT_4_MAX_RUNS;
        $subtables = $fitsFormat4 ? [[3, 1, self::format4($bmpRuns)]] : [];
        if (!$fitsFormat4 || count($bmp) !== count($kept)) {
            $subtables[] = [3, 10, self::format12($kept)];
        }

        $header = pack('nn', 0, count($subtables));
        $offset = 4 + 8 * count($subtables);
        $body = '';
        foreach ($subtables as [$platformId, $encodingId, $data]) {
            $header .= pack('nnN', $platformId, $encodingId, $offset + strlen($body));
            $body .= $data;
        }
        return $header . $body;
    }

    /**
     * @param array<int, int> $map codepoint => GID, ascending codepoints
     * @return list<array{int, int, int}> [firstCodepoint, lastCodepoint, firstGid]
     */
    private static function runs(array $map): array
    {
        $runs = [];
        foreach ($map as $cp => $gid) {
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last][1] === $cp - 1 && $runs[$last][2] + ($cp - $runs[$last][0]) === $gid) {
                $runs[$last][1] = $cp;
                continue;
            }
            $runs[] = [$cp, $cp, $gid];
        }
        return $runs;
    }

    /**
     * @param list<array{int, int, int}> $runs BMP runs from {@see runs()}
     */
    private static function format4(array $runs): string
    {
        $runs[] = [self::BMP_LAST, self::BMP_LAST, 0]; // mandatory final segment, maps 0xFFFF to .notdef

        $segCount = count($runs);
        $searchRange = 2;
        $entrySelector = 0;
        while ($searchRange * 2 <= $segCount * 2) {
            $searchRange *= 2;
            $entrySelector++;
        }

        $ends = $starts = $deltas = $rangeOffsets = '';
        foreach ($runs as [$first, $last, $gid]) {
            $ends .= pack('n', $last);
            $starts .= pack('n', $first);
            $deltas .= pack('n', ($gid - $first) & 0xFFFF);
            $rangeOffsets .= pack('n', 0);
        }

        return pack(
            'nnnnnnn',
            4,
            16 + 8 * $segCount,
            0,
            $segCount * 2,
            $searchRange,
            $entrySelector,
            $segCount * 2 - $searchRange,
        ) . $ends . pack('n', 0) . $starts . $deltas . $rangeOffsets;
    }

    /**
     * @param array<int, int> $map codepoint => GID, ascending
     */
    private static function format12(array $map): string
    {
        $runs = self::runs($map);
        $groups = '';
        foreach ($runs as [$first, $last, $gid]) {
            $groups .= pack('NNN', $first, $last, $gid);
        }
        return pack('nnNNN', 12, 0, 16 + 12 * count($runs), 0, count($runs)) . $groups;
    }
}
