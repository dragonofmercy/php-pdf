<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNumber;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;
use DragonOfMercy\PhpPdf\Writer\Object\PdfString;
use DragonOfMercy\PhpPdf\Writer\Object\RawValue;

/**
 * Shared scaffolding for the two Type0 composite emitters (TrueType subset via
 * {@see CompositeFontEmitter}, whole OpenType/CFF via {@see OpenTypeFontEmitter}).
 * The Type0 dict, FontDescriptor and ToUnicode CMap are byte-identical between
 * the two paths; only the descendant CIDFont subtype, the CIDToGIDMap presence
 * and the FontFile key/stream differ, expressed here as small overridables.
 * /W and ToUnicode list only the CIDs embedded in the subset when the caller
 * passes them, so their size follows the document, not the font.
 *
 * Em-space metrics are scaled to PDF's 1000-unit em via round(v * 1000 / unitsPerEm).
 *
 * @internal
 */
abstract class AbstractCompositeFontEmitter
{
    /** CIDFontType2 for TrueType outlines, CIDFontType0 for CFF outlines. */
    abstract protected function cidFontSubtype(): string;

    /** TrueType subsets embed an explicit CIDToGIDMap (Identity or a stream); CFF does not. */
    abstract protected function hasCidToGidMap(): bool;

    /** FontFile2 for TrueType, FontFile3 for OpenType/CFF. */
    abstract protected function fontFileKey(): string;

    final protected function buildType0(Name $baseFont, int $cidFontId, int $toUnicodeId): Dictionary
    {
        return Dictionary::empty()
            ->withEntry(Name::of('Type'), Name::of('Font'))
            ->withEntry(Name::of('Subtype'), Name::of('Type0'))
            ->withEntry(Name::of('BaseFont'), $baseFont)
            ->withEntry(Name::of('Encoding'), Name::of('Identity-H'))
            ->withEntry(
                Name::of('DescendantFonts'),
                PdfArray::of(PdfReference::to($cidFontId, 0)),
            )
            ->withEntry(Name::of('ToUnicode'), PdfReference::to($toUnicodeId, 0));
    }

    /**
     * @param list<int> $presentGids CIDs embedded in the subset; [] lists every glyph of the font in /W
     * @param int|null $cidToGidMapId object number of the /CIDToGIDMap stream; null means /Identity
     */
    final protected function buildCidFont(
        ParsedTtf $font,
        Name $baseFont,
        int $descriptorId,
        array $presentGids,
        ?int $cidToGidMapId = null,
    ): Dictionary {
        $cidSystemInfo = Dictionary::empty()
            ->withEntry(Name::of('Registry'), PdfString::of('Adobe'))
            ->withEntry(Name::of('Ordering'), PdfString::of('Identity'))
            ->withEntry(Name::of('Supplement'), PdfNumber::ofInt(0));

        $cidFont = Dictionary::empty()
            ->withEntry(Name::of('Type'), Name::of('Font'))
            ->withEntry(Name::of('Subtype'), Name::of($this->cidFontSubtype()))
            ->withEntry(Name::of('BaseFont'), $baseFont)
            ->withEntry(Name::of('CIDSystemInfo'), $cidSystemInfo)
            ->withEntry(Name::of('FontDescriptor'), PdfReference::to($descriptorId, 0));

        if ($this->hasCidToGidMap()) {
            $cidFont = $cidFont->withEntry(
                Name::of('CIDToGIDMap'),
                $cidToGidMapId === null ? Name::of('Identity') : PdfReference::to($cidToGidMapId, 0),
            );
        }

        $widths = CidWidthsArray::generate($font, $presentGids);
        return $cidFont->withEntry(Name::of('W'), RawValue::of($widths));
    }

    final protected function buildDescriptor(ParsedTtf $font, Name $baseFont, int $fontFileId, ?int $cidSetId = null): Dictionary
    {
        $scale = static fn (int $v): int => (int) round($v * 1000.0 / $font->unitsPerEm);

        $bbox = PdfArray::of(
            PdfNumber::ofInt($scale($font->bbox[0])),
            PdfNumber::ofInt($scale($font->bbox[1])),
            PdfNumber::ofInt($scale($font->bbox[2])),
            PdfNumber::ofInt($scale($font->bbox[3])),
        );

        $stemV = 50 + (int) round((($font->weight - 400) ** 2) / 1000.0);
        $italicAngle = $font->italicAngle >> 16;

        $descriptor = Dictionary::empty()
            ->withEntry(Name::of('Type'), Name::of('FontDescriptor'))
            ->withEntry(Name::of('FontName'), $baseFont)
            ->withEntry(Name::of('Flags'), PdfNumber::ofInt($font->flags))
            ->withEntry(Name::of('FontBBox'), $bbox)
            ->withEntry(Name::of('ItalicAngle'), PdfNumber::ofInt($italicAngle))
            ->withEntry(Name::of('Ascent'), PdfNumber::ofInt($scale($font->ascent)))
            ->withEntry(Name::of('Descent'), PdfNumber::ofInt($scale($font->descent)))
            ->withEntry(Name::of('CapHeight'), PdfNumber::ofInt($scale($font->capHeight)))
            ->withEntry(Name::of('StemV'), PdfNumber::ofInt($stemV))
            ->withEntry(Name::of($this->fontFileKey()), PdfReference::to($fontFileId, 0));

        if ($cidSetId !== null) {
            $descriptor = $descriptor->withEntry(Name::of('CIDSet'), PdfReference::to($cidSetId, 0));
        }

        return $descriptor;
    }

    /**
     * Builds the /CIDSet stream a PDF/A-1 conforming file requires (ISO 19005-1
     * 6.3.5): a bit string where bit i (MSB-first) is set when CID i is present
     * in the embedded subset. CIDs are the original GIDs (Identity-H), also when
     * the subset renumbers its glyphs through a /CIDToGIDMap stream.
     *
     * @param list<int> $presentGids CIDs (original GIDs) embedded in the subset (must include 0)
     */
    final protected function buildCidSet(array $presentGids): FontStream
    {
        $maxGid = 0;
        foreach ($presentGids as $gid) {
            if ($gid > $maxGid) {
                $maxGid = $gid;
            }
        }
        /** @var list<int> $octets one accumulator per byte, each kept in 0-255 */
        $octets = array_fill(0, intdiv($maxGid, 8) + 1, 0);
        foreach ($presentGids as $gid) {
            $octets[intdiv($gid, 8)] |= 0x80 >> ($gid % 8);
        }
        $bytes = '';
        foreach ($octets as $octet) {
            $bytes .= chr($octet & 0xFF);
        }

        $dict = Dictionary::empty()
            ->withEntry(Name::of('Filter'), Name::of('FlateDecode'));
        return new FontStream($dict, $this->deflate($bytes, 'CIDSet'));
    }

    /**
     * Builds the /CIDToGIDMap stream of a renumbered TrueType subset (ISO 32000-1
     * 9.7.4.2): the glyph index for CID n is the big-endian uint16 at byte 2n.
     * CIDs that are not embedded map to GID 0 (.notdef).
     *
     * @param array<int, int> $newGidByCid CID (original GID) => GID in the subset
     * @throws PdfException when the map is empty
     */
    final protected function buildCidToGidMap(array $newGidByCid): FontStream
    {
        if ($newGidByCid === []) {
            throw new PdfException('Cannot build a /CIDToGIDMap stream from an empty CID map');
        }
        $gids = array_fill(0, max(array_keys($newGidByCid)) + 1, 0);
        foreach ($newGidByCid as $cid => $gid) {
            $gids[$cid] = $gid;
        }

        $dict = Dictionary::empty()
            ->withEntry(Name::of('Filter'), Name::of('FlateDecode'));
        return new FontStream($dict, $this->deflate(pack('n*', ...$gids), 'CIDToGIDMap'));
    }

    /**
     * @param list<int> $presentGids CIDs embedded in the subset; [] maps every glyph of the font
     * @param array<int, int> $usedCodepointByCid codepoint the document used for each CID it shows
     */
    final protected function buildToUnicode(ParsedTtf $font, array $presentGids, array $usedCodepointByCid): FontStream
    {
        $cmap = ToUnicodeCMap::generate($font, $presentGids, $usedCodepointByCid);
        $dict = Dictionary::empty()
            ->withEntry(Name::of('Filter'), Name::of('FlateDecode'));
        return new FontStream($dict, $this->deflate($cmap, 'ToUnicode CMap'));
    }

    final protected function deflate(string $data, string $what): string
    {
        $compressed = gzcompress($data, 9);
        if ($compressed === false) {
            throw new PdfException("FlateDecode compression failed for {$what}");
        }
        return $compressed;
    }
}
