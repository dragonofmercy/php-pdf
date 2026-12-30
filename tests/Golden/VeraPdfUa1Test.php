<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Golden;

use DragonOfMercy\PhpPdf\Outline\Destination;
use DragonOfMercy\PhpPdf\Tests\Support\VeraPdf;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Acceptance gate for Tagged PDF Phase 2: the shared UA document built by
 * TaggingGoldenTest::buildUaDocument() must validate as PDF/UA-1 compliant
 * under the veraPDF CLI oracle. Auto-skips when the oracle is absent.
 *
 * Tagged `conformance` (excluded from the default `composer test` / `composer
 * check`, run via `composer check:full` / `composer test:conformance`): each
 * case spawns a JVM and only runs where the oracle is installed.
 */
#[Group('conformance')]
final class VeraPdfUa1Test extends TestCase
{
    public function testUaDocumentIsPdfUa1Compliant(): void
    {
        VeraPdf::assertCompliant('ua1', TaggingGoldenTest::buildUaDocument()->output());
    }

    public function testUaDocumentWithBookmarkIsPdfUa1Compliant(): void
    {
        $doc = TaggingGoldenTest::buildUaDocument();
        $doc->outline()->add('Accessible heading', Destination::page(0));

        VeraPdf::assertCompliant('ua1', $doc->output());
    }

    public function testUaLinksDocumentIsPdfUa1Compliant(): void
    {
        VeraPdf::assertCompliant('ua1', TaggingGoldenTest::buildUaLinksDocument()->output());
    }

    public function testUaMarkdownLinksDocumentIsPdfUa1Compliant(): void
    {
        VeraPdf::assertCompliant('ua1', TaggingGoldenTest::buildUaMarkdownLinks()->output());
    }

    public function testUaImageLinksDocumentIsPdfUa1Compliant(): void
    {
        VeraPdf::assertCompliant('ua1', TaggingGoldenTest::buildUaImageLinks()->output());
    }

    public function testPdfA2aUaDocumentIsPdfUa1Compliant(): void
    {
        VeraPdf::assertCompliant('ua1', PdfA2aUaTest::buildDocument()->output());
    }
}
