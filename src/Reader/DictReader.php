<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Reader;

use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\HexString;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfBoolean;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNumber;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use DragonOfMercy\PhpPdf\Writer\Object\PdfString;
use DragonOfMercy\PhpPdf\Writer\Object\TextString;

/**
 * Typed extraction of Dictionary entries with optional reference resolution.
 * Returns null on absent keys or type mismatches; callers decide whether
 * that is fatal.
 *
 * @internal
 */
final readonly class DictReader
{
    /** @param ?\Closure(PdfObject): PdfObject $resolve */
    public static function int(Dictionary $dict, string $key, ?\Closure $resolve = null): ?int
    {
        $value = self::entry($dict, $key, $resolve);
        if (!$value instanceof PdfNumber) {
            return null;
        }
        $number = $value->value();
        return is_int($number) ? $number : (int) $number;
    }

    /** @param ?\Closure(PdfObject): PdfObject $resolve */
    public static function name(Dictionary $dict, string $key, ?\Closure $resolve = null): ?string
    {
        $value = self::entry($dict, $key, $resolve);
        return $value instanceof Name ? $value->value() : null;
    }

    /**
     * @param ?\Closure(PdfObject): PdfObject $resolve
     * @return ?list<int>
     */
    public static function intList(Dictionary $dict, string $key, ?\Closure $resolve = null): ?array
    {
        $value = self::entry($dict, $key, $resolve);
        if (!$value instanceof PdfArray) {
            return null;
        }
        $ints = [];
        foreach ($value->elements() as $element) {
            if ($resolve !== null) {
                $element = $resolve($element);
            }
            if (!$element instanceof PdfNumber) {
                return null;
            }
            $number = $element->value();
            $ints[] = is_int($number) ? $number : (int) $number;
        }
        return $ints;
    }

    /** @param ?\Closure(PdfObject): PdfObject $resolve */
    public static function dictionary(Dictionary $dict, string $key, ?\Closure $resolve = null): ?Dictionary
    {
        $value = self::entry($dict, $key, $resolve);
        return $value instanceof Dictionary ? $value : null;
    }

    /** @param ?\Closure(PdfObject): PdfObject $resolve */
    public static function array(Dictionary $dict, string $key, ?\Closure $resolve = null): ?PdfArray
    {
        $value = self::entry($dict, $key, $resolve);
        return $value instanceof PdfArray ? $value : null;
    }

    /** @param ?\Closure(PdfObject): PdfObject $resolve */
    public static function bool(Dictionary $dict, string $key, ?\Closure $resolve = null): ?bool
    {
        $value = self::entry($dict, $key, $resolve);
        return $value instanceof PdfBoolean ? $value->value() : null;
    }

    /**
     * Decodes a PDF text-string object (TextString, PdfString, or HexString) to
     * a PHP UTF-8 string: UTF-16BE after a \xFE\xFF BOM, UTF-8 after a \xEF\xBB\xBF
     * one, else single-byte text.
     * Returns null for a null input, an invalid hex payload, or any other type.
     */
    public static function decodeText(?PdfObject $value): ?string
    {
        if ($value instanceof TextString) {
            return $value->value();
        }
        $bytes = self::stringBytes($value);
        if ($bytes === null) {
            return null;
        }
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        // php-pdf up to 1.15 wrote form names and values as raw UTF-8: keep those readable.
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        // shortcut: ISO-8859-1 stands in for PDFDocEncoding, add a table if 0x18-0x1F / 0x80-0xA0 (quotes, dashes, euro) matter.
        return mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
    }

    /**
     * Raw bytes of a literal or hex string, for strings that are not text (/DA).
     * Returns null for a null input, an invalid hex payload, or any other type.
     */
    public static function stringBytes(?PdfObject $value): ?string
    {
        if ($value instanceof PdfString) {
            return $value->value();
        }
        if ($value instanceof HexString) {
            $binary = hex2bin($value->hex());
            return $binary === false ? null : $binary;
        }
        return null;
    }

    /** @param ?\Closure(PdfObject): PdfObject $resolve */
    private static function entry(Dictionary $dict, string $key, ?\Closure $resolve): ?PdfObject
    {
        $value = $dict->get(Name::of($key));
        if ($value === null) {
            return null;
        }
        return $resolve !== null ? $resolve($value) : $value;
    }
}
