<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Form\Fill\Font;

/**
 * Parsed representation of an embedded Type0 (Identity-H) font, keyed by CID, for
 * use when generating AcroForm field appearances.
 *
 * @internal
 */
final readonly class CompositeFontProgram
{
    /**
     * @param array<int, int> $cidByCodepoint unicode codepoint -> CID
     * @param array<int, int> $widthByCid     CID -> advance width in font units
     */
    public function __construct(
        public int $unitsPerEm,
        public array $cidByCodepoint,
        public array $widthByCid,
    ) {}
}
