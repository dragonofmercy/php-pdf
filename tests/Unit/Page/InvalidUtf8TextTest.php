<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Page;

use Closure;
use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\Page;
use DragonOfMercy\PhpPdf\Table\Column;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvalidUtf8TextTest extends TestCase
{
    private const string LATIN1 = "caf\xE9 au lait";

    /** @return iterable<string, array{Closure(Page): mixed}> */
    public static function entryPoints(): iterable
    {
        yield 'cell' => [static fn (Page $p): mixed => $p->cell(x: 10.0, y: 10.0, w: 50.0, text: self::LATIN1)];
        yield 'markdown cell' => [static fn (Page $p): mixed => $p->cell(x: 10.0, y: 10.0, w: 50.0, text: self::LATIN1, markdown: true)];
        yield 'markdown' => [static fn (Page $p): mixed => $p->markdown(self::LATIN1, x: 10.0, y: 10.0)];
        yield 'markdown mixing RTL' => [static fn (Page $p): mixed => $p->markdown(self::LATIN1 . " \u{05D0}", x: 10.0, y: 10.0)];
        yield 'table row' => [static fn (Page $p): mixed => $p->table([Column::of('a')], [['a' => self::LATIN1]], x: 10.0, y: 10.0)];
        yield 'table header' => [static fn (Page $p): mixed => $p->table([Column::of('a', self::LATIN1)], [['a' => 'ok']], x: 10.0, y: 10.0)];
    }

    /** @param Closure(Page): mixed $draw */
    #[DataProvider('entryPoints')]
    public function testInvalidUtf8Throws(Closure $draw): void
    {
        $page = (new Document())->addPage();
        $page->setFont(Font::helvetica(), 12.0);

        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('Text is not valid UTF-8, got "caf? au lait');
        $draw($page);
    }
}
