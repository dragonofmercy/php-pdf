<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Font\Custom;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Font\Custom\SfntReader;
use DragonOfMercy\PhpPdf\Font\Custom\SfntWriter;
use PHPUnit\Framework\TestCase;

final class SfntWriterTest extends TestCase
{
    public function testWritesSortedPaddedTablesWithAValidFileChecksum(): void
    {
        $head = str_repeat("\xAB", 54); // stale checkSumAdjustment included
        $file = SfntWriter::assemble('OTTO', ['name' => 'abcde', 'head' => $head, 'CFF ' => 'xyz'], 'test');

        self::assertSame('OTTO', substr($file, 0, 4));
        self::assertSame(['CFF ', 'head', 'name'], array_keys(SfntReader::directory($file, 'test')));
        self::assertSame('abcde', SfntReader::extractTable($file, 'name', 'test'));
        self::assertSame(0, strlen($file) % 4);

        $words = unpack('N*', $file);
        self::assertIsArray($words);
        self::assertSame(0xB1B0AFBA, (int) array_sum($words) & 0xFFFFFFFF);
    }

    public function testRejectsMissingHeadTable(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage("missing 'head' table");
        SfntWriter::assemble('OTTO', ['name' => 'abcde'], 'test');
    }
}
