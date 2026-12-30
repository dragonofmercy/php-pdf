<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Unit\Encryption;

use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Encryption\PasswordHash;
use DragonOfMercy\PhpPdf\Tests\Support\Qpdf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasswordHashTest extends TestCase
{
    public function testReturnsThirtyTwoBytes(): void
    {
        $hash = (new PasswordHash())->hash('password', str_repeat("\x00", 8), '');
        self::assertSame(32, strlen($hash));
    }

    public function testIsDeterministicForSameInputs(): void
    {
        $ph = new PasswordHash();
        $a = $ph->hash('password', str_repeat("\x00", 8), '');
        $b = $ph->hash('password', str_repeat("\x00", 8), '');
        self::assertSame($a, $b);
    }

    public function testDifferentPasswordsProduceDifferentHashes(): void
    {
        $ph = new PasswordHash();
        $a = $ph->hash('password-a', str_repeat("\x00", 8), '');
        $b = $ph->hash('password-b', str_repeat("\x00", 8), '');
        self::assertNotSame($a, $b);
    }

    public function testDifferentSaltsProduceDifferentHashes(): void
    {
        $ph = new PasswordHash();
        $a = $ph->hash('password', str_repeat("\x00", 8), '');
        $b = $ph->hash('password', str_repeat("\x11", 8), '');
        self::assertNotSame($a, $b);
    }

    public function testUdkDifferentiatesOutput(): void
    {
        $ph = new PasswordHash();
        $a = $ph->hash('password', str_repeat("\x00", 8), '');
        $b = $ph->hash('password', str_repeat("\x00", 8), str_repeat("\xAA", 48));
        self::assertNotSame($a, $b);
    }

    public function testPasswordIsTruncatedAt127Bytes(): void
    {
        $ph = new PasswordHash();
        $long = str_repeat('a', 200);
        $truncated = str_repeat('a', 127);
        self::assertSame($ph->hash($long, str_repeat("\x00", 8), ''), $ph->hash($truncated, str_repeat("\x00", 8), ''));
    }

    /**
     * Vectors read from the /U and /O entries of files written by qpdf 12
     * (hash || salt), picked among those needing the exact round-64 stop.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function qpdfVectors(): iterable
    {
        yield 'user' => [
            'user',
            'bb2c108868455c8a',
            '',
            'e92b11ebc08089fe3fb1b98eb67d2d8b1d2042017aec74bafbccb5843e945a7a',
        ];
        yield 'owner' => [
            'owner',
            '179e2267a48d3e82',
            '6df048319bdb52dfc54e977853edb5dab114e5ea921976b2fc4e12eafeeb5ea4b2f5254e767ab1dde9ebddba56da9f82',
            '56489de7debc7ad8f2125b82f70e7c42faf3a3c784bebf5e1c6e5d0051fb47de',
        ];
    }

    #[DataProvider('qpdfVectors')]
    public function testMatchesQpdfKnownAnswer(string $password, string $saltHex, string $udkHex, string $expectedHex): void
    {
        $hash = (new PasswordHash())->hash($password, (string) hex2bin($saltHex), (string) hex2bin($udkHex));
        self::assertSame($expectedHex, bin2hex($hash));
    }

    public function testLegacyHashMatchesTheOnePhpPdfWroteUpTo115(): void
    {
        // Value computed with the 1.15.0 class, for a salt where it was wrong.
        $hash = (new PasswordHash())->hash('user', (string) hex2bin('bb2c108868455c8a'), '', legacy: true);
        self::assertSame('afb282333ff04e635a79abe57b7643c36ae2b59a140da68047525356f3916e18', bin2hex($hash));
    }

    public function testQpdfAcceptsGeneratedDocumentsForManySalts(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phppdf_r6_');
        self::assertIsString($path);

        try {
            for ($i = 0; $i < 20; $i++) {
                $doc = new Document();
                $doc->encryption()->userPassword('user')->ownerPassword('owner');
                $doc->addPage();
                $doc->save($path);

                Qpdf::assertCheck($path, 'user');
                Qpdf::assertCheck($path, 'owner');
            }
        } finally {
            @unlink($path);
        }
    }
}
