<?php

declare(strict_types=1);

/**
 * Business letter with an embedded TrueType font - end-to-end example.
 *
 * Demonstrates:
 *   - registering a TrueType family (regular + bold) and making it the default,
 *   - a letterhead and a page-numbered footer drawn with the embedded font,
 *   - flowing Markdown and a table, all set in the same family.
 *
 * Only the glyphs the letter uses are embedded, so the file stays small even
 * though FreeSans covers several thousand glyphs.
 *
 * Run it with:  php examples/example-embedded-font.php
 */

require __DIR__ . '/../vendor/autoload.php';

use DragonOfMercy\PhpPdf\Color;
use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\Page;
use DragonOfMercy\PhpPdf\PageMargins;
use DragonOfMercy\PhpPdf\Table\Column;
use DragonOfMercy\PhpPdf\Table\TableBorders;
use DragonOfMercy\PhpPdf\Table\TableStyle;
use DragonOfMercy\PhpPdf\TextAlign;

$fonts = __DIR__ . '/../tests/Golden/assets/fonts';

$doc = new Document(); // millimetres
$doc->metadata()->title('Order confirmation 2026-0815')->author('Lorem Ipsum Ltd.');
$doc->registerFontFamily('sans', regular: $fonts . '/FreeSans.ttf', bold: $fonts . '/FreeSansBold.ttf');
$sans = Font::custom('sans');
$doc->setDefaultFont($sans, 10.5);
$doc->setMargins(new PageMargins(top: 45.0, right: 20.0, bottom: 25.0, left: 25.0));
$doc->setAutoPageBreak(true);

$doc->setHeader(static function (Page $p) use ($sans): void {
    $p->setFont($sans->bold(), 16);
    $p->setFillColor(Color::rgb(30, 64, 120));
    $p->text(25, 20, 'Lorem Ipsum Ltd.');
    $p->setFont($sans, 8.5);
    $p->setFillColor(Color::gray(100));
    foreach (['12 Dolor Street', 'Amet City, AC 10001', 'hello@lorem-ipsum.example'] as $i => $line) {
        $p->text(190 - $p->stringWidth($line), 14 + $i * 4, $line);
    }
    $p->setStrokeColor(Color::gray(200))->setLineWidth(0.3);
    $p->line(25, 30, 190, 30)->stroke();
});

$doc->setFooter(static function (Page $p, int $n, int $total) use ($sans): void {
    $p->setFont($sans, 8);
    $p->setFillColor(Color::gray(120));
    $p->text(25, 286, 'Lorem Ipsum Ltd. - Registered in Amet City - VAT ID LI 123 456 789');
    $label = "Page {$n} of {$total}";
    $p->text(190 - $p->stringWidth($label), 286, $label);
});

$page = $doc->addPage();

$page->markdown(<<<'MD'
    # Order confirmation

    Dear Ms. Sit Amet,

    thank you for your order of **14 March 2026**. Lorem ipsum dolor sit amet,
    consectetur adipiscing elit, sed do eiusmod tempor incididunt ut labore et
    dolore magna aliqua. Ut enim ad minim veniam, quis nostrud exercitation
    ullamco laboris nisi ut aliquip ex ea commodo consequat.

    We have reserved the following items for you:
    MD, width: 165.0);

$page = $doc->getCurrentPage();
$page->setXY(25, $page->getY() + 2);
$page->table(
    [
        Column::of('item', 'Item')->fill(),
        Column::of('qty', 'Qty')->width(18)->align(TextAlign::RIGHT),
        Column::of('price', 'Unit price')->width(30)->align(TextAlign::RIGHT),
        Column::of('total', 'Total')->width(30)->align(TextAlign::RIGHT),
    ],
    [
        ['item' => 'Consectetur adapter, matte black', 'qty' => '2', 'price' => '49.00 EUR', 'total' => '98.00 EUR'],
        ['item' => 'Adipiscing cable (2 m)', 'qty' => '4', 'price' => '12.50 EUR', 'total' => '50.00 EUR'],
        ['item' => 'Tempor mounting kit', 'qty' => '1', 'price' => '129.00 EUR', 'total' => '129.00 EUR'],
        ['item' => 'Shipping & handling', 'qty' => '1', 'price' => '9.90 EUR', 'total' => '9.90 EUR'],
    ],
    x: 25,
    width: 165,
    style: new TableStyle(borders: TableBorders::HORIZONTAL, headerFill: Color::gray(235)),
);

$page = $doc->getCurrentPage();
$page->setXY(25, $page->getY() + 6);
$page->markdown(<<<'MD'
    **Total: 286.90 EUR** (incl. 19 % VAT)

    Duis aute irure dolor in reprehenderit in voluptate velit esse cillum dolore
    eu fugiat nulla pariatur. Excepteur sint occaecat cupidatat non proident,
    sunt in culpa qui officia deserunt mollit anim id est laborum.

    Kind regards,

    Lorem Ipsum Ltd.
    MD, width: 165.0);

$path = __DIR__ . '/example-embedded-font.pdf';
$doc->save($path);

echo "Wrote {$path}\n";
