<?php

declare(strict_types=1);

/**
 * Multilingual phrase sheet with one large embedded TrueType font - end-to-end example.
 *
 * Demonstrates:
 *   - one font (FreeSerif, more than 6,000 glyphs) covering Latin with
 *     diacritics, Greek, Cyrillic and typographic symbols,
 *   - a table whose cells mix several scripts.
 *
 * The page uses a few hundred of those glyphs; the embedded subset only
 * carries what is drawn.
 *
 * Run it with:  php examples/example-multilingual.php
 */

require __DIR__ . '/../vendor/autoload.php';

use DragonOfMercy\PhpPdf\Color;
use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\PageMargins;
use DragonOfMercy\PhpPdf\Table\Column;
use DragonOfMercy\PhpPdf\Table\TableBorders;
use DragonOfMercy\PhpPdf\Table\TableStyle;

$fonts = __DIR__ . '/../tests/Golden/assets/fonts';

$doc = new Document(); // millimetres
$doc->metadata()->title('Multilingual phrase sheet')->author('Lorem Ipsum Translations');
$doc->registerFontFamily('serif', regular: $fonts . '/FreeSerif.ttf');
$serif = Font::custom('serif');
$doc->setDefaultFont($serif, 11);
$doc->setMargins(new PageMargins(top: 20.0, right: 20.0, bottom: 20.0, left: 20.0));
$doc->setAutoPageBreak(true);

$page = $doc->addPage();
$page->setFont($serif, 20);
$page->text(20, 28, 'Multilingual phrase sheet');
$page->setFont($serif, 11);
$page->setXY(20, 36);

$page->table(
    [
        Column::of('lang', 'Language')->width(32),
        Column::of('phrase', 'Lorem ipsum, translated')->fill(),
    ],
    [
        ['lang' => 'English', 'phrase' => 'The quick brown fox jumps over the lazy dog.'],
        ['lang' => 'French', 'phrase' => 'Portez ce vieux whisky au juge blond qui fume. Œuvre, garçon, à côté.'],
        ['lang' => 'German', 'phrase' => 'Zwölf Boxkämpfer jagen Viktor quer über den großen Sylter Deich.'],
        ['lang' => 'Polish', 'phrase' => 'Pchnąć w tę łódź jeża lub ośm skrzyń fig.'],
        ['lang' => 'Czech', 'phrase' => 'Příliš žluťoučký kůň úpěl ďábelské ódy.'],
        ['lang' => 'Icelandic', 'phrase' => 'Kæmi ný öxi hér, ykist þjófum nú bæði víl og ádrepa.'],
        ['lang' => 'Turkish', 'phrase' => 'Pijamalı hasta yağız şoföre çabucak güvendi.'],
        ['lang' => 'Vietnamese', 'phrase' => 'Tiếng Việt có dấu: ắ ằ ẳ ẵ ặ ấ ầ ẩ ẫ ậ ế ề ể ễ ệ.'],
        ['lang' => 'Greek', 'phrase' => 'Ξεσκεπάζω την ψυχοφθόρα βδελυγμία.'],
        ['lang' => 'Russian', 'phrase' => 'Съешь же ещё этих мягких французских булок, да выпей чаю.'],
        ['lang' => 'Ukrainian', 'phrase' => 'Чуєш їх, доцю, га? Кумедна ж ти, прощайся без ґольфів!'],
        ['lang' => 'Bulgarian', 'phrase' => 'Жълтата дюля беше щастлива, че пухът, който цъфна, замръзна като гьон.'],
        ['lang' => 'Symbols', 'phrase' => '€ £ ¥ § ¶ † ‡ • … ‰ ← → ↑ ↓ ∑ ∏ √ ∞ ≈ ≠ ≤ ≥ ½ ¼ ¾ © ® ™'],
    ],
    x: 20,
    width: 170,
    style: new TableStyle(borders: TableBorders::HORIZONTAL, headerFill: Color::gray(235)),
);

$page = $doc->getCurrentPage();
$page->setXY(20, $page->getY() + 8);
$page->markdown(<<<'MD'
    Lorem ipsum dolor sit amet, consectetur adipiscing elit. Ut enim ad minim
    veniam, quis nostrud exercitation ullamco laboris nisi ut aliquip ex ea
    commodo consequat. *Λορεμ ιπσυμ δολορ σιτ αμετ* — *Лорем ипсум долор сит амет.*
    MD, width: 170.0);

$path = __DIR__ . '/example-multilingual.pdf';
$doc->save($path);

echo "Wrote {$path}\n";
