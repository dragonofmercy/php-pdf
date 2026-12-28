<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Form\Fill\Font;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Font\Custom\Utf8;

/**
 * AppearanceFont for an embedded Type0 (Identity-H, CIDFontType2) font reused
 * from the source /DR. {@see CompositeFontDictReader} hands over the font keyed by
 * CID (CID == GID under an Identity CIDToGIDMap, rekeyed through a CIDToGIDMap
 * stream otherwise), so widths are looked up by CID and show-text
 * is 2-byte CID hex.
 *
 * @internal
 */
final readonly class CompositeEmbeddedAppearanceFont implements AppearanceFont
{
    public function __construct(
        private CompositeFontProgram $program,
        private string $fieldName,
    ) {}

    public function measureWidth(string $text, float $size): float
    {
        if ($text === '') {
            return 0.0;
        }
        $totalEm = 0;
        foreach (Utf8::codepoints($text) as [$cp, $_]) {
            $totalEm += $this->program->widthByCid[$this->cidFor($cp)] ?? 0;
        }
        return $totalEm * $size / $this->program->unitsPerEm;
    }

    public function encodeShowOperand(string $text): string
    {
        $bytes = '';
        foreach (Utf8::codepoints($text) as [$cp, $_]) {
            $cid = $this->cidFor($cp);
            $bytes .= chr(($cid >> 8) & 0xFF) . chr($cid & 0xFF);
        }
        return '<' . strtoupper(bin2hex($bytes)) . '>';
    }

    private function cidFor(int $cp): int
    {
        $cid = $cp >= 0 ? ($this->program->cidByCodepoint[$cp] ?? 0) : 0;
        if ($cid === 0) {
            $where = $cp >= 0 ? sprintf('U+%04X', $cp) : 'an invalid byte sequence';
            throw new PdfException("Field '{$this->fieldName}': character {$where} has no glyph in the embedded font");
        }
        return $cid;
    }
}
