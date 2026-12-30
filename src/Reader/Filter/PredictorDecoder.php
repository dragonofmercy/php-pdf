<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Reader\Filter;

use DragonOfMercy\PhpPdf\Exception\PdfParseException;

/**
 * Reverses TIFF predictor 2 and PNG predictors 10-15 (PDF 1.7 7.4.4.4).
 * Used by FlateDecode/LZWDecode parameters; xref streams in the wild almost
 * always use PNG Up (12).
 *
 * @internal
 */
final readonly class PredictorDecoder
{
    public static function apply(string $data, int $predictor, int $colors, int $bitsPerComponent, int $columns): string
    {
        if ($colors < 1) {
            throw new PdfParseException("Predictor colors must be at least 1, got {$colors}");
        }
        if ($columns < 1) {
            throw new PdfParseException("Predictor columns must be at least 1, got {$columns}");
        }
        if (!in_array($bitsPerComponent, [1, 2, 4, 8, 16], true)) {
            throw new PdfParseException("Predictor bits per component must be 1, 2, 4, 8 or 16, got {$bitsPerComponent}");
        }
        if ($data === '') {
            return '';
        }
        // a float on overflow, so compare before casting
        $rowLength = ceil($colors * $bitsPerComponent * $columns / 8);
        if ($rowLength > strlen($data)) {
            throw new PdfParseException(sprintf('Truncated predictor row: need %.0f bytes, have %d', $rowLength, strlen($data)));
        }
        if ($predictor === 2) {
            return self::applyTiff($data, $colors, $bitsPerComponent, (int) $rowLength);
        }
        if ($predictor >= 10 && $predictor <= 15) {
            return self::applyPng($data, $colors, $bitsPerComponent, (int) $rowLength);
        }
        throw new PdfParseException("Unsupported predictor {$predictor}");
    }

    private static function applyTiff(string $data, int $colors, int $bitsPerComponent, int $rowLength): string
    {
        if ($bitsPerComponent !== 8) {
            throw new PdfParseException("TIFF predictor supports only 8 bits per component, got {$bitsPerComponent}");
        }
        $out = '';
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $row = substr($data, $offset, $rowLength);
            $count = strlen($row);
            for ($i = $colors; $i < $count; $i++) {
                $row[$i] = chr((ord($row[$i]) + ord($row[$i - $colors])) & 0xFF);
            }
            $out .= $row;
            $offset += $rowLength;
        }
        return $out;
    }

    private static function applyPng(string $data, int $colors, int $bitsPerComponent, int $rowLength): string
    {
        $bytesPerPixel = max(1, intdiv($colors * $bitsPerComponent, 8));
        $out = '';
        $previous = str_repeat("\x00", $rowLength);
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            if ($length - $offset < 1 + $rowLength) {
                throw new PdfParseException(sprintf(
                    'Truncated predictor row at offset %d: need %d bytes, have %d',
                    $offset,
                    1 + $rowLength,
                    $length - $offset,
                ));
            }
            $filter = ord($data[$offset]);
            $row = substr($data, $offset + 1, $rowLength);
            for ($i = 0; $i < $rowLength; $i++) {
                $left = $i >= $bytesPerPixel ? ord($row[$i - $bytesPerPixel]) : 0;
                $up = ord($previous[$i]);
                $upLeft = $i >= $bytesPerPixel ? ord($previous[$i - $bytesPerPixel]) : 0;
                $row[$i] = chr((ord($row[$i]) + match ($filter) {
                    0 => 0,
                    1 => $left,
                    2 => $up,
                    3 => intdiv($left + $up, 2),
                    4 => self::paeth($left, $up, $upLeft),
                    default => throw new PdfParseException("Unknown PNG predictor filter byte {$filter} at offset {$offset}"),
                }) & 0xFF);
            }
            $out .= $row;
            $previous = $row;
            $offset += 1 + $rowLength;
        }
        return $out;
    }

    private static function paeth(int $left, int $up, int $upLeft): int
    {
        $p = $left + $up - $upLeft;
        $pa = abs($p - $left);
        $pb = abs($p - $up);
        $pc = abs($p - $upLeft);
        if ($pa <= $pb && $pa <= $pc) {
            return $left;
        }
        return $pb <= $pc ? $up : $upLeft;
    }
}
