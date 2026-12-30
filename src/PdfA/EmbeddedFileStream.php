<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\PdfA;

use DragonOfMercy\PhpPdf\Writer\Object\BodyStream;

/**
 * An /EmbeddedFile stream: the given dictionary plus /Length and the raw file
 * bytes (uncompressed, so /Params /Size and /CheckSum match the bytes).
 *
 * @internal
 */
final readonly class EmbeddedFileStream extends BodyStream {}
