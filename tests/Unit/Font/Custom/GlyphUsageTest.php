<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Font\Custom;

use DragonOfMercy\PhpPdf\Font\Custom\GlyphUsage;
use PHPUnit\Framework\TestCase;

final class GlyphUsageTest extends TestCase
{
    public function testRecordsGidsBucketedByUsageKey(): void
    {
        $usage = new GlyphUsage();
        $usage->record('FS:FreeSans', 36, 0xA0);
        $usage->record('FS:FreeSans', 36, 0x20);
        $usage->record('FS:FreeSans', 36, 0x3000);
        $usage->record('FS:FreeSans', 0, 0x2603);
        $usage->record('FB:FreeSansBold', 99, 0x41);

        self::assertSame([36 => true, 0 => true], $usage->usedGids('FS:FreeSans'));
        self::assertSame([99 => true], $usage->usedGids('FB:FreeSansBold'));
        self::assertSame([36 => 0x20, 0 => 0x2603], $usage->codepointByGid('FS:FreeSans'));
    }

    public function testUnknownKeyReturnsEmptyArray(): void
    {
        self::assertSame([], (new GlyphUsage())->usedGids('never:seen'));
        self::assertSame([], (new GlyphUsage())->codepointByGid('never:seen'));
    }
}
