<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Markdown;

use DragonOfMercy\PhpPdf\Markdown\InlineParser;
use DragonOfMercy\PhpPdf\Markdown\Node\{TextRun, LinkSpan, ImageSpan};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InlineParserTest extends TestCase
{
    public function testPlainText(): void
    {
        $n = InlineParser::parse('hello world');
        self::assertCount(1, $n);
        $run = $n[0];
        self::assertInstanceOf(TextRun::class, $run);
        self::assertSame('hello world', $run->text);
        self::assertFalse($run->bold);
    }

    public function testBoldItalicCode(): void
    {
        $n = InlineParser::parse('a **b** c *d* `e`');
        $plain = $n[0];
        $bold = $n[1];
        $italic = $n[3];
        $code = $n[5];
        self::assertInstanceOf(TextRun::class, $plain);
        self::assertInstanceOf(TextRun::class, $bold);
        self::assertInstanceOf(TextRun::class, $italic);
        self::assertInstanceOf(TextRun::class, $code);
        self::assertSame('a ', $plain->text);
        self::assertTrue($bold->bold);
        self::assertSame('b', $bold->text);
        self::assertTrue($italic->italic);
        self::assertSame('d', $italic->text);
        self::assertTrue($code->code);
        self::assertSame('e', $code->text);
    }

    public function testBoldItalicCombined(): void
    {
        $n = InlineParser::parse('***x***');
        self::assertCount(1, $n);
        $run = $n[0];
        self::assertInstanceOf(TextRun::class, $run);
        self::assertTrue($run->bold);
        self::assertTrue($run->italic);
        self::assertSame('x', $run->text);
    }

    public function testLink(): void
    {
        $n = InlineParser::parse('see [the site](https://x.test) now');
        $link = $n[1];
        self::assertInstanceOf(LinkSpan::class, $link);
        self::assertSame('https://x.test', $link->url);
        $label = $link->children[0];
        self::assertInstanceOf(TextRun::class, $label);
        self::assertSame('the site', $label->text);
    }

    public function testImage(): void
    {
        $n = InlineParser::parse('![logo](logo.png)');
        $image = $n[0];
        self::assertInstanceOf(ImageSpan::class, $image);
        self::assertSame('logo', $image->alt);
        self::assertSame('logo.png', $image->src);
    }

    public function testImageWrappedInLink(): void
    {
        $n = InlineParser::parse('[![alt](img)](url)');
        self::assertCount(1, $n);
        $link = $n[0];
        self::assertInstanceOf(LinkSpan::class, $link);
        self::assertSame('url', $link->url);
        self::assertCount(1, $link->children);
        $image = $link->children[0];
        self::assertInstanceOf(ImageSpan::class, $image);
        self::assertSame('alt', $image->alt);
        self::assertSame('img', $image->src);
    }

    public function testLinkWithBracketedLabel(): void
    {
        $n = InlineParser::parse('[a [b] c](url)');
        self::assertCount(1, $n);
        $link = $n[0];
        self::assertInstanceOf(LinkSpan::class, $link);
        self::assertSame('url', $link->url);
        $label = $link->children[0];
        self::assertInstanceOf(TextRun::class, $label);
        self::assertSame('a [b] c', $label->text);
    }

    public function testBackslashEscapeKeepsLiteralAsterisk(): void
    {
        $n = InlineParser::parse('a \\* b');
        self::assertCount(1, $n);
        $run = $n[0];
        self::assertInstanceOf(TextRun::class, $run);
        self::assertSame('a * b', $run->text);
    }

    public function testCodeSpanIsLiteral(): void
    {
        $n = InlineParser::parse('`**not bold**`');
        self::assertCount(1, $n);
        $run = $n[0];
        self::assertInstanceOf(TextRun::class, $run);
        self::assertTrue($run->code);
        self::assertSame('**not bold**', $run->text);
    }

    #[DataProvider('repeatedOpeners')]
    public function testRepeatedOpenersParseInLinearTime(string $text): void
    {
        $start = hrtime(true);
        $nodes = InlineParser::parse($text);
        // Under 0.2 s when linear, tens of seconds when every opener rescans the text.
        self::assertLessThan(3.0, (hrtime(true) - $start) / 1e9);
        self::assertEquals([new TextRun($text, false, false, false)], $nodes);
    }

    /** @return iterable<string, array{string}> */
    public static function repeatedOpeners(): iterable
    {
        yield 'images' => [str_repeat('![', 20000)];
        yield 'links' => [str_repeat('[', 20000)];
        yield 'emphasis' => [str_repeat('**** ', 20000)];
    }

    public function testNestedLinkLabelsBeyondTheLimitStayPlainText(): void
    {
        $nodes = InlineParser::parse(str_repeat('[', 1000) . 'x' . str_repeat('](u)', 1000));
        for($depth = 0; $depth < 32; $depth++) {
            self::assertCount(1, $nodes);
            self::assertInstanceOf(LinkSpan::class, $nodes[0]);
            $nodes = $nodes[0]->children;
        }
        self::assertEquals([new TextRun(str_repeat('[', 968) . 'x' . str_repeat('](u)', 968), false, false, false)], $nodes);
    }

    public function testLinkTargetKeepsBalancedParentheses(): void
    {
        $nodes = InlineParser::parse('([wiki](https://en.wikipedia.org/wiki/PHP_(language)))');
        self::assertCount(3, $nodes);
        self::assertInstanceOf(LinkSpan::class, $nodes[1]);
        self::assertSame('https://en.wikipedia.org/wiki/PHP_(language)', $nodes[1]->url);
        self::assertEquals(new TextRun(')', false, false, false), $nodes[2]);
    }

    public function testUnbalancedParenthesisEndsTheTargetAtTheFirstClose(): void
    {
        $nodes = InlineParser::parse('*[a](b(c)* d)');
        self::assertInstanceOf(LinkSpan::class, $nodes[0]);
        self::assertSame('b(c', $nodes[0]->url);
    }

    public function testBalancedParenthesesDoNotSwallowTheFollowingText(): void
    {
        $nodes = InlineParser::parse('[a](x(y) see [b](z).)');
        $links = array_values(array_filter($nodes, static fn (object $node): bool => $node instanceof LinkSpan));
        self::assertSame(['x(y', 'z'], array_map(static fn (LinkSpan $link): string => $link->url, $links));
    }

    public function testEmptyTargetStaysLiteral(): void
    {
        self::assertEquals([new TextRun('[a]() ![b]()', false, false, false)], InlineParser::parse('[a]() ![b]()'));
    }
}
