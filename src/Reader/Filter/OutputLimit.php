<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Reader\Filter;

use DragonOfMercy\PhpPdf\Exception\PdfParseException;

/**
 * Bounds what the reader builds from its input. Running out of memory cannot be caught,
 * so the bounds follow memory_limit. The input size is no guide: a legitimate blank
 * image compresses as well as a hostile stream.
 *
 * @internal
 */
final readonly class OutputLimit
{
    /** Far above any real stream (an A4 page at 600 dpi in RGB is about 100 MB). */
    private const int MAX_BYTES = 512 * 1024 * 1024;

    /** Keeps small streams readable when the heap is fragmented near the limit. */
    private const int MIN_BYTES = 1024 * 1024;
    /** PHP grows its heap by chunks of this size, so less than this left can already be fatal. */
    private const int HEAP_CHUNK_BYTES = 2 * 1024 * 1024;

    /** @param int $peakFactor peak memory needed by the caller, as a multiple of its output size */
    public static function bytes(int $peakFactor): int
    {
        return max(self::MIN_BYTES, min(self::MAX_BYTES, intdiv(self::available(), $peakFactor)));
    }

    /** Throws unless $bytes more can be allocated; $what names the oversized item. */
    public static function assertFits(int $bytes, string $what): void
    {
        if (!self::fits($bytes)) {
            throw new PdfParseException("{$what} needs more memory than memory_limit (" . ini_get('memory_limit') . ') allows');
        }
    }

    /** Whether $bytes more can be allocated under memory_limit. */
    public static function fits(int $bytes): bool
    {
        return self::available() >= self::HEAP_CHUNK_BYTES + $bytes;
    }

    private static function available(): int
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        return $limit <= 0 ? PHP_INT_MAX : $limit - memory_get_usage(true);
    }
}
