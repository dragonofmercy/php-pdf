<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

/**
 * Encodes a UTF-8 string into a sequence of 2-byte big-endian glyph indices,
 * suitable for emission as a hex string in a PDF content stream when the
 * active font is a CIDFont/Type0 with Identity-H encoding.
 *
 * Codepoints absent from the cmap are replaced silently by GID 0 (.notdef),
 * matching the robustness convention used by WinAnsiEncoder ('?').
 *
 * @internal
 */
final class Utf8ToCidEncoder
{
    public static function encode(string $utf8, ParsedTtf $font): string
    {
        [$bytes] = self::encodeWithGids($utf8, $font);
        return $bytes;
    }

    /**
     * Single authoritative pass: returns the Identity-H byte string together
     * with the GID of each distinct codepoint, so a caller needing both (glyph
     * usage recording) does not decode the UTF-8 a second time and cannot drift
     * from the cmap-lookup policy used here.
     *
     * @return array{string, array<int, int>} bytes, codepoint => GID (invalid UTF-8 is keyed by a negative codepoint)
     */
    public static function encodeWithGids(string $utf8, ParsedTtf $font): array
    {
        $output = '';
        $gidByCodepoint = [];
        foreach (Utf8::codepoints($utf8) as [$cp, $_]) {
            $gid = $cp >= 0 ? ($font->cmap[$cp] ?? 0) : 0;
            $gidByCodepoint[$cp] = $gid;
            $output .= chr(($gid >> 8) & 0xFF) . chr($gid & 0xFF);
        }
        return [$output, $gidByCodepoint];
    }
}
