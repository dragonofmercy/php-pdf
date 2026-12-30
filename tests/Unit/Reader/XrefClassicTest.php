<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Reader;

use DragonOfMercy\PhpPdf\Exception\PdfParseException;
use DragonOfMercy\PhpPdf\Reader\XrefEntryKind;
use DragonOfMercy\PhpPdf\Reader\XrefReader;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class XrefClassicTest extends TestCase
{
    /** Minimal single-revision classic PDF skeleton; xref at a known offset. */
    private static function minimalPdf(): string
    {
        $body = "%PDF-1.4\n";
        $offsets = [];
        $offsets[1] = strlen($body);
        $body .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $offsets[2] = strlen($body);
        $body .= "2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n";
        $xrefAt = strlen($body);
        $body .= "xref\n0 3\n";
        $body .= "0000000000 65535 f \n";
        $body .= sprintf("%010d 00000 n \n", $offsets[1]);
        $body .= sprintf("%010d 00000 n \n", $offsets[2]);
        $body .= "trailer\n<< /Size 3 /Root 1 0 R >>\nstartxref\n{$xrefAt}\n%%EOF\n";
        return $body;
    }

    public function testReadsSingleClassicRevision(): void
    {
        $pdf = self::minimalPdf();
        $data = (new XrefReader($pdf, 0))->read();

        self::assertSame(XrefEntryKind::Free, $data->entries[0]->kind);
        self::assertSame(XrefEntryKind::InFile, $data->entries[1]->kind);
        self::assertSame(XrefEntryKind::InFile, $data->entries[2]->kind);
        $expectedOffset = strpos($pdf, '1 0 obj');
        self::assertSame($expectedOffset, $data->entries[1]->first);
        self::assertSame(0, $data->entries[1]->second);
        self::assertEquals(PdfReference::to(1, 0), $data->trailer->get(Name::of('Root')));
    }

    public function testMultipleSubsections(): void
    {
        $pdf = "%PDF-1.4\nxref\n0 1\n0000000000 65535 f \n5 2\n0000000100 00000 n \n0000000200 00001 n \ntrailer\n<< /Size 7 /Root 1 0 R >>\nstartxref\n9\n%%EOF\n";
        $data = (new XrefReader($pdf, 0))->read();
        self::assertArrayHasKey(0, $data->entries);
        self::assertArrayHasKey(5, $data->entries);
        self::assertArrayHasKey(6, $data->entries);
        self::assertArrayNotHasKey(1, $data->entries);
        self::assertSame(100, $data->entries[5]->first);
        self::assertSame(200, $data->entries[6]->first);
        self::assertSame(1, $data->entries[6]->second);
    }

    public function testHeaderOffsetShiftsXrefOffsets(): void
    {
        $junk = "GARBAGE-PREFIX\n";
        $pdf = self::minimalPdf();
        // startxref values inside the file are relative to the %PDF header
        $data = (new XrefReader($junk . $pdf, strlen($junk)))->read();
        self::assertSame(XrefEntryKind::InFile, $data->entries[1]->kind);
        self::assertSame(strpos($pdf, '1 0 obj'), $data->entries[1]->first);
    }

    public function testMissingStartxrefThrows(): void
    {
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('startxref');
        (new XrefReader("%PDF-1.4\nno xref here\n%%EOF\n", 0))->read();
    }

    public function testGarbageAtXrefOffsetThrows(): void
    {
        $pdf = "%PDF-1.4\nNOT AN XREF\nstartxref\n9\n%%EOF\n";
        $this->expectException(PdfParseException::class);
        (new XrefReader($pdf, 0))->read();
    }

    public function testRecoveryScanDoesNotMatchInsideStartxref(): void
    {
        // The only 'xref' substring in the recovery window is the tail of
        // 'startxref' itself; the scan must not treat that as a table header.
        $pdf = "%PDF-1.4\nNOT AN XREF HERE AT ALL\nstartxref\n9\n%%EOF\n";
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('xref');
        (new XrefReader($pdf, 0))->read();
    }

    public function testRecoveryScanFindsShiftedClassicTable(): void
    {
        $pdf = self::minimalPdf();
        // Inject junk right before the real xref table without adjusting startxref,
        // so the recorded offset points 5 bytes before the real table header.
        $at = strpos($pdf, "xref\n0 3");
        self::assertIsInt($at);
        $pdf = substr($pdf, 0, $at) . "JUNK\n" . substr($pdf, $at);
        $data = (new XrefReader($pdf, 0))->read();
        self::assertSame(XrefEntryKind::InFile, $data->entries[1]->kind);
    }

    /** @return iterable<string, array{string}> */
    public static function outOfRangeSubsections(): iterable
    {
        yield 'huge start' => ['9223372036854775807 2'];
        yield 'negative start' => ['-1 2'];
        yield 'negative count' => ['0 -2'];
    }

    #[DataProvider('outOfRangeSubsections')]
    public function testOutOfRangeSubsectionThrows(string $subsection): void
    {
        $row = "0000000009 00000 n \n";
        $pdf = "%PDF-1.4\nxref\n{$subsection}\n{$row}{$row}trailer\n<< /Size 3 /Root 1 0 R >>\nstartxref\n9\n%%EOF\n";
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('subsection');
        (new XrefReader($pdf, 0))->read();
    }

    public function testMoreEntriesThanAvailableMemoryThrows(): void
    {
        $pdf = "%PDF-1.4\nxref\n0 131072\n" . str_repeat('0 0 n ', 1 << 17) . "trailer\n<< /Size 131072 >>\nstartxref\n9\n%%EOF\n";
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + (8 << 20)));
        try {
            $this->expectException(PdfParseException::class);
            $this->expectExceptionMessage('memory_limit');
            (new XrefReader($pdf, 0))->read();
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function outOfRangeSizes(): iterable
    {
        yield 'huge' => ['9223372036854775807'];
        yield 'negative' => ['-1'];
    }

    #[DataProvider('outOfRangeSizes')]
    public function testOutOfRangeTrailerSizeThrows(string $size): void
    {
        $pdf = str_replace('/Size 3', "/Size {$size}", self::minimalPdf());
        $this->expectException(PdfParseException::class);
        $this->expectExceptionMessage('out of range /Size');
        (new XrefReader($pdf, 0))->read();
    }
}
