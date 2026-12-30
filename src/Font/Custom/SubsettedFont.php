<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

/**
 * The subsetting artifacts the emitter needs that differ from the original
 * ParsedTtf: the subsetted font byte string, the PostScriptName with its
 * 6-letter subset tag prefix (e.g. "ABCDEF+FreeSans") and, for a renumbered
 * TrueType subset, the CID (= original GID) => new GID map that becomes the
 * /CIDToGIDMap stream. An empty map means the subset is GID-preserving
 * (CFF path) and CIDToGIDMap stays Identity. The codepoint used for each CID
 * tells ToUnicode which one to pick when the font maps several to a glyph. /W, ToUnicode and the
 * FontDescriptor metrics come from the original ParsedTtf, keyed by CID.
 *
 * @internal
 */
final readonly class SubsettedFont
{
    /**
     * @param array<int, int> $newGidByCid CID (original GID) => GID in the subset; [] when GIDs are preserved
     * @param array<int, int> $usedCodepointByCid CID (original GID) => codepoint the document used it for
     */
    public function __construct(
        public string $subsettedBytes,
        public string $prefixedPostScriptName,
        public array $newGidByCid = [],
        public array $usedCodepointByCid = [],
    ) {}
}
