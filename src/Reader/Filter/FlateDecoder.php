<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Reader\Filter;

use DragonOfMercy\PhpPdf\Exception\PdfParseException;

/**
 * FlateDecode (PDF 1.7 7.4.4): zlib/deflate decompression plus the optional
 * predictor post-step driven by /DecodeParms.
 *
 * @internal
 */
final readonly class FlateDecoder
{
    /** Far above any real stream (an A4 page at 600 dpi in RGB is about 100 MB). */
    private const int MAX_OUTPUT_BYTES = 512 * 1024 * 1024;

    public static function decode(
        string $data,
        int $predictor = 1,
        int $colors = 1,
        int $bitsPerComponent = 8,
        int $columns = 1,
    ): string {
        $maxLength = self::maxOutputBytes($predictor);
        $out = @gzuncompress($data, $maxLength);
        if ($out === false) {
            // tolerate streams written as raw deflate (no zlib wrapper) or
            // with a corrupt adler checksum
            $out = @gzinflate($data, $maxLength);
        }
        if ($out === false) {
            $out = @gzinflate(substr($data, 2), $maxLength);
        }
        if ($out === false) {
            throw new PdfParseException("FlateDecode failed: data is not valid zlib or raw deflate, or inflates past {$maxLength} bytes");
        }
        if ($predictor > 1) {
            return PredictorDecoder::apply($out, $predictor, $colors, $bitsPerComponent, $columns);
        }
        return $out;
    }

    /**
     * Running out of memory cannot be caught, so the cap also follows memory_limit. The input
     * size is no guide: a legitimate blank image compresses as well as a hostile stream.
     */
    private static function maxOutputBytes(int $predictor): int
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return self::MAX_OUTPUT_BYTES;
        }
        // inflating peaks at 2.2 times the output (growing buffer plus result), undoing a predictor at 4 times
        $available = intdiv($limit - memory_get_usage(true), $predictor > 1 ? 5 : 3);
        return max(1, min(self::MAX_OUTPUT_BYTES, $available)); // 0 would mean unlimited
    }
}
