<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Font\Custom;

use DragonOfMercy\PhpPdf\Writer\Object\BodyStream;

/**
 * PDF stream object carrying a custom dictionary plus a verbatim body.
 * Used for FontFile2 (TTF, /Length1 = raw size), FontFile3 (OpenType/CFF,
 * no /Length1), and ToUnicode CMap streams.
 *
 * @internal
 */
final readonly class FontStream extends BodyStream {}
