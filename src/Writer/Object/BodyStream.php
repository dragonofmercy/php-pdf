<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Writer\Object;

/**
 * A stream made of a dictionary (without /Length) and a body written verbatim.
 * Implementing it is all a stream class needs to be encrypted with the document.
 *
 * @internal
 */
interface BodyStream extends PdfObject
{
    public function dictionary(): Dictionary;

    public function body(): string;
}
