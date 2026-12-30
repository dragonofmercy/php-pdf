<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Writer\Object;

/**
 * PDF text string (PDF 1.7 §7.9.2.2). UTF-8 input is re-encoded as UTF-16BE
 * with a leading BOM (FEFF), then serialized as an uppercase hex string.
 *
 * @internal
 */
final readonly class TextString implements PdfObject
{
    private function __construct(private string $utf8) {}

    public static function of(string $utf8): self
    {
        return new self($utf8);
    }

    /**
     * Text shown by the viewer: a plain literal when it is ASCII, UTF-16BE otherwise.
     * Input that is not UTF-8 is taken as already encoded and its bytes are kept.
     */
    public static function literalOrUtf16(string $text): PdfString|self
    {
        return mb_check_encoding($text, 'ASCII') || !mb_check_encoding($text, 'UTF-8')
            ? PdfString::of($text)
            : new self($text);
    }

    /** @internal */
    public function value(): string
    {
        return $this->utf8;
    }

    /** The string content as a reader sees it, BOM included. */
    public function encodedValue(): string
    {
        return "\xFE\xFF" . mb_convert_encoding($this->utf8, 'UTF-16BE', 'UTF-8');
    }

    public function toBytes(): string
    {
        return '<' . strtoupper(bin2hex($this->encodedValue())) . '>';
    }
}
