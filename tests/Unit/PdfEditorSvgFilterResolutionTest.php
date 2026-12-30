<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Image;
use DragonOfMercy\PhpPdf\PdfEditor;
use PHPUnit\Framework\TestCase;

final class PdfEditorSvgFilterResolutionTest extends TestCase
{
    public function testRejectsNonPositiveResolution(): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('SVG filter resolution must be positive, got 0');
        self::editor()->setSvgFilterResolution(0);
    }

    public function testDefaultResolutionIs150Dpi(): void
    {
        self::assertStringContainsString('/Width 150 /Height 150', self::appendFilteredSquare(self::editor()));
    }

    public function testResolutionOf300DpiCanBeRestored(): void
    {
        $editor = self::editor();
        self::assertSame($editor, $editor->setSvgFilterResolution(300));
        self::assertStringContainsString('/Width 300 /Height 300', self::appendFilteredSquare($editor));
    }

    private static function editor(): PdfEditor
    {
        $doc = new Document();
        $doc->addPage();
        return PdfEditor::fromBytes($doc->output());
    }

    /** A filter region of exactly 72 x 72 viewBox units: one inch, so its raster side is the DPI. */
    private static function appendFilteredSquare(PdfEditor $editor): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">'
            . '<filter id="f" x="0" y="0" width="1" height="1"><feOffset/></filter>'
            . '<rect width="72" height="72" filter="url(#f)"/></svg>';
        $editor->appendPage()->image(Image::fromBytes($svg), 10, 10, 80, 80);
        return $editor->output();
    }
}
