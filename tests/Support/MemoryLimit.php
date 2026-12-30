<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Support;

/**
 * Runs code with only a given amount of memory left under memory_limit.
 *
 * @internal test helper
 */
final class MemoryLimit
{
    /** @param \Closure(): void $run */
    public static function withHeadroom(int $bytes, \Closure $run): void
    {
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + $bytes));
        try {
            $run();
        } finally {
            ini_set('memory_limit', $limit);
        }
    }
}
