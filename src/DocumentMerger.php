<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf;

use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * Builds a visual document from imported PDF pages and raster images.
 * PDF annotations, interactive fields and signatures are not carried over.
 */
final class DocumentMerger
{
    private Document $document;
    private int $pageCount = 0;

    public function __construct(private readonly int $maxPages = 200, private readonly int $maxImagePixels = 40000000)
    {
        if ($maxPages < 1 || $maxImagePixels < 1) throw new PdfException('Limits must be positive');
        $this->document = new Document(Unit::PT);
    }

    /** Appends PDF pages, optionally flattening interactive form fields first. */
    public function appendPdf(string $bytes, bool $flatten = true): self
    {
        if ($flatten) {
            $editor = PdfEditor::fromBytes($bytes);
            if ($editor->formFields() !== []) {
                $editor->flattenFields();
                $bytes = $editor->output();
            }
        }
        $source = $this->document->importPdfBytes($bytes);
        if ($source->pageCount() < 1 || $this->pageCount + $source->pageCount() > $this->maxPages) throw new PdfException('PDF page limit exceeded');
        for ($i = 1; $i <= $source->pageCount(); $i++) {
            $template = $source->page($i);
            $this->document->addPage([$template->widthPt(), $template->heightPt()])->template($template, 0, 0);
            $this->pageCount++;
        }
        return $this;
    }

    /** Places a JPEG, PNG or GD-supported GIF on a centred A4 page. */
    public function appendImage(string $bytes): self
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > $this->maxImagePixels
            || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF], true)) throw new PdfException('Unsupported or oversized image');
        if ($info[2] === IMAGETYPE_GIF || ($info[2] === IMAGETYPE_PNG && strlen($bytes) > 28 && ord($bytes[28]) !== 0)) {
            if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) throw new PdfException('GD is required for this image');
            $image = @imagecreatefromstring($bytes);
            if ($image === false) throw new PdfException('Could not decode image');
            imageinterlace($image, false);
            ob_start();
            try {
                if (!imagepng($image)) throw new PdfException('Could not encode image');
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
                imagedestroy($image);
            }
        }
        if ($this->pageCount >= $this->maxPages) throw new PdfException('PDF page limit exceeded');
        $scale = min(523 / $info[0], 770 / $info[1]);
        $width = $info[0] * $scale;
        $height = $info[1] * $scale;
        $this->document->addPage([595, 842])->image(Image::fromBytes($bytes), x: (595 - $width) / 2, y: (842 - $height) / 2, w: $width, h: $height);
        $this->pageCount++;
        return $this;
    }

    public function output(): string
    {
        if (!$this->pageCount) throw new PdfException('No pages to output');
        return $this->document->output();
    }
}
