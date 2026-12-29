<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Markdown;

use DragonOfMercy\PhpPdf\Markdown\{MarkdownParser, MarkdownStyle, BoxRenderer, BreakMode};
use DragonOfMercy\PhpPdf\{Color, Document, Unit, Font};
use PHPUnit\Framework\TestCase;

final class BoxRendererTest extends TestCase
{
    public function testRendersHeadingAndParagraphReturningHeight(): void
    {
        $doc = new Document(Unit::PT);
        $page = $doc->addPage();
        $page->setFont(Font::helvetica(), 11.0);
        $ast = MarkdownParser::parse("# Title\n\nBody **bold** text.");
        $height = (new BoxRenderer())->render($ast, MarkdownStyle::default(), 20.0, 20.0, 200.0, $page, BreakMode::ATOMIC);
        self::assertGreaterThan(0.0, $height);
        $stream = $page->contentStream()->bytes();
        self::assertStringContainsString('Tf', $stream); // a font was set / text emitted
    }

    public function testDeterministicAcrossTwoRenders(): void
    {
        $build = static function (): string {
            $doc = new Document(Unit::PT);
            $page = $doc->addPage();
            $page->setFont(Font::helvetica(), 11.0);
            $ast = MarkdownParser::parse("# H\n\n- one\n- two\n\n> quote\n\n```\ncode\n```");
            (new BoxRenderer())->render($ast, MarkdownStyle::default(), 20.0, 20.0, 200.0, $page, BreakMode::ATOMIC);
            return $page->contentStream()->bytes();
        };
        self::assertSame($build(), $build());
    }

    public function testTextColorAppliesToEveryBlockAndHeadingColorOverridesIt(): void
    {
        $markdown = "# H\n\nbody\n\n- item\n\n---\n\n```\ncode\n```";
        $style = MarkdownStyle::default()->withCodeBackground(null)->withTextColor(Color::rgb(255, 0, 0));

        [, $stream] = self::render($markdown, $style);
        self::assertStringNotContainsString("0 0 0 rg\n", $stream);
        self::assertStringContainsString("1 0 0 rg\n", $stream);
        self::assertStringContainsString("1 0 0 RG\n", $stream);
        self::assertStringNotContainsString("0 1 0 rg\n", $stream);

        [, $stream] = self::render($markdown, $style->withHeadingColor(Color::rgb(0, 255, 0)));
        self::assertSame(1, substr_count($stream, "0 1 0 rg\n"));
        self::assertStringContainsString("1 0 0 rg\n", $stream);
    }

    public function testLineHeightScalesWrappedTextAndCodeBlocks(): void
    {
        $style = MarkdownStyle::default()->withParagraphSpacing(0.0)->withCodeBlockPadding(0.0);
        foreach (['one' => 12.0, "```\na\n```" => 12.0, "```\na\n\n```" => 24.0] as $markdown => $expected) {
            [$default] = self::render($markdown, $style);
            [$double] = self::render($markdown, $style->withLineHeight(2.4));
            self::assertEqualsWithDelta($expected, $default, 1e-6);
            self::assertEqualsWithDelta(2 * $default, $double, 1e-6);
        }
    }

    public function testBulletGlyphsFollowTheNestingDepth(): void
    {
        [, $stream] = self::render("- a\n  - b\n    - c", MarkdownStyle::default()->withBulletGlyphs(['x', 'y']));

        preg_match_all('/\(([xy])\) Tj/', $stream, $m);
        self::assertSame(['x', 'y', 'x'], $m[1]);
    }

    /**
     * @return array{float, string} consumed height and content stream
     */
    private static function render(string $markdown, MarkdownStyle $style): array
    {
        $page = (new Document(Unit::PT))->addPage();
        $page->setFont(Font::helvetica(), 10.0);
        $height = (new BoxRenderer())->render(MarkdownParser::parse($markdown), $style, 20.0, 20.0, 200.0, $page, BreakMode::ATOMIC);
        return [$height, $page->contentStream()->bytes()];
    }
}
