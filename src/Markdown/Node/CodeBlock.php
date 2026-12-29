<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Markdown\Node;

/**
 * A fenced or indented code block with an optional language hint. The parser
 * ends every line of $text with "\n", the last one included.
 *
 * @internal
 */
final readonly class CodeBlock implements BlockNode
{
    public function __construct(
        public string $text,
        public ?string $lang,
    ) {
    }
}
