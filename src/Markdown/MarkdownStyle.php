<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Markdown;

use DragonOfMercy\PhpPdf\Color;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * Immutable styling configuration consumed by the Markdown renderer.
 *
 * Heading and body font sizes are in POINTS (typographic convention); every
 * spacing and indent value is a document-unit float. Sensible defaults let
 * most callers use ::default() and tweak only what they need via the with*()
 * mutators, each of which rebuilds the object through the validating
 * constructor.
 */
final readonly class MarkdownStyle
{
    /**
     * @param array<int,float> $headingSizes keys 1..6, font size in points
     * @param list<string>     $bulletGlyphs glyphs cycled per nesting depth
     * @param ?Color           $headingColor null follows $textColor
     * @param float            $lineHeight   multiple of the font size
     */
    private function __construct(
        public array $headingSizes,
        public ?float $bodySize,
        public float $paragraphSpacing,
        public float $headingSpacingBefore,
        public float $headingSpacingAfter,
        public float $listItemSpacing,
        public float $blockSpacing,
        public Font $codeFont,
        public ?Color $codeBackground,
        public float $codeBlockPadding,
        public Color $linkColor,
        public bool $linkUnderline,
        public Color $blockQuoteBarColor,
        public float $blockQuoteBarWidth,
        public float $blockQuoteIndent,
        public float $listIndent,
        public array $bulletGlyphs,
        public Color $textColor,
        public ?Color $headingColor,
        public float $lineHeight,
    ) {
        for ($level = 1; $level <= 6; $level++) {
            if (!array_key_exists($level, $headingSizes)) {
                throw new PdfException("Markdown heading size for level {$level} is missing");
            }
            $size = $headingSizes[$level];
            if ($size <= 0) {
                throw new PdfException("Markdown heading size for level {$level} must be positive, got {$size}");
            }
        }

        if ($bodySize !== null && $bodySize <= 0) {
            throw new PdfException("Markdown body size must be positive, got {$bodySize}");
        }

        foreach (
            [
                'paragraph spacing' => $paragraphSpacing,
                'heading spacing before' => $headingSpacingBefore,
                'heading spacing after' => $headingSpacingAfter,
                'list item spacing' => $listItemSpacing,
                'block spacing' => $blockSpacing,
                'code block padding' => $codeBlockPadding,
                'block quote bar width' => $blockQuoteBarWidth,
                'block quote indent' => $blockQuoteIndent,
                'list indent' => $listIndent,
            ] as $label => $value
        ) {
            if ($value < 0) {
                throw new PdfException("Markdown {$label} cannot be negative, got {$value}");
            }
        }

        if ($bulletGlyphs === []) {
            throw new PdfException('Markdown bullet glyphs cannot be empty');
        }
        foreach ($bulletGlyphs as $depth => $glyph) {
            if ($glyph === '') {
                throw new PdfException("Markdown bullet glyph for depth {$depth} cannot be an empty string");
            }
        }

        if ($lineHeight <= 0) {
            throw new PdfException("Markdown line height must be positive, got {$lineHeight}");
        }
    }

    public static function default(): self
    {
        return new self(
            headingSizes: [1 => 24.0, 2 => 20.0, 3 => 16.0, 4 => 14.0, 5 => 12.0, 6 => 11.0],
            bodySize: null,
            paragraphSpacing: 3.0,
            headingSpacingBefore: 4.0,
            headingSpacingAfter: 2.0,
            listItemSpacing: 1.0,
            blockSpacing: 3.0,
            codeFont: Font::courier(),
            codeBackground: Color::rgb(245, 245, 245),
            codeBlockPadding: 2.0,
            linkColor: Color::rgb(0, 0, 238),
            linkUnderline: true,
            blockQuoteBarColor: Color::rgb(200, 200, 200),
            blockQuoteBarWidth: 1.0,
            blockQuoteIndent: 4.0,
            listIndent: 6.0,
            bulletGlyphs: ['-', '*', '+'],
            textColor: Color::rgb(0, 0, 0),
            headingColor: null,
            lineHeight: LineBreaker::LINE_HEIGHT_FACTOR,
        );
    }

    public function withHeadingSize(int $level, float $size): self
    {
        $sizes = $this->headingSizes;
        $sizes[$level] = $size;

        return $this->with(['headingSizes' => $sizes]);
    }

    public function withBodySize(?float $size): self
    {
        return $this->with(['bodySize' => $size]);
    }

    /** Color of all text except links; also list markers and thematic breaks. */
    public function withTextColor(Color $color): self
    {
        return $this->with(['textColor' => $color]);
    }

    /** Null makes headings follow the text color. */
    public function withHeadingColor(?Color $color): self
    {
        return $this->with(['headingColor' => $color]);
    }

    /** Line height as a multiple of the font size, code blocks included. */
    public function withLineHeight(float $factor): self
    {
        return $this->with(['lineHeight' => $factor]);
    }

    public function withParagraphSpacing(float $spacing): self
    {
        return $this->with(['paragraphSpacing' => $spacing]);
    }

    /** Null before/after keep the current value. */
    public function withHeadingSpacing(?float $before = null, ?float $after = null): self
    {
        return $this->with([
            'headingSpacingBefore' => $before ?? $this->headingSpacingBefore,
            'headingSpacingAfter' => $after ?? $this->headingSpacingAfter,
        ]);
    }

    public function withListItemSpacing(float $spacing): self
    {
        return $this->with(['listItemSpacing' => $spacing]);
    }

    /** Space between two blocks; also the height taken by a thematic break. */
    public function withBlockSpacing(float $spacing): self
    {
        return $this->with(['blockSpacing' => $spacing]);
    }

    public function withCodeFont(Font $font): self
    {
        return $this->with(['codeFont' => $font]);
    }

    public function withCodeBackground(?Color $color): self
    {
        return $this->with(['codeBackground' => $color]);
    }

    public function withCodeBlockPadding(float $padding): self
    {
        return $this->with(['codeBlockPadding' => $padding]);
    }

    public function withLinkColor(Color $color): self
    {
        return $this->with(['linkColor' => $color]);
    }

    public function withLinkUnderline(bool $underline): self
    {
        return $this->with(['linkUnderline' => $underline]);
    }

    /** Null width/indent keep the current value. */
    public function withBlockQuoteBar(Color $color, ?float $width = null, ?float $indent = null): self
    {
        return $this->with([
            'blockQuoteBarColor' => $color,
            'blockQuoteBarWidth' => $width ?? $this->blockQuoteBarWidth,
            'blockQuoteIndent' => $indent ?? $this->blockQuoteIndent,
        ]);
    }

    public function withListIndent(float $indent): self
    {
        return $this->with(['listIndent' => $indent]);
    }

    /**
     * One marker per nesting depth, cycled when lists nest deeper. The body font
     * must contain the glyphs: the standard 14 fonts print '?' for unknown ones.
     *
     * @param list<string> $glyphs
     */
    public function withBulletGlyphs(array $glyphs): self
    {
        return $this->with(['bulletGlyphs' => $glyphs]);
    }

    /**
     * Copy with the given properties replaced, re-validated by the constructor.
     * An explicit null is kept for the nullable ones.
     *
     * @param array{
     *     headingSizes?: array<int, float>,
     *     bodySize?: ?float,
     *     paragraphSpacing?: float,
     *     headingSpacingBefore?: float,
     *     headingSpacingAfter?: float,
     *     listItemSpacing?: float,
     *     blockSpacing?: float,
     *     codeFont?: Font,
     *     codeBackground?: ?Color,
     *     codeBlockPadding?: float,
     *     linkColor?: Color,
     *     linkUnderline?: bool,
     *     blockQuoteBarColor?: Color,
     *     blockQuoteBarWidth?: float,
     *     blockQuoteIndent?: float,
     *     listIndent?: float,
     *     bulletGlyphs?: list<string>,
     *     textColor?: Color,
     *     headingColor?: ?Color,
     *     lineHeight?: float,
     * } $changes
     */
    private function with(array $changes): self
    {
        return new self(
            headingSizes: $changes['headingSizes'] ?? $this->headingSizes,
            bodySize: array_key_exists('bodySize', $changes) ? $changes['bodySize'] : $this->bodySize,
            paragraphSpacing: $changes['paragraphSpacing'] ?? $this->paragraphSpacing,
            headingSpacingBefore: $changes['headingSpacingBefore'] ?? $this->headingSpacingBefore,
            headingSpacingAfter: $changes['headingSpacingAfter'] ?? $this->headingSpacingAfter,
            listItemSpacing: $changes['listItemSpacing'] ?? $this->listItemSpacing,
            blockSpacing: $changes['blockSpacing'] ?? $this->blockSpacing,
            codeFont: $changes['codeFont'] ?? $this->codeFont,
            codeBackground: array_key_exists('codeBackground', $changes) ? $changes['codeBackground'] : $this->codeBackground,
            codeBlockPadding: $changes['codeBlockPadding'] ?? $this->codeBlockPadding,
            linkColor: $changes['linkColor'] ?? $this->linkColor,
            linkUnderline: $changes['linkUnderline'] ?? $this->linkUnderline,
            blockQuoteBarColor: $changes['blockQuoteBarColor'] ?? $this->blockQuoteBarColor,
            blockQuoteBarWidth: $changes['blockQuoteBarWidth'] ?? $this->blockQuoteBarWidth,
            blockQuoteIndent: $changes['blockQuoteIndent'] ?? $this->blockQuoteIndent,
            listIndent: $changes['listIndent'] ?? $this->listIndent,
            bulletGlyphs: $changes['bulletGlyphs'] ?? $this->bulletGlyphs,
            textColor: $changes['textColor'] ?? $this->textColor,
            headingColor: array_key_exists('headingColor', $changes) ? $changes['headingColor'] : $this->headingColor,
            lineHeight: $changes['lineHeight'] ?? $this->lineHeight,
        );
    }
}
