<?php

declare(strict_types=1);

namespace DragonOfMercy\PhpPdf\Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Validates PDFs with the veraPDF CLI, taken from PATH or from the maintainer's
 * portable install. Skips the test when neither is available.
 */
final class VeraPdf
{
    private const string PORTABLE_JAVA = 'C:/Temp/PhpPdf/pdfa/jdk-21.0.11+10-jre/bin/java.exe';
    private const string PORTABLE_JAR = 'C:/Temp/PhpPdf/pdfa/verapdf-cli.jar';

    public static function assertCompliant(string $flavour, string $pdf): void
    {
        $command = self::command();
        if ($command === null) {
            Assert::markTestSkipped('verapdf is not on PATH');
        }

        $tmp = (string) tempnam(sys_get_temp_dir(), 'pdfa');
        $file = $tmp . '.pdf';
        try {
            file_put_contents($file, $pdf);
            $process = new Process([...$command, '--flavour', $flavour, $file]);
            $process->run();
            Assert::assertStringContainsString(
                'isCompliant="true"',
                $process->getOutput(),
                "veraPDF reported non-compliance for flavour {$flavour}:\n" . $process->getOutput() . $process->getErrorOutput(),
            );
        } finally {
            @unlink($file);
            @unlink($tmp);
        }
    }

    /**
     * @return list<string>|null
     */
    private static function command(): ?array
    {
        $verapdf = (new ExecutableFinder())->find('verapdf');
        if ($verapdf !== null) {
            return [$verapdf];
        }

        return is_file(self::PORTABLE_JAVA) && is_file(self::PORTABLE_JAR)
            ? [self::PORTABLE_JAVA, '-jar', self::PORTABLE_JAR]
            : null;
    }
}
