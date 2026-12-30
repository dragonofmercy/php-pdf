<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Markdown;

use DragonOfMercy\PhpPdf\Markdown\Node\ImageSpan;
use DragonOfMercy\PhpPdf\Markdown\Node\InlineNode;
use DragonOfMercy\PhpPdf\Markdown\Node\LinkSpan;
use DragonOfMercy\PhpPdf\Markdown\Node\TextRun;

/**
 * Parses a single logical line of Markdown text into inline AST nodes.
 *
 * The scan is a single left-to-right pass over the raw bytes. Markdown's
 * inline markers are all ASCII, so byte indexing is safe on UTF-8 input
 * (multibyte sequences never collide with the ASCII range). Full CommonMark
 * left/right-flanking emphasis rules are out of scope; a simple matched-pair
 * interpretation is used instead.
 *
 * @internal
 */
final readonly class InlineParser
{
    private const string PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    /** @var array<int, int> offset of each `[` in the whole text => offset of its `]` */
    private array $brackets;

    /** @var array<int, int> offset of each `(` in the whole text => offset of its `)` */
    private array $parens;

    private function __construct(string $text)
    {
        // Matched once up front: rescanning from every opener is quadratic.
        $this->brackets = self::matchPairs($text, '[', ']', true);
        $this->parens = self::matchPairs($text, '(', ')', false);
    }

    /**
     * @return list<InlineNode>
     */
    public static function parse(string $text): array
    {
        return (new self($text))->parseInner($text, 0, false, false, 0);
    }

    /**
     * @param int $offset where $text starts in the whole text
     * @return list<InlineNode>
     */
    private function parseInner(string $text, int $offset, bool $bold, bool $italic, int $depth): array
    {
        if($depth >= MarkdownParser::MAX_DEPTH) {
            return $text === '' ? [] : [new TextRun($text, $bold, $italic, false)];
        }

        /** @var array<string, true> $unclosed emphasis delimiters with no closer left in $text */
        $unclosed = [];

        /** @var list<InlineNode> $nodes */
        $nodes = [];
        $buffer = '';
        $length = strlen($text);
        $i = 0;

        while($i < $length) {
            $char = $text[$i];

            if($char === '\\' && $i + 1 < $length && self::isPunctuation($text[$i + 1])) {
                $buffer .= $text[$i + 1];
                $i += 2;
                continue;
            }

            if($char === '`') {
                $close = strpos($text, '`', $i + 1);
                if($close === false) {
                    $buffer .= $char;
                    $i++;
                    continue;
                }
                self::flush($nodes, $buffer, $bold, $italic);
                $content = substr($text, $i + 1, $close - $i - 1);
                $nodes[] = new TextRun($content, false, false, true);
                $i = $close + 1;
                continue;
            }

            if($char === '!' && $i + 1 < $length && $text[$i + 1] === '[') {
                $image = $this->tryParseImage($text, $offset, $i);
                if($image !== null) {
                    self::flush($nodes, $buffer, $bold, $italic);
                    $nodes[] = $image['node'];
                    $i = $image['next'];
                    continue;
                }
                $buffer .= $char;
                $i++;
                continue;
            }

            if($char === '[') {
                $link = $this->tryParseLink($text, $offset, $i, $bold, $italic, $depth);
                if($link !== null) {
                    self::flush($nodes, $buffer, $bold, $italic);
                    $nodes[] = $link['node'];
                    $i = $link['next'];
                    continue;
                }
                $buffer .= $char;
                $i++;
                continue;
            }

            if($char === '*' || $char === '_') {
                $emphasis = $this->tryParseEmphasis($text, $offset, $i, $char, $bold, $italic, $unclosed, $depth);
                if($emphasis !== null) {
                    self::flush($nodes, $buffer, $bold, $italic);
                    foreach($emphasis['nodes'] as $node) {
                        $nodes[] = $node;
                    }
                    $i = $emphasis['next'];
                    continue;
                }
            }

            $buffer .= $char;
            $i++;
        }

        self::flush($nodes, $buffer, $bold, $italic);

        return self::mergeAdjacent($nodes);
    }

    /**
     * Flushes the literal buffer into a TextRun and clears it.
     *
     * @param list<InlineNode> $nodes
     */
    private static function flush(array &$nodes, string &$buffer, bool $bold, bool $italic): void
    {
        if($buffer !== '') {
            $nodes[] = new TextRun($buffer, $bold, $italic, false);
            $buffer = '';
        }
    }

    /**
     * @return array{node: ImageSpan, next: int}|null
     */
    private function tryParseImage(string $text, int $offset, int $start): ?array
    {
        $span = $this->matchBracketParen($text, $offset, $start + 1);
        if($span === null) {
            return null;
        }

        return ['node' => new ImageSpan($span['label'], $span['target']), 'next' => $span['next']];
    }

    /**
     * @return array{node: LinkSpan, next: int}|null
     */
    private function tryParseLink(string $text, int $offset, int $start, bool $bold, bool $italic, int $depth): ?array
    {
        $span = $this->matchBracketParen($text, $offset, $start);
        if($span === null) {
            return null;
        }

        $children = $this->parseInner($span['label'], $offset + $start + 1, $bold, $italic, $depth + 1);

        return ['node' => new LinkSpan($children, $span['target']), 'next' => $span['next']];
    }

    /**
     * Matches the `[label](target)` shape starting at the `[` byte. An empty
     * target does not match, so the text stays literal.
     *
     * @return array{label: string, target: string, next: int}|null
     */
    private function matchBracketParen(string $text, int $offset, int $bracket): ?array
    {
        $length = strlen($text);
        // A match past the end of $text belongs to the enclosing text.
        $parenOpen = ($this->brackets[$offset + $bracket] ?? $offset + $length) - $offset + 1;
        if($parenOpen >= $length || $text[$parenOpen] !== '(') {
            return null;
        }

        // A target with an unbalanced `(` ends at the first `)`, and so does one that
        // would take in the following words.
        $parenClose = ($this->parens[$offset + $parenOpen] ?? $offset + $length) - $offset;
        if($parenClose >= $length || preg_match('/\s/', substr($text, $parenOpen, $parenClose - $parenOpen)) === 1) {
            $parenClose = strpos($text, ')', $parenOpen + 1);
        }
        if($parenClose === false) {
            return null;
        }

        $label = substr($text, $bracket + 1, $parenOpen - $bracket - 2);
        $target = substr($text, $parenOpen + 1, $parenClose - $parenOpen - 1);
        if(trim($target) === '') {
            return null;
        }

        return ['label' => $label, 'target' => $target, 'next' => $parenClose + 1];
    }

    /**
     * Maps the offset of every balanced $open byte to its $close, so a link
     * wrapping an image (`[![alt](img)](url)`) closes on its own bracket rather
     * than the inner image's. With $escapes, a backslash hides the next byte.
     *
     * @return array<int, int>
     */
    private static function matchPairs(string $text, string $open, string $close, bool $escapes): array
    {
        $length = strlen($text);
        $stops = $open . $close . ($escapes ? '\\' : '');
        /** @var array<int, int> $pairs */
        $pairs = [];
        /** @var list<int> $stack */
        $stack = [];
        for($i = strcspn($text, $stops); $i < $length; $i += strcspn($text, $stops, $i)) {
            if($text[$i] === '\\') {
                $i += 2;
                continue;
            }
            if($text[$i] === $open) {
                $stack[] = $i;
            } elseif($stack !== []) {
                $pairs[array_pop($stack)] = $i;
            }
            $i++;
        }

        return $pairs;
    }

    /**
     * Attempts to match an emphasis span opened with the delimiter run at $start.
     *
     * @param array<string, true> $unclosed
     * @return array{nodes: list<InlineNode>, next: int}|null
     */
    private function tryParseEmphasis(string $text, int $offset, int $start, string $marker, bool $bold, bool $italic, array &$unclosed, int $depth): ?array
    {
        $runLength = self::delimiterRunLength($text, $start, $marker);
        $delimiter = str_repeat($marker, $runLength);
        if(isset($unclosed[$delimiter])) {
            return null;
        }

        $contentStart = $start + $runLength;
        $closer = self::findCloser($text, $contentStart, $delimiter);
        if($closer === null) {
            $unclosed[$delimiter] = true;
            return null;
        }

        $inner = substr($text, $contentStart, $closer - $contentStart);
        if($inner === '') {
            return null;
        }

        [$nextBold, $nextItalic] = self::toggle($runLength, $bold, $italic);
        $nodes = $this->parseInner($inner, $offset + $contentStart, $nextBold, $nextItalic, $depth + 1);

        return ['nodes' => $nodes, 'next' => $closer + $runLength];
    }

    /**
     * Counts how many of the same marker char (capped at 3) start at $start.
     */
    private static function delimiterRunLength(string $text, int $start, string $marker): int
    {
        $length = strlen($text);
        $run = 0;
        while($start + $run < $length && $run < 3 && $text[$start + $run] === $marker) {
            $run++;
        }

        return $run;
    }

    /**
     * Finds the matching closing delimiter run for an opener.
     */
    private static function findCloser(string $text, int $from, string $delimiter): ?int
    {
        $length = strlen($text);
        $delimLength = strlen($delimiter);
        $marker = $delimiter[0];

        for($i = $from; $i + $delimLength <= $length; $i++) {
            if($text[$i] === '\\' && $i + 1 < $length) {
                $i++;
                continue;
            }
            if(substr($text, $i, $delimLength) !== $delimiter) {
                continue;
            }
            // Reject a longer run so the requested width matches exactly.
            $before = $i > $from ? $text[$i - 1] : '';
            $after = $i + $delimLength < $length ? $text[$i + $delimLength] : '';
            if($before === $marker || $after === $marker) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * Applies the delimiter width to the inherited emphasis state.
     *
     * @return array{0: bool, 1: bool}
     */
    private static function toggle(int $runLength, bool $bold, bool $italic): array
    {
        if($runLength >= 3) {
            return [!$bold, !$italic];
        }
        if($runLength === 2) {
            return [!$bold, $italic];
        }

        return [$bold, !$italic];
    }

    private static function isPunctuation(string $char): bool
    {
        return strpos(self::PUNCTUATION, $char) !== false;
    }

    /**
     * Merges neighbouring TextRuns sharing identical flags into single runs.
     *
     * @param list<InlineNode> $nodes
     * @return list<InlineNode>
     */
    private static function mergeAdjacent(array $nodes): array
    {
        /** @var list<InlineNode> $merged */
        $merged = [];
        foreach($nodes as $node) {
            $last = $merged === [] ? null : $merged[count($merged) - 1];
            if($node instanceof TextRun && $last instanceof TextRun
                && $last->bold === $node->bold && $last->italic === $node->italic && $last->code === $node->code) {
                $merged[count($merged) - 1] = new TextRun($last->text . $node->text, $last->bold, $last->italic, $last->code);
                continue;
            }
            $merged[] = $node;
        }

        return $merged;
    }
}
