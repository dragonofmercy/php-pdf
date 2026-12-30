<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Document;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\Form\SignatureField;
use DragonOfMercy\PhpPdf\Outline\Destination;
use DragonOfMercy\PhpPdf\Reader\DictReader;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Reader\ReadStream;
use DragonOfMercy\PhpPdf\Signature\SigningCertificate;
use DragonOfMercy\PhpPdf\Tests\Golden\PdfA3bTest;
use DragonOfMercy\PhpPdf\Tests\Golden\TaggingGoldenTest;
use DragonOfMercy\PhpPdf\Tests\Support\Qpdf;
use DragonOfMercy\PhpPdf\Tests\Support\TestCertificate;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Objects written after the bookmarks must be numbered right behind them, or the file is damaged. */
final class BookmarkCombinationsTest extends TestCase
{
    /** @param callable(): Document $build */
    #[DataProvider('combinations')]
    public function testEverythingResolves(callable $build, ?string $attachment, string $path): void
    {
        $doc = $build();
        $doc->outline()->add('Chapter', Destination::page(0))->add('Section', Destination::page(0));
        $password = null;
        if ($path === 'encrypted') {
            $password = 'user';
            $doc->encryption()->userPassword($password)->ownerPassword('owner');
        } elseif ($path !== 'plain') {
            if (!function_exists('openssl_cms_sign')) {
                self::markTestSkipped('openssl unavailable');
            }
            $gen = TestCertificate::generate();
            $certificate = SigningCertificate::fromPkcs12Bytes($gen['p12'], $gen['password']);
            if ($path === 'signed') {
                $doc->addPage()->field(SignatureField::invisible('sig'));
                $doc->sign($certificate, 'sig');
            } else {
                $doc->addSignature($certificate);
            }
        }
        $bytes = $doc->output();
        $reader = PdfReader::fromBytes($bytes, $password);
        $catalog = $reader->catalog();

        self::assertSame($path === 'signed' ? 2 : 1, $reader->pageCount());
        $chapter = self::dictionary($reader, self::dictionary($reader, $catalog, 'Outlines'), 'First');
        self::assertSame('Chapter', DictReader::decodeText($chapter->get(Name::of('Title'))));
        $section = self::dictionary($reader, $chapter, 'First');
        self::assertSame('Section', DictReader::decodeText($section->get(Name::of('Title'))));

        if ($attachment !== null) {
            $filespecRef = DictReader::array($catalog, 'AF', $reader->resolve(...))?->elements()[0] ?? self::fail('No /AF entry');
            $filespec = $reader->resolve($filespecRef);
            self::assertInstanceOf(Dictionary::class, $filespec);
            $stream = $reader->resolve(self::dictionary($reader, $filespec, 'EF')->get(Name::of('F')) ?? self::fail('No /F in /EF'));
            self::assertInstanceOf(ReadStream::class, $stream);
            self::assertStringContainsString($attachment, $reader->decodeStream($stream));
        } else {
            $root = self::dictionary($reader, $catalog, 'StructTreeRoot');
            self::assertSame('StructTreeRoot', DictReader::name($root, 'Type'));
        }
        // Reading back repairs small xref errors, so check the raw offsets of the first revision too.
        self::assertXrefOffsetsMatch($bytes);

        $file = (string) tempnam(sys_get_temp_dir(), 'bookmark');
        try {
            file_put_contents($file, $bytes);
            Qpdf::assertCheck($file, $password);
        } finally {
            @unlink($file);
        }
    }

    /** @return iterable<string, array{callable(): Document, ?string, string}> */
    public static function combinations(): iterable
    {
        $attached = static function (): Document {
            $doc = new Document();
            $doc->addPage();
            return $doc->attachFile('HELLO', 'a.txt', mime: 'text/plain');
        };
        $attachedWithMetadata = static function () use ($attached): Document {
            $doc = $attached();
            $doc->metadata()->title('Report');
            return $doc;
        };
        $tagged = static function (): Document {
            $doc = new Document();
            $doc->enableTagging('en-US');
            $doc->addPage()->setFont(Font::helvetica(), 12)->cell(w: 80, h: 10, text: 'A tagged paragraph.');
            return $doc;
        };

        foreach (['plain', 'encrypted', 'signed', 'appended signature'] as $path) {
            yield "attachment, {$path}" => [$attached, 'HELLO', $path];
            yield "attachment and metadata, {$path}" => [$attachedWithMetadata, 'HELLO', $path];
            yield "tagging, {$path}" => [$tagged, null, $path];
            yield "PDF/UA, {$path}" => [TaggingGoldenTest::buildUaDocument(...), null, $path];
        }
        // PDF/A allows neither encryption nor, in this library, appended signatures.
        yield 'PDF/A-3b, plain' => [PdfA3bTest::buildDocument(...), '42.00', 'plain'];
        yield 'PDF/A-3b, signed' => [PdfA3bTest::buildDocument(...), '42.00', 'signed'];
    }

    private static function dictionary(PdfReader $reader, Dictionary $dict, string $key): Dictionary
    {
        return DictReader::dictionary($dict, $key, $reader->resolve(...)) ?? self::fail("No /{$key} dictionary");
    }

    private static function assertXrefOffsetsMatch(string $bytes): void
    {
        self::assertSame(1, preg_match('~\nxref\n0 \d+\n((?:\d{10} \d{5} [nf] ?\r?\n)+)~', $bytes, $table));
        $entries = array_filter(explode("\n", $table[1] ?? ''));
        foreach (array_slice($entries, 1, preserve_keys: true) as $number => $entry) {
            self::assertStringStartsWith("{$number} 0 obj", substr($bytes, (int) $entry, 20));
        }
    }
}
