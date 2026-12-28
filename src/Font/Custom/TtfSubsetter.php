<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * Produces a compact subset of a TrueType font: the closure glyphs are
 * renumbered to new GIDs 0..n-1 in ascending original-GID order (GID 0, the
 * .notdef glyph, stays 0), and every glyph-indexed table is rebuilt for those
 * n glyphs only:
 *   - glyf/loca: closure glyphs copied, composite component indices remapped;
 *     loca is always long format (head.indexToLocFormat patched to 1)
 *   - hmtx: one longHorMetric per new GID (hhea.numberOfHMetrics patched to n)
 *   - maxp: numGlyphs patched to n
 *   - cmap: rebuilt with only the closure's codepoints, pointing at new GIDs
 *     (format 4, plus format 12 when a supplementary-plane codepoint is used)
 *   - post: reduced to a version 3.0 header (no glyph names)
 * OS/2 and name are copied byte-for-byte; every other table is dropped. The
 * table directory, per-table checksums and head.checkSumAdjustment are
 * recomputed.
 *
 * Content streams keep addressing glyphs by their original GID, which is the
 * CID under Identity-H; the returned map (original GID => new GID) becomes the
 * CIDFont's /CIDToGIDMap stream (ISO 32000-1 9.7.4.2).
 *
 * Output is byte-deterministic for a given (bytes, closure, cmap): fixed table
 * order (ascending tag), fixed 4-byte zero padding, ascending GID iteration.
 *
 * @internal
 */
final class TtfSubsetter
{
    private const int HEAD_CHECKSUM_ADJUSTMENT_OFFSET = 8;
    private const int HHEA_NUMBER_OF_HMETRICS_OFFSET = 34;
    private const int POST_HEADER_LENGTH = 32;
    private const string POST_VERSION_3 = "\x00\x03\x00\x00";

    /** @var list<string> */
    private const array COPY_VERBATIM = ['OS/2', 'name'];

    /**
     * @param array<int, true> $closure original GIDs to keep (must contain 0 and every composite component)
     * @param array<int, int> $cmap unicode codepoint => original GID, as parsed from the font
     * @return array{bytes: string, newGidByOldGid: array<int, int>}
     */
    public static function subset(string $ttf, array $closure, array $cmap, string $context): array
    {
        ['dir' => $dir, 'loca' => $origLoca, 'glyfBase' => $glyfBase] = SfntReader::glyfTables($ttf, $context);
        foreach (['hhea', 'hmtx', 'post'] as $required) {
            if (!isset($dir[$required])) {
                throw new PdfException("Cannot subset font '{$context}': missing required '{$required}' table");
            }
        }

        $oldGids = array_keys($closure + [0 => true]);
        sort($oldGids);
        $newGidByOldGid = array_flip($oldGids);
        $numGlyphs = count($oldGids);

        $glyf = '';
        $locaBytes = '';
        foreach ($oldGids as $oldGid) {
            $locaBytes .= pack('N', strlen($glyf));
            $start = $origLoca[$oldGid];
            $glyph = substr($ttf, $glyfBase + $start, $origLoca[$oldGid + 1] - $start);
            $glyph = self::remapComponents($glyph, $newGidByOldGid, $context);
            $glyf .= $glyph . str_repeat("\x00", (4 - strlen($glyph) % 4) % 4);
        }
        $locaBytes .= pack('N', strlen($glyf));

        $head = self::table($ttf, $dir, 'head');
        $head = substr_replace($head, pack('n', 1), SfntReader::HEAD_INDEX_TO_LOC_FORMAT_OFFSET, 2);
        $head = substr_replace($head, "\x00\x00\x00\x00", self::HEAD_CHECKSUM_ADJUSTMENT_OFFSET, 4);

        $hhea = self::table($ttf, $dir, 'hhea');
        $origNumberOfHMetrics = SfntReader::u16($hhea, self::HHEA_NUMBER_OF_HMETRICS_OFFSET);
        $hhea = substr_replace($hhea, pack('n', $numGlyphs), self::HHEA_NUMBER_OF_HMETRICS_OFFSET, 2);

        $maxp = substr_replace(self::table($ttf, $dir, 'maxp'), pack('n', $numGlyphs), SfntReader::MAXP_NUM_GLYPHS_OFFSET, 2);

        $post = self::table($ttf, $dir, 'post');
        if (strlen($post) < self::POST_HEADER_LENGTH) {
            throw new PdfException("Cannot subset font '{$context}': 'post' table too short");
        }
        $post = self::POST_VERSION_3 . substr($post, 4, self::POST_HEADER_LENGTH - 4);

        $tables = [
            'cmap' => SubsetCmapTable::build($cmap, $newGidByOldGid),
            'glyf' => $glyf,
            'head' => $head,
            'hhea' => $hhea,
            'hmtx' => self::hmtx(self::table($ttf, $dir, 'hmtx'), $origNumberOfHMetrics, $oldGids),
            'loca' => $locaBytes,
            'maxp' => $maxp,
            'post' => $post,
        ];
        foreach (self::COPY_VERBATIM as $tag) {
            if (isset($dir[$tag])) {
                $tables[$tag] = self::table($ttf, $dir, $tag);
            }
        }
        ksort($tables);

        return ['bytes' => self::assemble($tables), 'newGidByOldGid' => $newGidByOldGid];
    }

    /**
     * @param array<string, array{offset: int, length: int}> $dir
     */
    private static function table(string $ttf, array $dir, string $tag): string
    {
        return substr($ttf, $dir[$tag]['offset'], $dir[$tag]['length']);
    }

    /**
     * Rewrites the glyphIndex of every component of a composite glyph (numberOfContours < 0)
     * to its new GID. Simple and empty glyphs are returned unchanged. The component walk
     * mirrors {@see GlyphClosure::expand()}, which guarantees every component is in the map.
     *
     * @param array<int, int> $newGidByOldGid
     */
    private static function remapComponents(string $glyph, array $newGidByOldGid, string $context): string
    {
        if (strlen($glyph) < 10 || SfntReader::i16($glyph, 0) >= 0) {
            return $glyph;
        }
        $p = 10;
        do {
            $flags = SfntReader::u16($glyph, $p);
            $oldGid = SfntReader::u16($glyph, $p + 2);
            if (!isset($newGidByOldGid[$oldGid])) {
                throw new PdfException("Cannot subset font '{$context}': composite component GID {$oldGid} is not in the closure");
            }
            $glyph = substr_replace($glyph, pack('n', $newGidByOldGid[$oldGid]), $p + 2, 2);
            $p += 4 + (($flags & GlyphClosure::ARG_1_AND_2_ARE_WORDS) !== 0 ? 4 : 2);
            $p += match (true) {
                ($flags & GlyphClosure::WE_HAVE_A_SCALE) !== 0 => 2,
                ($flags & GlyphClosure::WE_HAVE_AN_X_AND_Y_SCALE) !== 0 => 4,
                ($flags & GlyphClosure::WE_HAVE_A_TWO_BY_TWO) !== 0 => 8,
                default => 0,
            };
        } while (($flags & GlyphClosure::MORE_COMPONENTS) !== 0);
        return $glyph;
    }

    /**
     * One full longHorMetric (advanceWidth + lsb) per kept glyph, in new-GID order. Glyphs past
     * the original numberOfHMetrics inherit the last advance width (OpenType hmtx semantics).
     *
     * @param list<int> $oldGids
     */
    private static function hmtx(string $hmtx, int $numberOfHMetrics, array $oldGids): string
    {
        $lastAdvance = substr($hmtx, ($numberOfHMetrics - 1) * 4, 2);
        $out = '';
        foreach ($oldGids as $oldGid) {
            if ($oldGid < $numberOfHMetrics) {
                $out .= substr($hmtx, $oldGid * 4, 4);
            } else {
                $out .= $lastAdvance . substr($hmtx, $numberOfHMetrics * 4 + ($oldGid - $numberOfHMetrics) * 2, 2);
            }
        }
        return $out;
    }

    /**
     * @param array<string, string> $tables tag => unpadded table bytes, sorted by tag
     */
    private static function assemble(array $tables): string
    {
        $numTables = count($tables);
        $pow = 1;
        $sel = 0;
        while ($pow * 2 <= $numTables) {
            $pow *= 2;
            $sel++;
        }
        $offsetTable = "\x00\x01\x00\x00"
            . pack('n', $numTables)
            . pack('n', $pow * 16)
            . pack('n', $sel)
            . pack('n', $numTables * 16 - $pow * 16);

        $running = 12 + $numTables * 16;
        $headOffset = 0;
        $directory = '';
        $body = '';
        foreach ($tables as $tag => $data) {
            $padded = $data . str_repeat("\x00", (4 - strlen($data) % 4) % 4);
            $directory .= $tag
                . pack('N', self::checksum($padded))
                . pack('N', $running)
                . pack('N', strlen($data));
            if ($tag === 'head') {
                $headOffset = $running;
            }
            $body .= $padded;
            $running += strlen($padded);
        }

        $file = $offsetTable . $directory . $body;

        $adjustment = (0xB1B0AFBA - self::checksum($file)) & 0xFFFFFFFF;
        return substr_replace(
            $file,
            pack('N', $adjustment),
            $headOffset + self::HEAD_CHECKSUM_ADJUSTMENT_OFFSET,
            4,
        );
    }

    private static function checksum(string $bytes): int
    {
        $pad = (4 - strlen($bytes) % 4) % 4;
        $words = unpack('N*', $bytes . str_repeat("\x00", $pad));
        if ($words === false) {
            throw new PdfException('Checksum failed: cannot unpack table bytes');
        }
        $sum = 0;
        foreach ($words as $w) {
            $sum += is_int($w) ? $w : 0;
        }
        return $sum & 0xFFFFFFFF;
    }
}
