<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Form\Fill\Font;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Font\Custom\ParsedTtf;
use DragonOfMercy\PhpPdf\Font\Custom\Utf8;

/**
 * AppearanceFont for an embedded Type0 (Identity-H, CIDFontType2) font reused
 * from the source /DR. {@see CompositeFontDictReader} hands over the font keyed by
 * CID (CID == GID under an Identity CIDToGIDMap, rekeyed through a CIDToGIDMap
 * stream otherwise), so widths come from the parsed font program and show-text
 * is 2-byte CID hex.
 *
 * @internal
 */
final readonly class CompositeEmbeddedAppearanceFont implements AppearanceFont
{
    public function __construct(
        private ParsedTtf $ttf,
        private string $fieldName,
    ) {}

    public function measureWidth(string $text, float $size): float
    {
        if ($text === '') {
            return 0.0;
        }
        $totalEm = 0;
        foreach (Utf8::codepoints($text) as [$cp, $_]) {
            $totalEm += $this->ttf->advanceWidthsByGid[$this->gidFor($cp)] ?? 0;
        }
        return $totalEm * $size / $this->ttf->unitsPerEm;
    }

    public function encodeShowOperand(string $text): string
    {
        $bytes = '';
        foreach (Utf8::codepoints($text) as [$cp, $_]) {
            $gid = $this->gidFor($cp);
            $bytes .= chr(($gid >> 8) & 0xFF) . chr($gid & 0xFF);
        }
        return '<' . strtoupper(bin2hex($bytes)) . '>';
    }

    private function gidFor(int $cp): int
    {
        $gid = $cp >= 0 ? ($this->ttf->cmap[$cp] ?? 0) : 0;
        if ($gid === 0) {
            $where = $cp >= 0 ? sprintf('U+%04X', $cp) : 'an invalid byte sequence';
            throw new PdfException("Field '{$this->fieldName}': character {$where} has no glyph in the embedded font");
        }
        return $gid;
    }
}
