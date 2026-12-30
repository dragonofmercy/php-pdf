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
    public static function decode(
        string $data,
        int $predictor = 1,
        int $colors = 1,
        int $bitsPerComponent = 8,
        int $columns = 1,
    ): string {
        // inflating peaks at 2.2 times the output (growing buffer plus result), undoing a predictor at 4 times
        $maxLength = OutputLimit::bytes($predictor > 1 ? 5 : 3);
        $warnings = '';
        // zlib tells the cap from corrupt data only through the warning text
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings .= $message;
            return true;
        });
        try {
            $out = gzuncompress($data, $maxLength);
            if ($out === false) {
                // tolerate streams written as raw deflate (no zlib wrapper) or
                // with a corrupt adler checksum
                $out = gzinflate($data, $maxLength);
            }
            if ($out === false) {
                $out = gzinflate(substr($data, 2), $maxLength);
            }
        } finally {
            restore_error_handler();
        }
        if ($out === false) {
            throw new PdfParseException(str_contains($warnings, 'insufficient memory')
                ? "FlateDecode failed: stream inflates past {$maxLength} bytes (at most 512 MB is allowed, less when memory_limit leaves less room; it is " . ini_get('memory_limit') . ')'
                : 'FlateDecode failed: data is not valid zlib or raw deflate');
        }
        if ($predictor > 1) {
            return PredictorDecoder::apply($out, $predictor, $colors, $bitsPerComponent, $columns);
        }
        return $out;
    }
}
