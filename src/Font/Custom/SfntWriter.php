<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * Serializes sfnt tables into a font file: offset table, directory, 4-byte
 * padded tables in ascending tag order, per-table checksums and
 * head.checkSumAdjustment. Shared by the TrueType and CFF subsetters.
 *
 * @internal
 */
final class SfntWriter
{
    public const string VERSION_TRUETYPE = "\x00\x01\x00\x00";

    private const int HEAD_CHECKSUM_ADJUSTMENT_OFFSET = 8;
    private const int CHECKSUM_MAGIC = 0xB1B0AFBA;

    /**
     * @param string $version 4-byte sfnt version tag
     * @param array<string, string> $tables tag => unpadded table bytes; must contain 'head'
     */
    public static function assemble(string $version, array $tables, string $context): string
    {
        if (!isset($tables['head'])) {
            throw new PdfException("Cannot assemble sfnt for {$context}: missing 'head' table");
        }
        $tables['head'] = substr_replace($tables['head'], "\x00\x00\x00\x00", self::HEAD_CHECKSUM_ADJUSTMENT_OFFSET, 4);
        ksort($tables);

        $numTables = count($tables);
        $pow = 1;
        $sel = 0;
        while ($pow * 2 <= $numTables) {
            $pow *= 2;
            $sel++;
        }
        $offsetTable = $version . pack('nnnn', $numTables, $pow * 16, $sel, $numTables * 16 - $pow * 16);

        $running = 12 + $numTables * 16;
        $headOffset = 0;
        $directory = '';
        $body = '';
        $bodyChecksum = 0;
        foreach ($tables as $tag => $data) {
            if ($tag === 'head') {
                $headOffset = $running;
            }
            $padded = $data . str_repeat("\x00", (4 - strlen($data) % 4) % 4);
            $tableChecksum = self::checksum($padded);
            $directory .= $tag . pack('NNN', $tableChecksum, $running, strlen($data));
            $body .= $padded;
            $running += strlen($padded);
            $bodyChecksum += $tableChecksum;
        }

        // Every block is 4-byte aligned, so the file checksum is the sum of the block
        // checksums: no need to unpack the entire (potentially multi-MB) file again.
        $fileChecksum = self::checksum($offsetTable) + self::checksum($directory) + $bodyChecksum;
        return substr_replace(
            $offsetTable . $directory . $body,
            pack('N', (self::CHECKSUM_MAGIC - $fileChecksum) & 0xFFFFFFFF),
            $headOffset + self::HEAD_CHECKSUM_ADJUSTMENT_OFFSET,
            4,
        );
    }

    /**
     * @param string $bytes length must be a multiple of 4
     */
    private static function checksum(string $bytes): int
    {
        $words = unpack('N*', $bytes);
        if ($words === false) {
            throw new PdfException('Cannot unpack sfnt bytes for checksum');
        }
        return (int) array_sum($words) & 0xFFFFFFFF;
    }
}
