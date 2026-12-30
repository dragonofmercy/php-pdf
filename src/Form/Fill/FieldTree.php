<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Form\Fill;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Reader\DictReader;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;

/**
 * Walks the AcroForm field tree of an opened PDF, resolving inheritance and
 * returning one {@see ResolvedField} per terminal field.
 *
 * @internal
 */
final class FieldTree
{
    private const int MAX_DEPTH = 50;

    /** @var list<ResolvedField>|null */
    private ?array $cachedFields = null;

    public function __construct(private readonly PdfReader $reader) {}

    /**
     * Returns all terminal AcroForm fields from the opened PDF, with
     * inheritance applied. Returns an empty list when the document has no
     * /AcroForm, or the /AcroForm has no /Fields.
     *
     * Result is cached: repeated calls reuse one walk.
     *
     * @return list<ResolvedField>
     */
    public function terminalFields(): array
    {
        if ($this->cachedFields !== null) {
            return $this->cachedFields;
        }

        $catalog = $this->reader->catalog();
        $acroFormRaw = $catalog->get(Name::of('AcroForm'));
        if ($acroFormRaw === null) {
            return $this->cachedFields = [];
        }

        $acroForm = $this->reader->resolve($acroFormRaw);
        if (!$acroForm instanceof Dictionary) {
            return $this->cachedFields = [];
        }

        $fieldsRaw = $acroForm->get(Name::of('Fields'));
        if ($fieldsRaw === null) {
            return $this->cachedFields = [];
        }
        $fields = $this->reader->resolve($fieldsRaw);
        if (!$fields instanceof PdfArray) {
            return $this->cachedFields = [];
        }

        // Seed the inherited /DA from the AcroForm dict
        $inheritedDa = DictReader::stringBytes($acroForm->get(Name::of('DA')));

        /** @var array{ft: ?string, ff: int, v: ?PdfObject, da: ?string} $inherited */
        $inherited = ['ft' => null, 'ff' => 0, 'v' => null, 'da' => $inheritedDa];

        $results = [];
        foreach ($fields->elements() as $fieldRef) {
            $resolved = $this->reader->resolve($fieldRef);
            // 0 is the free-list head sentinel used for directly-inlined (non-indirect)
            // field dicts; conforming PDFs always use indirect field objects.
            $objNum = $fieldRef instanceof PdfReference ? $fieldRef->objectNumber : 0;
            if (!$resolved instanceof Dictionary) {
                continue;
            }
            $this->walkNode($objNum, $resolved, '', $inherited, $results, 0);
        }

        return $this->cachedFields = $results;
    }

    /**
     * @param array{ft: ?string, ff: int, v: ?PdfObject, da: ?string} $inherited
     * @param list<ResolvedField> $results
     */
    private function walkNode(
        int $objNum,
        Dictionary $dict,
        string $qualifiedPrefix,
        array $inherited,
        array &$results,
        int $depth,
    ): void {
        if ($depth > self::MAX_DEPTH) {
            throw new PdfException('AcroForm field tree depth exceeds ' . self::MAX_DEPTH . '; possible circular reference or unusually deep hierarchy');
        }

        // Merge inheritable attributes: own value wins over inherited
        $ft = DictReader::name($dict, 'FT', $this->reader->resolve(...)) ?? $inherited['ft'];
        $ownFf = DictReader::int($dict, 'Ff', $this->reader->resolve(...));
        $ff = $ownFf !== null ? $ownFf : $inherited['ff'];
        $ownDa = DictReader::stringBytes($dict->get(Name::of('DA')));
        $da = $ownDa ?? $inherited['da'];

        // Build qualified name from /T partial name
        $partialT = DictReader::decodeText($dict->get(Name::of('T')));
        if ($partialT !== null && $partialT !== '') {
            $qualifiedName = $qualifiedPrefix !== '' ? $qualifiedPrefix . '.' . $partialT : $partialT;
        } else {
            $qualifiedName = $qualifiedPrefix;
        }

        // Check for /Kids
        $kidsRaw = $dict->get(Name::of('Kids'));
        if ($kidsRaw === null) {
            // No kids: this is a terminal field that is its own single widget
            $resolved = $this->buildResolvedField($objNum, $dict, [$objNum], $qualifiedName, $ft, $ff, $da, $inherited['v']);
            if ($resolved !== null) {
                $results[] = $resolved;
            }
            return;
        }

        $kids = $this->reader->resolve($kidsRaw);
        if (!$kids instanceof PdfArray) {
            return;
        }

        $kidElements = $kids->elements();
        if ($kidElements === []) {
            return;
        }

        // Single-pass: resolve each kid dict once, recording whether any carry /T.
        // This avoids a second resolve loop that the two-pass approach required.
        /** @var list<array{objNum: int, dict: Dictionary}> $resolvedKids */
        $resolvedKids = [];
        $anyKidHasPartialName = false;
        foreach ($kidElements as $kidRef) {
            $kidDict = $this->reader->resolve($kidRef);
            if (!$kidDict instanceof Dictionary) {
                continue;
            }
            $kidObjNum = $kidRef instanceof PdfReference ? $kidRef->objectNumber : 0;
            $resolvedKids[] = ['objNum' => $kidObjNum, 'dict' => $kidDict];
            $kidT = DictReader::decodeText($kidDict->get(Name::of('T')));
            if ($kidT !== null && $kidT !== '') {
                $anyKidHasPartialName = true;
            }
        }

        if ($anyKidHasPartialName) {
            // Non-terminal: recurse into each kid as a sub-field
            $inheritedV = $dict->get(Name::of('V')) ?? $inherited['v'];
            $childInherited = ['ft' => $ft, 'ff' => $ff, 'v' => $inheritedV, 'da' => $da];
            foreach ($resolvedKids as ['objNum' => $kidObjNum, 'dict' => $kidDict]) {
                $this->walkNode($kidObjNum, $kidDict, $qualifiedName, $childInherited, $results, $depth + 1);
            }
        } else {
            // Terminal: kids are widget annotations only (no /T)
            // Collect the widget object numbers from the already-resolved list
            $widgetObjNums = [];
            foreach ($resolvedKids as ['objNum' => $kidObjNum]) {
                if ($kidObjNum !== 0) {
                    $widgetObjNums[] = $kidObjNum;
                }
            }

            $resolved = $this->buildResolvedField($objNum, $dict, $widgetObjNums, $qualifiedName, $ft, $ff, $da, $inherited['v']);
            if ($resolved !== null) {
                $results[] = $resolved;
            }
        }
    }

    /**
     * @param list<int> $widgetObjectNumbers
     */
    private function buildResolvedField(
        int $objNum,
        Dictionary $dict,
        array $widgetObjectNumbers,
        string $name,
        ?string $ft,
        int $ff,
        ?string $da,
        ?PdfObject $inheritedV,
    ): ?ResolvedField {
        if ($ft === null) {
            return null;
        }

        // /V is inheritable (ISO 32000-1 12.7.3.2): when the terminal field's
        // own dict has no /V but an ancestor passed one down, inject it so that
        // downstream value reads see the inherited value.
        if ($dict->get(Name::of('V')) === null && $inheritedV !== null) {
            $dict = $dict->withEntry(Name::of('V'), $inheritedV);
        }

        $type = $this->resolveType($ft, $ff);
        if ($type === null) {
            // Unknown /FT value: skip this terminal field rather than mislabeling it.
            return null;
        }
        $options = $this->resolveOptions($dict, $type, $widgetObjectNumbers);

        return new ResolvedField(
            objectNumber: $objNum,
            dict: $dict,
            widgetObjectNumbers: $widgetObjectNumbers,
            name: $name,
            type: $type,
            flags: $ff,
            defaultAppearance: $da,
            options: $options,
        );
    }

    /**
     * Maps a /FT token and /Ff flags to a FormFieldType, or null for an
     * unrecognized /FT value. Returning null causes the terminal field to be
     * skipped so that unknown field types are silently ignored rather than
     * mislabeled as Text.
     */
    private function resolveType(string $ft, int $ff): ?FormFieldType
    {
        return match ($ft) {
            'Tx' => FormFieldType::Text,
            'Sig' => FormFieldType::Signature,
            'Ch' => ($ff & 131072) !== 0 ? FormFieldType::Combobox : FormFieldType::Listbox,
            'Btn' => ($ff & 65536) !== 0
                ? FormFieldType::PushButton
                : (($ff & 32768) !== 0 ? FormFieldType::Radio : FormFieldType::Checkbox),
            default => null,
        };
    }

    /**
     * Resolves the options list for choice and radio fields.
     *
     * For Combobox/Listbox: reads /Opt array; each entry is either a text string
     * (export==display) or a 2-element array [export, display] -> use export.
     *
     * For Radio: reads the /AP /N dictionary key names of each widget kid,
     * excluding 'Off'.
     *
     * @param list<int> $widgetObjectNumbers
     * @return list<string>
     */
    private function resolveOptions(Dictionary $dict, FormFieldType $type, array $widgetObjectNumbers): array
    {
        if ($type === FormFieldType::Combobox || $type === FormFieldType::Listbox) {
            return $this->resolveOptArray($dict);
        }

        if ($type === FormFieldType::Radio) {
            return $this->resolveRadioOptions($widgetObjectNumbers);
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function resolveOptArray(Dictionary $dict): array
    {
        $optRaw = $dict->get(Name::of('Opt'));
        if ($optRaw === null) {
            return [];
        }
        $opt = $this->reader->resolve($optRaw);
        if (!$opt instanceof PdfArray) {
            return [];
        }

        $options = [];
        foreach ($opt->elements() as $entry) {
            $resolved = $this->reader->resolve($entry);
            if ($resolved instanceof PdfArray) {
                // [export, display] pair: use export (first element)
                $elements = $resolved->elements();
                if (isset($elements[0])) {
                    $export = DictReader::decodeText($this->reader->resolve($elements[0]));
                    if ($export !== null) {
                        $options[] = $export;
                    }
                }
            } else {
                // Plain text string = export==display
                $value = DictReader::decodeText($resolved);
                if ($value !== null) {
                    $options[] = $value;
                }
            }
        }

        return $options;
    }

    /**
     * Collects radio option values from each widget's /AP /N dictionary keys,
     * excluding 'Off'.
     *
     * @param list<int> $widgetObjectNumbers
     * @return list<string>
     */
    private function resolveRadioOptions(array $widgetObjectNumbers): array
    {
        $options = [];
        foreach ($widgetObjectNumbers as $num) {
            $widgetDict = $this->reader->object($num);
            if (!$widgetDict instanceof Dictionary) {
                continue;
            }
            $apRaw = $widgetDict->get(Name::of('AP'));
            if ($apRaw === null) {
                continue;
            }
            $ap = $this->reader->resolve($apRaw);
            if (!$ap instanceof Dictionary) {
                continue;
            }
            $nRaw = $ap->get(Name::of('N'));
            if ($nRaw === null) {
                continue;
            }
            $n = $this->reader->resolve($nRaw);
            if (!$n instanceof Dictionary) {
                continue;
            }
            foreach ($n->entries() as [$key, $_value]) {
                $keyName = $key->value();
                if ($keyName !== 'Off' && !in_array($keyName, $options, true)) {
                    $options[] = $keyName;
                }
            }
        }

        return $options;
    }
}
