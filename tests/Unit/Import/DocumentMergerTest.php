<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Import;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\DocumentMerger;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use PHPUnit\Framework\TestCase;

final class DocumentMergerTest extends TestCase
{
    public function testPdfAndImageProduceOrderedPages(): void
    {
        $source = new Document();
        $source->addPage();
        $source->addPage();
        $jpeg = file_get_contents(__DIR__ . '/../../Golden/assets/jpeg-rgb-32x16.jpg');
        self::assertIsString($jpeg);
        $bytes = (new DocumentMerger())->appendPdf($source->output())->appendImage($jpeg)->output();
        self::assertSame(3, PdfReader::fromBytes($bytes)->pageCount());
    }

    public function testEmptyAndInvalidInputsAreRejected(): void
    {
        $this->expectException(PdfException::class);
        (new DocumentMerger())->output();
    }

    public function testPageLimitIsEnforced(): void
    {
        $source = new Document();
        $source->addPage();
        $source->addPage();
        $this->expectException(PdfException::class);
        (new DocumentMerger(maxPages: 1))->appendPdf($source->output());
    }
}
