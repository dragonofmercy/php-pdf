<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Font\Custom\Cff;

use DragonOfMercy\PhpPdf\Font\Custom\Cff\CffCharStrings;
use DragonOfMercy\PhpPdf\Font\Custom\Cff\CffCidKeyed;
use DragonOfMercy\PhpPdf\Font\Custom\Cff\CffNameKeyedPrivate;
use DragonOfMercy\PhpPdf\Font\Custom\Cff\CffReader;
use DragonOfMercy\PhpPdf\Font\Custom\Cff\CffTopDictData;
use DragonOfMercy\PhpPdf\Font\Custom\Cff\CffWriter;
use DragonOfMercy\PhpPdf\Font\Custom\Cff\ParsedCff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CffWriterTest extends TestCase
{
    public function testRoundTripPreservesStructure(): void
    {
        $bytes = $this->minimalNameKeyedCff('Plex', numGlyphs: 4);
        $reader = new CffReader();
        $parsed = $reader->read($bytes, 'Plex');
        $written = (new CffWriter())->write($parsed);
        $reparsed = $reader->read($written, 'Plex-rt');
        self::assertSame('Plex', $reparsed->nameIndexEntry);
        self::assertSame(4, $reparsed->topDictData[0]->charStrings->numGlyphs);
        self::assertSame(
            $parsed->topDictData[0]->charStrings->glyphs,
            $reparsed->topDictData[0]->charStrings->glyphs,
        );
        self::assertSame(
            $parsed->topDictData[0]->charset->gidToNameOrCid,
            $reparsed->topDictData[0]->charset->gidToNameOrCid,
        );
    }

    public function testWriteIsDeterministic(): void
    {
        $bytes = $this->minimalNameKeyedCff('Plex', numGlyphs: 4);
        $parsed = (new CffReader())->read($bytes, 'Plex');
        $a = (new CffWriter())->write($parsed);
        $b = (new CffWriter())->write($parsed);
        self::assertSame($a, $b);
    }

    public function testCharStringsIndexHasNumGlyphsEntries(): void
    {
        $bytes = $this->minimalNameKeyedCff('Plex', numGlyphs: 4);
        $parsed = (new CffReader())->read($bytes, 'Plex');
        $td = $parsed->topDictData[0];
        $reducedCs = new CffCharStrings(
            [0 => $td->charStrings->glyphs[0], 2 => $td->charStrings->glyphs[2]],
            $td->charStrings->numGlyphs,
        );
        $newTd = new CffTopDictData(
            $td->charset, $td->encoding, $reducedCs, $td->namePrivate, $td->cidKeyed,
        );
        $reduced = new ParsedCff(
            $parsed->header, $parsed->nameIndexEntry, $parsed->topDicts,
            $parsed->stringIndex, $parsed->gsubrsIndex, [$newTd],
        );
        $written = (new CffWriter())->write($reduced);
        $reparsed = (new CffReader())->read($written, 'rt');
        self::assertSame(4, $reparsed->topDictData[0]->charStrings->numGlyphs);
        self::assertSame('', $reparsed->topDictData[0]->charStrings->glyphs[1]);
        self::assertSame('', $reparsed->topDictData[0]->charStrings->glyphs[3]);
        self::assertSame(
            $parsed->topDictData[0]->charStrings->glyphs[0],
            $reparsed->topDictData[0]->charStrings->glyphs[0],
        );
        self::assertSame(
            $parsed->topDictData[0]->charStrings->glyphs[2],
            $reparsed->topDictData[0]->charStrings->glyphs[2],
        );
    }

    public function testWrittenStreamShrinksWithSparseClosure(): void
    {
        $bytes = $this->minimalNameKeyedCff('Plex', numGlyphs: 4);
        $parsed = (new CffReader())->read($bytes, 'Plex');
        $td = $parsed->topDictData[0];
        $kept = new CffCharStrings(
            [0 => $td->charStrings->glyphs[0]],
            $td->charStrings->numGlyphs,
        );
        $newTd = new CffTopDictData(
            $td->charset, $td->encoding, $kept, $td->namePrivate, $td->cidKeyed,
        );
        $reduced = new ParsedCff(
            $parsed->header, $parsed->nameIndexEntry, $parsed->topDicts,
            $parsed->stringIndex, $parsed->gsubrsIndex, [$newTd],
        );
        $full = (new CffWriter())->write($parsed);
        $sparse = (new CffWriter())->write($reduced);
        self::assertLessThan(strlen($full), strlen($sparse));
    }

    /** @return iterable<string, array{int}> */
    public static function privateDictSizesWithoutSubrsOffset(): iterable
    {
        // The Subrs entry adds 2 bytes up to an offset of 107, 3 bytes from 108.
        yield 'offset 107' => [105];
        yield 'offset 108 takes a second byte' => [106];
        yield 'offset well past 108' => [150];
    }

    #[DataProvider('privateDictSizesWithoutSubrsOffset')]
    public function testSubrsOffsetPointsRightAfterThePrivateDict(int $paddingBytes): void
    {
        $private = new CffNameKeyedPrivate(
            // One byte per zero operand, plus the operator byte.
            ['BlueValues' => array_fill(0, $paddingBytes - 1, 0), 'Subrs' => 9999],
            ["\x8b\x0b", "\x8c\x0b"],
        );

        $reparsed = $this->rewriteWithPrivate($private);

        self::assertNotNull($reparsed->namePrivate);
        self::assertSame(["\x8b\x0b", "\x8c\x0b"], $reparsed->namePrivate->localSubrs);
        self::assertSame(
            $paddingBytes + ($paddingBytes + 2 < 108 ? 2 : 3),
            $reparsed->namePrivate->privateDict['Subrs'],
        );
    }

    public function testSubrsOperatorIsDroppedWhenThereAreNoLocalSubrs(): void
    {
        $reparsed = $this->rewriteWithPrivate(new CffNameKeyedPrivate(['StdHW' => 50, 'Subrs' => 9999], []));

        self::assertNotNull($reparsed->namePrivate);
        self::assertSame(['StdHW' => 50], $reparsed->namePrivate->privateDict);
        self::assertSame([], $reparsed->namePrivate->localSubrs);
    }

    /** @return iterable<string, array{float, string}> */
    public static function realOperands(): iterable
    {
        yield 'negative exponent' => [5.0E-5, '1e5a0c5f'];
        yield 'negative number, negative exponent' => [-2.5E-7, '1ee2a5c7ff'];
        yield 'negative number' => [-2.5, '1ee2a5ff'];
        yield 'positive exponent' => [1.0E+25, '1e1a0b25ff'];
    }

    #[DataProvider('realOperands')]
    public function testEncodesRealOperand(float $value, string $expectedHex): void
    {
        $encode = new \ReflectionMethod(CffWriter::class, 'encodeOperand');
        $bytes = $encode->invoke(new CffWriter(), $value);

        self::assertIsString($bytes);
        self::assertSame($expectedHex, bin2hex($bytes));
    }

    public function testCidKeyedTopDictStartsWithRos(): void
    {
        $parsed = (new CffReader())->read($this->minimalNameKeyedCff('Cid', numGlyphs: 4), 'Cid');
        $td = $parsed->topDictData[0];
        $cid = new CffCidKeyed([[]], [new CffNameKeyedPrivate([], [])], [0, 0, 0, 0], 0, "\x00\x00\x00\x00\x00");
        $written = (new CffWriter())->write(new ParsedCff(
            $parsed->header,
            $parsed->nameIndexEntry,
            [$parsed->topDicts[0] + ['CIDCount' => 4, 'ROS' => [391, 392, 0]]],
            ['Adobe', 'Identity'],
            $parsed->gsubrsIndex,
            [new CffTopDictData($td->charset, null, $td->charStrings, null, $cid)],
        ));

        $topDict = (new CffReader())->read($written, 'rt')->topDicts[0];

        self::assertSame(['ROS', 'CIDCount', 'CharStrings', 'FDArray', 'FDSelect', 'charset'], array_keys($topDict));
        self::assertSame([391, 392, 0], $topDict['ROS']);
    }

    private function rewriteWithPrivate(CffNameKeyedPrivate $private): CffTopDictData
    {
        $parsed = (new CffReader())->read($this->minimalNameKeyedCff('Plex', numGlyphs: 4), 'Plex');
        $td = $parsed->topDictData[0];
        $written = (new CffWriter())->write(new ParsedCff(
            $parsed->header, $parsed->nameIndexEntry, $parsed->topDicts,
            $parsed->stringIndex, $parsed->gsubrsIndex,
            [new CffTopDictData($td->charset, $td->encoding, $td->charStrings, $private, null)],
        ));
        return (new CffReader())->read($written, 'rt')->topDictData[0];
    }

    private function minimalNameKeyedCff(string $name, int $numGlyphs): string
    {
        $header = "\x01\x00\x04\x01";
        $nameIndex = self::idx([$name]);
        $stringIndex = "\x00\x00";
        $gsubrsIndex = "\x00\x00";
        $cs = self::idx(array_map(static fn (int $i): string => "\x8b" . "\x0e", range(0, $numGlyphs - 1)));
        $charset = "\x00";
        for ($g = 1; $g < $numGlyphs; $g++) {
            $charset .= pack('n', $g);
        }
        $build = static fn (int $cset, int $csOff): string =>
            "\x1d" . pack('N', $cset) . "\x0f"
            . "\x1d" . pack('N', $csOff) . "\x11";
        $topDictIndex = self::idx([$build(0, 0)]);
        $preamble = $header . $nameIndex . $topDictIndex . $stringIndex . $gsubrsIndex;
        $csetOff = strlen($preamble);
        $csOff = $csetOff + strlen($charset);
        $topDictIndex = self::idx([$build($csetOff, $csOff)]);
        $preamble = $header . $nameIndex . $topDictIndex . $stringIndex . $gsubrsIndex;
        return $preamble . $charset . $cs;
    }

    /** @param list<string> $entries */
    private static function idx(array $entries): string
    {
        $count = count($entries);
        if ($count === 0) {
            return "\x00\x00";
        }
        $data = implode('', $entries);
        $totalLen = strlen($data);
        $offSize = ($totalLen + 1 < 0x100) ? 1 : (($totalLen + 1 < 0x10000) ? 2 : 4);
        $offsets = '';
        $cursor = 1;
        $pack = static fn (int $v): string => $offSize === 1 ? chr($v & 0xFF) : ($offSize === 2 ? pack('n', $v) : pack('N', $v));
        $offsets .= $pack($cursor);
        foreach ($entries as $entry) {
            $cursor += strlen($entry);
            $offsets .= $pack($cursor);
        }
        return pack('n', $count) . chr($offSize) . $offsets . $data;
    }
}
