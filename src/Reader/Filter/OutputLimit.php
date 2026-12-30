<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Reader\Filter;

/**
 * Upper bound for the output of a filter that can expand its input. Running out of
 * memory cannot be caught, so the bound also follows memory_limit. The input size is no
 * guide: a legitimate blank image compresses as well as a hostile stream.
 *
 * @internal
 */
final readonly class OutputLimit
{
    /** Far above any real stream (an A4 page at 600 dpi in RGB is about 100 MB). */
    private const int MAX_BYTES = 512 * 1024 * 1024;

    /** @param int $peakFactor peak memory needed by the caller, as a multiple of its output size */
    public static function bytes(int $peakFactor): int
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return self::MAX_BYTES;
        }
        $available = intdiv($limit - memory_get_usage(true), $peakFactor);
        return max(1, min(self::MAX_BYTES, $available)); // zlib reads 0 as unlimited
    }
}
