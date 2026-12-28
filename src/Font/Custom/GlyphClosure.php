<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * Computes the transitive closure of a used-GID set: every component glyph
 * referenced (recursively) by a used composite glyph must be embedded too,
 * plus GID 0 (.notdef) which must always be present. Parses only the table
 * directory + head + maxp + loca + glyf from the raw bytes; ParsedTtf is not
 * modified.
 *
 * @internal
 */
final class GlyphClosure
{
    /**
     * @param array<int, true> $usedGids
     * @return array<int, true> used + recursive components + GID 0
     */
    public static function expand(string $ttf, array $usedGids, string $context): array
    {
        ['numGlyphs' => $numGlyphs, 'loca' => $loca, 'glyfBase' => $glyfBase] = SfntReader::glyfTables($ttf, $context);

        $result = [];
        $stack = array_keys($usedGids);
        array_unshift($stack, 0); // GID 0 at front => popped last; ordering does not affect the result set

        while ($stack !== []) {
            $gid = array_pop($stack);
            if ($gid < 0 || $gid >= $numGlyphs) {
                throw new PdfException(
                    "Corrupt composite glyph in font '{$context}': component GID {$gid} out of range",
                );
            }
            if (isset($result[$gid])) {
                continue;
            }
            $result[$gid] = true;

            if ($loca[$gid] >= $loca[$gid + 1]) {
                continue;
            }
            foreach (SfntReader::compositeComponents($ttf, $glyfBase + $loca[$gid]) as $componentGid) {
                if ($componentGid >= $numGlyphs) {
                    throw new PdfException(
                        "Corrupt composite glyph in font '{$context}': component GID {$componentGid} out of range",
                    );
                }
                if (!isset($result[$componentGid])) {
                    $stack[] = $componentGid;
                }
            }
        }

        return $result;
    }
}
