<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom\Cff;

use DragonOfMercy\PhpPdf\Font\Custom\SfntReader;
use DragonOfMercy\PhpPdf\Font\Custom\SfntWriter;

/**
 * Pipeline facade: takes the raw bytes of an OTF/CFF font and a closure
 * (set of GIDs to keep), returns rebuilt OTF bytes whose 'CFF ' table has
 * been replaced by the subsetted CFF. The SFNT table directory is rewritten
 * with new offsets/lengths/checksums and the head.checkSumAdjustment field
 * is recomputed.
 *
 * @internal
 */
final class CffOpenTypeSubsetter
{
    private const string CFF_TABLE_TAG = 'CFF ';

    /**
     * @param array<int, true> $closure  GIDs to keep (must include 0)
     */
    public function subset(string $otfBytes, array $closure, string $context): string
    {
        $cffBytes = SfntReader::extractTable($otfBytes, self::CFF_TABLE_TAG, $context);
        $parsed = (new CffReader())->read($cffBytes, $context);
        $reduced = (new CffSubsetter())->subset($parsed, $closure, $context);
        $newCff = (new CffWriter())->write($reduced);

        $tables = [];
        foreach (array_keys(SfntReader::directory($otfBytes, $context)) as $tag) {
            $tables[$tag] = $tag === self::CFF_TABLE_TAG ? $newCff : SfntReader::extractTable($otfBytes, $tag, $context);
        }
        return SfntWriter::assemble(substr($otfBytes, 0, 4), $tables, $context);
    }
}
