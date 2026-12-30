<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Writer\Object;

use DragonOfMercy\PhpPdf\Exception\PdfException;

/**
 * PDF hexadecimal string (PDF 1.7 §7.3.4.3). Emitted as uppercase hex
 * between angle brackets, no whitespace.
 *
 * @internal
 */
final readonly class HexString implements PdfObject
{
    private function __construct(private string $hex) {}

    public static function of(string $hex): self
    {
        return new self(strtoupper($hex));
    }

    /** @internal */
    public function hex(): string
    {
        return $this->hex;
    }

    /** The decoded binary value; $operation only words the error message. */
    public function bytes(string $operation): string
    {
        $bytes = hex2bin($this->hex);
        if ($bytes === false) {
            throw new PdfException("Invalid hex string for {$operation}: {$this->hex}");
        }
        return $bytes;
    }

    public function toBytes(): string
    {
        return '<' . $this->hex . '>';
    }
}
