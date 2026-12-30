<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Writer\Object;

/**
 * A stream made of a dictionary (without /Length) and a body written verbatim.
 * /Length is added at toBytes() time, so it cannot drift from the actual body size.
 * Extending it is all a stream class needs to be encrypted by Document. PdfEditor,
 * on an encrypted source, accepts only ImageStream (see IncrementalObjectEncryptor).
 *
 * @internal
 */
abstract readonly class BodyStream implements PdfObject
{
    final public function __construct(
        private Dictionary $dictionary,
        private string $body,
    ) {}

    /** @internal */
    public function dictionary(): Dictionary
    {
        return $this->dictionary;
    }

    /** @internal */
    public function body(): string
    {
        return $this->body;
    }

    public function toBytes(): string
    {
        $dict = $this->dictionary->withEntry(
            Name::of('Length'),
            PdfNumber::ofInt(strlen($this->body)),
        );
        return $dict->toBytes() . "\nstream\n" . $this->body . "\nendstream";
    }
}
