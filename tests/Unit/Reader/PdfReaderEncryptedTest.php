<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Reader;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Encryption\PasswordHash;
use DragonOfMercy\PhpPdf\Exception\PdfException;
use DragonOfMercy\PhpPdf\Reader\PdfReader;
use DragonOfMercy\PhpPdf\Writer\Object\Dictionary;
use DragonOfMercy\PhpPdf\Writer\Object\HexString;
use DragonOfMercy\PhpPdf\Writer\Object\Name;
use DragonOfMercy\PhpPdf\Writer\Object\PdfObject;
use DragonOfMercy\PhpPdf\Writer\Object\PdfString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end coverage for the reader's transparent decryption: build an
 * encrypted document with the library's own AES-256 writer, then read it back
 * and assert the plaintext surfaces. No external tool is involved - the library
 * is both producer and consumer.
 */
final class PdfReaderEncryptedTest extends TestCase
{
    public function testReadsBackOwnAes256EncryptedDocument(): void
    {
        $doc = new Document();
        $doc->metadata()->title('Secret marker');
        $doc->addPage();
        $doc->encryption()
            ->userPassword('')
            ->ownerPassword('owner-secret');
        $bytes = $doc->output();

        $reader = PdfReader::fromBytes($bytes); // empty user password
        self::assertTrue($reader->isEncrypted());

        $title = self::resolveTitle($reader);
        self::assertStringContainsString('Secret marker', $title);
    }

    /** @param list<int> $wrongSalts */
    #[DataProvider('legacyHashFiles')]
    public function testReadsFilesWrittenWithTheLegacyPasswordHash(array $wrongSalts, string $password): void
    {
        $bytes = self::withLegacyPasswordHash('user', 'owner', $wrongSalts);

        self::assertSame('Legacy marker', self::resolveTitle(PdfReader::fromBytes($bytes, $password)));

        $this->expectExceptionObject(new PdfException('incorrect password'));
        PdfReader::fromBytes($bytes, 'wrong');
    }

    /** @return iterable<string, array{list<int>, string}> which of the two salts give a wrong hash */
    public static function legacyHashFiles(): iterable
    {
        foreach (['user', 'owner'] as $password) {
            yield "{$password}, wrong check" => [[0], $password];
            yield "{$password}, wrong key" => [[1], $password];
            yield "{$password}, both wrong" => [[0, 1], $password];
        }
    }

    /**
     * An encrypted document whose password entries are computed as php-pdf did up
     * to 1.15, with salts for which that hash is wrong.
     *
     * @param list<int> $wrongSalts 0 for the validation salt, 1 for the key salt
     */
    private static function withLegacyPasswordHash(string $user, string $owner, array $wrongSalts): string
    {
        $doc = new Document();
        $doc->metadata()->title('Legacy marker');
        $doc->addPage();
        $doc->encryption()->userPassword($user)->ownerPassword($owner);
        $bytes = $doc->output();

        $entry = static function (string $key) use ($bytes): string {
            self::assertSame(1, preg_match("~/{$key} <([0-9A-Fa-f]+)>~", $bytes, $match));
            return (string) hex2bin($match[1] ?? '');
        };
        $hash = new PasswordHash();
        $cbc = [OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\x00", 16)];
        $userKey = $hash->hash($user, substr($entry('U'), 40, 8), '');
        $fileKey = (string) openssl_decrypt($entry('UE'), 'aes-256-cbc', $userKey, ...$cbc);

        $replace = [];
        $udk = '';
        foreach ([['U', 'UE', $user], ['O', 'OE', $owner]] as [$check, $wrapped, $password]) {
            $salts = [];
            foreach ([0, 1] as $index) {
                $candidate = 0;
                do {
                    $salts[$index] = pack('J', $candidate++);
                    $differs = $hash->hash($password, $salts[$index], $udk) !== $hash->hash($password, $salts[$index], $udk, legacy: true);
                } while ($differs !== in_array($index, $wrongSalts, true));
            }
            $checkBytes = $hash->hash($password, $salts[0], $udk, legacy: true) . $salts[0] . $salts[1];
            $key = $hash->hash($password, $salts[1], $udk, legacy: true);
            $replace[bin2hex($entry($check))] = bin2hex($checkBytes);
            $replace[bin2hex($entry($wrapped))] = bin2hex((string) openssl_encrypt($fileKey, 'aes-256-cbc', $key, ...$cbc));
            $udk = $checkBytes;
        }

        return str_ireplace(array_keys($replace), array_values($replace), $bytes);
    }

    public function testNonEncryptedDocumentReadsNormally(): void
    {
        $doc = new Document();
        $doc->metadata()->title('Plain marker');
        $doc->addPage();
        $bytes = $doc->output();

        $reader = PdfReader::fromBytes($bytes);
        self::assertFalse($reader->isEncrypted());

        // The catalog still resolves and the page tree is reachable.
        $catalog = $reader->catalog();
        self::assertInstanceOf(Dictionary::class, $catalog);
        self::assertSame(1, $reader->pageCount());

        self::assertStringContainsString('Plain marker', self::resolveTitle($reader));
    }

    public function testWrongPasswordThrows(): void
    {
        $doc = new Document();
        $doc->addPage();
        $doc->encryption()
            ->userPassword('correct-horse')
            ->ownerPassword('owner-secret');
        $bytes = $doc->output();

        $this->expectException(PdfException::class);
        PdfReader::fromBytes($bytes, 'wrong');
    }

    public function testRightUserPasswordOpens(): void
    {
        $doc = new Document();
        $doc->metadata()->title('Guarded marker');
        $doc->addPage();
        $doc->encryption()
            ->userPassword('correct-horse')
            ->ownerPassword('owner-secret');
        $bytes = $doc->output();

        $reader = PdfReader::fromBytes($bytes, 'correct-horse');
        self::assertTrue($reader->isEncrypted());

        self::assertStringContainsString('Guarded marker', self::resolveTitle($reader));
    }

    /**
     * Resolves the document /Info -> /Title and returns its decoded UTF-8 text.
     */
    private static function resolveTitle(PdfReader $reader): string
    {
        $infoRef = $reader->trailer()->get(Name::of('Info'));
        self::assertNotNull($infoRef);
        $info = $reader->resolve($infoRef);
        self::assertInstanceOf(Dictionary::class, $info);

        $titleRef = $info->get(Name::of('Title'));
        self::assertNotNull($titleRef);
        return self::decodeTextString($reader->resolve($titleRef));
    }

    /**
     * Returns a UTF-8 view of a decrypted PDF text string. Text strings are
     * stored as a UTF-16BE sequence prefixed with the \xFE\xFF BOM; strip the
     * BOM and transcode. PdfString and HexString both surface their raw bytes.
     */
    private static function decodeTextString(PdfObject $value): string
    {
        if ($value instanceof HexString) {
            $bin = hex2bin($value->hex());
            self::assertIsString($bin);
            $raw = $bin;
        } elseif ($value instanceof PdfString) {
            $raw = $value->value();
        } else {
            $raw = '';
        }

        if (str_starts_with($raw, "\xFE\xFF")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }

        return $raw;
    }
}
