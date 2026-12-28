<?php

declare(strict_types=1);

/**
 * Archival report (PDF/A-2b) with embedded TrueType fonts - end-to-end example.
 *
 * Demonstrates:
 *   - PDF/A-2b, which requires every font to be embedded,
 *   - two embedded families (FreeSans for text, FreeSerif for quotations),
 *   - several pages of flowing Markdown with a page-numbered footer.
 *
 * Archival documents are typically stored for years, so the size of the
 * embedded font subsets adds up quickly.
 *
 * Run it with:  php examples/example-pdfa-archive.php
 */

require __DIR__ . '/../vendor/autoload.php';

use DragonOfMercy\PhpPdf\Color;
use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\Page;
use DragonOfMercy\PhpPdf\PageMargins;
use DragonOfMercy\PhpPdf\PdfA\PdfALevel;

$fonts = __DIR__ . '/../tests/Golden/assets/fonts';

$doc = new Document(); // millimetres
$doc->metadata()->title('Annual Archive Report 2026')->author('Lorem Ipsum Foundation');
$doc->enablePdfA(PdfALevel::A2B);

$doc->registerFontFamily('sans', regular: $fonts . '/FreeSans.ttf', bold: $fonts . '/FreeSansBold.ttf');
$doc->registerFontFamily('serif', regular: $fonts . '/FreeSerif.ttf');
$sans = Font::custom('sans');
$serif = Font::custom('serif');
$doc->setDefaultFont($sans, 10.5);
$doc->setMargins(new PageMargins(top: 25.0, right: 20.0, bottom: 25.0, left: 20.0));
$doc->setAutoPageBreak(true);

$doc->setFooter(static function (Page $p, int $n, int $total) use ($sans): void {
    $p->setFont($sans, 8);
    $p->setFillColor(Color::gray(120));
    $p->text(20, 286, 'Lorem Ipsum Foundation - Annual Archive Report 2026');
    $label = "Page {$n} of {$total}";
    $p->text(190 - $p->stringWidth($label), 286, $label);
});

$lorem = <<<'MD'
    Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod
    tempor incididunt ut labore et dolore magna aliqua. Ut enim ad minim veniam,
    quis nostrud exercitation ullamco laboris nisi ut aliquip ex ea commodo
    consequat. Duis aute irure dolor in reprehenderit in voluptate velit esse
    cillum dolore eu fugiat nulla pariatur.

    - Sed ut perspiciatis unde omnis iste natus error sit voluptatem.
    - Nemo enim ipsam voluptatem quia voluptas sit aspernatur aut odit.
    - Neque porro quisquam est, qui dolorem ipsum quia dolor sit amet.

    At vero eos et accusamus et iusto odio dignissimos ducimus qui blanditiis
    praesentium voluptatum deleniti atque corrupti quos dolores et quas
    molestias excepturi sint occaecati cupiditate non provident.
    MD;

$quote = 'Nam libero tempore, cum soluta nobis est eligendi optio cumque nihil impedit '
    . 'quo minus id quod maxime placeat facere possimus, omnis voluptas assumenda est.';

$page = $doc->addPage();
foreach (['Mission', 'Programmes', 'Finances', 'Governance', 'Outlook'] as $i => $chapter) {
    $page = $doc->getCurrentPage();
    $page->markdown('# ' . ($i + 1) . '. ' . $chapter . "\n\n" . $lorem, width: 170.0);

    // A quotation set in the serif family.
    $page = $doc->getCurrentPage();
    $page->setFont($serif, 12);
    $page->cell(30, null, 150, null, '"' . $quote . '"', padding: 0);
    $page = $doc->getCurrentPage();
    $page->setFont($sans, 10.5);
    $page->setXY(20, $page->getY() + 8);
}

$path = __DIR__ . '/example-pdfa-archive.pdf';
$doc->save($path);

echo "Wrote {$path}\n";
