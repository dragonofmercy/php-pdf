<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Form\Flatten;

use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Form\Fill\FieldValueApplier;
use DragonOfMercy\PhpPdf\Form\Fill\FormFieldType;
use DragonOfMercy\PhpPdf\Form\Fill\ResolvedField;
use DragonOfMercy\PhpPdf\Reader\DictReader;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Writer\Object\CompressedStream;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\IndirectObject;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfArray;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNull;
use DragonOfMercy\PhpPdf\Writer\Object\PdfNumber;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use DragonOfMercy\PhpPdf\Writer\Object\PdfReference;

/**
 * Burns each target field's widget appearance into the content stream of the
 * page it sits on and strips the widgets from those pages' /Annots, returning
 * the objects to append and the flattened field object numbers (the caller
 * removes them from /AcroForm /Fields). Existing appearance streams are
 * referenced by object number (never copied); only freshly generated
 * appearances become new objects.
 *
 * @internal
 */
final class FieldFlattener
{
    /** Annotation /F bits that keep a widget off the screen: Hidden (2) and NoView (32). */
    private const int INVISIBLE_FLAGS = 2 | 32;

    /** @var array<int, ?string> checkedState() by field object id (inline fields all have object number 0), as it reads every widget of the field */
    private array $checkedStates = [];

    public function __construct(
        private readonly PdfReader $reader,
        private readonly FieldValueApplier $applier,
    ) {}

    /**
     * @param list<FlattenTarget> $targets
     * @param callable(): int $allocate
     * @param array<int, IndirectObject> $latest objects already re-emitted in this revision, by object number
     */
    public function flatten(array $targets, callable $allocate, array $latest): FlattenResult
    {
        /** @var list<int> $removedFieldObjectNumbers */
        $removedFieldObjectNumbers = [];
        /** @var array<int, true> $flattenedWidgets widget object number => true */
        $flattenedWidgets = [];
        /** @var list<IndirectObject> $extraObjects generated appearance XObjects */
        $extraObjects = [];
        /**
         * Burns keyed by widget object number: the appearance reference and the
         * cm matrix to place it.
         * @var array<int, array{ref: PdfReference, cm: list<float>}> $burns
         */
        $burns = [];

        foreach ($targets as $target) {
            $field = $target->field;
            $removedFieldObjectNumbers[] = $field->objectNumber;

            foreach ($field->widgetObjectNumbers as $widgetNum) {
                $flattenedWidgets[$widgetNum] = true;
                $widgetDict = $this->reader->resolve($this->reader->object($widgetNum));
                if (!$widgetDict instanceof Dictionary) {
                    throw new PdfException("Field '{$field->name}': widget {$widgetNum} is not a dictionary");
                }
                if ($this->drawsNothing($target, $widgetDict)) {
                    continue; // stripped from the page, nothing to burn
                }
                $rect = $this->widgetRect($widgetDict, $widgetNum, $field->name);
                ['ref' => $ref, 'cm' => $cm, 'newObject' => $newObject]
                    = $this->appearanceFor($target, $widgetNum, $widgetDict, $rect, $allocate);
                if ($newObject !== null) {
                    $extraObjects[] = $newObject;
                }
                $burns[$widgetNum] = ['ref' => $ref, 'cm' => $cm];
            }
        }

        $pageObjects = $this->rewritePages($flattenedWidgets, $burns, $allocate, $extraObjects, $latest);

        return new FlattenResult([...$pageObjects, ...$extraObjects], $removedFieldObjectNumbers);
    }

    /**
     * True when a viewer shows nothing for the widget: it is hidden, or it is an
     * unselected checkbox / radio without an /Off appearance (which is optional)
     * or without any appearance.
     */
    private function drawsNothing(FlattenTarget $target, Dictionary $widget): bool
    {
        $flags = DictReader::int($widget, 'F', $this->reader->resolve(...)) ?? 0;
        if (($flags & self::INVISIBLE_FLAGS) !== 0) {
            return true;
        }
        if ($target->field->type !== FormFieldType::Checkbox && $target->field->type !== FormFieldType::Radio) {
            return false;
        }
        $ap = DictReader::dictionary($widget, 'AP', $this->reader->resolve(...));
        $n = $ap !== null ? $this->resolveEntry($ap, 'N') : null;
        $selected = $target->value !== null && $target->value !== false;
        if (!$n instanceof Dictionary) {
            return !$selected && !$n instanceof ReadStream;
        }
        if ($this->wantedState($target, $widget, $n) !== 'Off') {
            return false;
        }
        if ($n->entries() === [] && $selected) {
            return false; // selected but no state to draw: let appearanceFor() report it
        }
        $off = $this->resolveEntry($n, 'Off');
        return $off === null || $off instanceof PdfNull;
    }

    /**
     * Resolves the appearance to burn for one widget. When the target requests
     * regeneration (filled this session) or the widget has no usable /AP, the
     * appearance is generated via FieldValueApplier and returned as a new object
     * (BBox = the rect size, identity matrix). Otherwise the existing /AP /N
     * stream is referenced by number, selecting the /AS state for checkbox/radio.
     *
     * @param list<float> $rect
     * @param callable(): int $allocate
     * @return array{ref: PdfReference, cm: list<float>, newObject: ?IndirectObject}
     */
    private function appearanceFor(FlattenTarget $target, int $widgetNum, Dictionary $widgetDict, array $rect, callable $allocate): array
    {
        $field = $target->field;
        $type = $field->type;
        $isTextOrChoice = $type === FormFieldType::Text
            || $type === FormFieldType::Combobox
            || $type === FormFieldType::Listbox;

        $existing = $this->existingAppearanceRef($widgetDict, $target);

        if ($isTextOrChoice && ($target->regenerate || $existing === null)) {
            $generated = $this->generateAppearance($target, $widgetNum, $allocate);
            $rectW = abs($rect[2] - $rect[0]);
            $rectH = abs($rect[3] - $rect[1]);
            return [
                'ref' => PdfReference::to($generated->objectNumber, 0),
                'cm' => AppearancePlacement::matrix([0.0, 0.0, $rectW, $rectH], [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], $rect),
                'newObject' => $generated,
            ];
        }

        if ($existing === null) {
            throw new PdfException(
                "Cannot flatten field '{$field->name}': widget has no appearance stream to burn",
            );
        }

        $streamObj = $this->reader->resolve(PdfReference::to($existing, 0));
        if (!$streamObj instanceof ReadStream) {
            throw new PdfException(
                "Cannot flatten field '{$field->name}': appearance object {$existing} is not a stream",
            );
        }

        return [
            'ref' => PdfReference::to($existing, 0),
            'cm' => AppearancePlacement::matrix($this->streamBBox($streamObj), $this->streamMatrix($streamObj), $rect),
            'newObject' => null,
        ];
    }

    /**
     * Returns the object number of the existing /AP /N appearance stream for a
     * widget, selecting the current on/off state for checkbox/radio from the
     * target's final value, or null when none is referencable.
     */
    private function existingAppearanceRef(Dictionary $widget, FlattenTarget $target): ?int
    {
        $ap = DictReader::dictionary($widget, 'AP', $this->reader->resolve(...));
        if ($ap === null) {
            return null;
        }
        $n = $this->resolveEntry($ap, 'N');
        if (!$n instanceof Dictionary) {
            $ref = $ap->get(Name::of('N'));
            return $ref instanceof PdfReference ? $ref->objectNumber : null; // text / choice: a single stream
        }
        // Checkbox / radio: pick the stream for the wanted state.
        $state = $this->wantedState($target, $widget, $n);
        $stateRef = $n->get(Name::of($state));
        return $stateRef instanceof PdfReference ? $stateRef->objectNumber : null;
    }

    /**
     * The state name to burn for a checkbox/radio widget: the one it shows now,
     * unless a value says its appearance is out of date, then its on-state when the
     * final value selects it, else 'Off'.
     */
    private function wantedState(FlattenTarget $target, Dictionary $widget, Dictionary $nDict): string
    {
        $stored = $this->resolveEntry($target->field->dict, 'V');
        $hasValue = $target->filled || ($stored !== null && !$stored instanceof PdfNull);
        if (!$target->regenerate || !$hasValue) {
            $shown = DictReader::name($widget, 'AS', $this->reader->resolve(...));
            if ($shown !== null && ($shown === 'Off' || $nDict->get(Name::of($shown)) !== null)) {
                return $shown;
            }
        }
        $onState = $this->applier->onStateName($widget);
        if ($onState === null) {
            return 'Off';
        }
        $value = $target->value;
        if ($target->field->type === FormFieldType::Checkbox) {
            return $value === true && $onState === $this->checkedState($target) ? $onState : 'Off';
        }
        // Radio: value is the chosen export name; this widget is on iff it matches.
        return (is_string($value) && $value === $onState) ? $onState : 'Off';
    }

    /**
     * The on-state that a checked checkbox selects among its widgets: the stored
     * /V when it names one, else the first one, as setField() does.
     */
    private function checkedState(FlattenTarget $target): ?string
    {
        $fieldId = spl_object_id($target->field);
        if (array_key_exists($fieldId, $this->checkedStates)) {
            return $this->checkedStates[$fieldId];
        }
        $onStates = $this->applier->onStates($target->field);
        $stored = $target->filled ? null : DictReader::name($target->field->dict, 'V', $this->reader->resolve(...));

        return $this->checkedStates[$fieldId] = $stored !== null && in_array($stored, $onStates, true)
            ? $stored
            : FieldValueApplier::firstOnState($onStates);
    }

    /**
     * Generates the appearance XObject for one widget of a text/choice field via the fill
     * pipeline and returns the appearance IndirectObject (a CompressedStream).
     * The field re-emit object produced by the applier is discarded - the field
     * is being stripped.
     *
     * @param callable(): int $allocate
     */
    private function generateAppearance(FlattenTarget $target, int $widgetNum, callable $allocate): IndirectObject
    {
        $value = $target->value ?? '';
        $field = $target->field;
        // Narrowed to this widget: the applier draws every widget it is given.
        $single = new ResolvedField(
            objectNumber: $field->objectNumber,
            dict: $field->dict,
            widgetObjectNumbers: [$widgetNum],
            name: $field->name,
            type: $field->type,
            flags: $field->flags,
            defaultAppearance: $field->defaultAppearance,
            options: $field->options,
        );
        $applied = $this->applier->apply($single, $value, $allocate);
        foreach ($applied->objects as $obj) {
            if ($obj->payload() instanceof CompressedStream) {
                return $obj;
            }
        }
        throw new PdfException(
            "Internal error: no appearance stream generated for field '{$field->name}'",
        );
    }

    /**
     * Re-emits every page that hosts a flattened widget: appends a burn content
     * stream to /Contents, registers the appearances in /Resources /XObject, and
     * removes the flattened widgets from /Annots. A page whose flattened widgets
     * draw nothing only gets the new /Annots.
     *
     * @param array<int, true> $flattenedWidgets
     * @param array<int, array{ref: PdfReference, cm: list<float>}> $burns
     * @param callable(): int $allocate
     * @param list<IndirectObject> $extraObjects burned content streams are appended here
     * @param array<int, IndirectObject> $latest
     * @return list<IndirectObject>
     */
    private function rewritePages(array $flattenedWidgets, array $burns, callable $allocate, array &$extraObjects, array $latest): array
    {
        $pages = [];
        $pageCount = $this->reader->pageCount();
        for ($i = 1; $i <= $pageCount; $i++) {
            $readPage = $this->reader->page($i);
            // Page operations may have rewritten this page already: build on that version.
            $pageDict = ($latest[$readPage->objectNumber ?? 0] ?? null)?->dictionaryPayload() ?? $readPage->dict;
            $annots = DictReader::array($pageDict, 'Annots', $this->reader->resolve(...));
            if ($annots === null) {
                continue;
            }

            $keptAnnots = [];
            $pageBurns = [];
            foreach ($annots->elements() as $el) {
                if ($el instanceof PdfReference && isset($flattenedWidgets[$el->objectNumber])) {
                    if (isset($burns[$el->objectNumber])) {
                        $pageBurns[] = $burns[$el->objectNumber];
                    }
                    continue;
                }
                $keptAnnots[] = $el;
            }
            if (count($keptAnnots) === count($annots->elements())) {
                continue;
            }

            if ($readPage->objectNumber === null) {
                throw new PdfException("Cannot flatten: page {$i} has no object number");
            }
            $pages[] = $this->rewriteOnePage(
                $readPage->objectNumber,
                $pageDict,
                $readPage->resources,
                $readPage->contents,
                $keptAnnots,
                $pageBurns,
                $allocate,
                $extraObjects,
            );
        }
        return $pages;
    }

    /**
     * Builds the re-emitted page object plus its burn content stream.
     *
     * @param list<\DragonOfMercy\PhpPdf\Writer\Object\PdfReference> $contents
     * @param list<PdfObject> $keptAnnots
     * @param list<array{ref: PdfReference, cm: list<float>}> $pageBurns
     * @param callable(): int $allocate
     * @param list<IndirectObject> $extraObjects
     */
    private function rewriteOnePage(
        int $pageObjectNumber,
        Dictionary $pageDict,
        ?Dictionary $resources,
        array $contents,
        array $keptAnnots,
        array $pageBurns,
        callable $allocate,
        array &$extraObjects,
    ): IndirectObject {
        $pageDict = $pageDict->withEntry(Name::of('Annots'), PdfArray::of(...$keptAnnots));
        if ($pageBurns === []) {
            return IndirectObject::of($pageObjectNumber, 0, $pageDict);
        }

        // Register each burn under a fresh /XObject name, build the burn content.
        $resources ??= Dictionary::empty();
        $xobjects = DictReader::dictionary($resources, 'XObject', $this->reader->resolve(...)) ?? Dictionary::empty();
        $existingNames = [];
        foreach ($xobjects->entries() as [$key, $_v]) {
            $existingNames[$key->value()] = true;
        }

        // Closes the q opened before the original content, so its leftover graphics state cannot leak into the burns.
        $content = "Q\n";
        $counter = 0;
        foreach ($pageBurns as $burn) {
            do {
                $name = 'PXFlat' . $counter++;
            } while (isset($existingNames[$name]));
            $existingNames[$name] = true;
            $xobjects = $xobjects->withEntry(Name::of($name), $burn['ref']);
            [$a, $b, $c, $d, $e, $f] = $burn['cm'];
            $content .= 'q ' . self::num($a) . ' ' . self::num($b) . ' ' . self::num($c) . ' '
                . self::num($d) . ' ' . self::num($e) . ' ' . self::num($f) . ' cm /' . $name . " Do Q\n";
        }

        $burnStreamNumber = $allocate();
        $extraObjects[] = IndirectObject::of($burnStreamNumber, 0, CompressedStream::of($content));

        $saveStreamNumber = $allocate();
        $extraObjects[] = IndirectObject::of($saveStreamNumber, 0, CompressedStream::of("q\n"));

        $newContents = [PdfReference::to($saveStreamNumber, 0), ...$contents, PdfReference::to($burnStreamNumber, 0)];

        $updated = $pageDict
            ->withEntry(Name::of('Resources'), $resources->withEntry(Name::of('XObject'), $xobjects))
            ->withEntry(Name::of('Contents'), PdfArray::of(...$newContents));

        return IndirectObject::of($pageObjectNumber, 0, $updated);
    }

    private static function num(float $v): string
    {
        return PdfNumber::ofFloat($v)->toBytes();
    }

    /**
     * Reads a widget's /Rect as corner-normalized [llx, lly, urx, ury].
     *
     * @return list<float>
     */
    private function widgetRect(Dictionary $widget, int $widgetNum, string $fieldName): array
    {
        $rect = $this->resolveEntry($widget, 'Rect');
        if (!$rect instanceof PdfArray || count($rect->elements()) !== 4) {
            throw new PdfException("Field '{$fieldName}': widget {$widgetNum} has no usable /Rect");
        }
        $c = [];
        foreach ($rect->elements() as $el) {
            $n = $this->reader->resolve($el);
            if (!$n instanceof PdfNumber) {
                throw new PdfException("Field '{$fieldName}': /Rect has a non-numeric element");
            }
            $c[] = (float) $n->value();
        }
        return [min($c[0], $c[2]), min($c[1], $c[3]), max($c[0], $c[2]), max($c[1], $c[3])];
    }

    /**
     * Reads /BBox from an appearance stream, defaulting to [0,0,0,0] when absent.
     *
     * @return list<float>
     */
    private function streamBBox(ReadStream $stream): array
    {
        return $this->readNumberArray($stream->dict, 'BBox', 4, [0.0, 0.0, 0.0, 0.0]);
    }

    /**
     * Reads /Matrix from an appearance stream, defaulting to identity when absent.
     *
     * @return list<float>
     */
    private function streamMatrix(ReadStream $stream): array
    {
        return $this->readNumberArray($stream->dict, 'Matrix', 6, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]);
    }

    /**
     * Reads a dict entry expected to be an array of exactly $count numbers,
     * returning $default (a copy) when absent, the wrong type, or the wrong
     * length. Non-numeric elements become 0.0.
     *
     * @param list<float> $default
     * @return list<float>
     */
    private function readNumberArray(Dictionary $dict, string $key, int $count, array $default): array
    {
        $raw = $this->resolveEntry($dict, $key);
        if (!$raw instanceof PdfArray || count($raw->elements()) !== $count) {
            return $default;
        }
        $out = [];
        foreach ($raw->elements() as $el) {
            $n = $this->reader->resolve($el);
            $out[] = $n instanceof PdfNumber ? (float) $n->value() : 0.0;
        }
        return $out;
    }

    /** Resolves a dict entry, returning null when the key is absent. */
    private function resolveEntry(Dictionary $dict, string $key): ?PdfObject
    {
        $value = $dict->get(Name::of($key));
        return $value !== null ? $this->reader->resolve($value) : null;
    }
}
