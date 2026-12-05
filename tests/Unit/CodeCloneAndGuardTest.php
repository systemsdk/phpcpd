<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Systemsdk\PhpCPD\Cli\Application;
use Systemsdk\PhpCPD\Cli\ArgumentsBuilder;
use Systemsdk\PhpCPD\CodeClone;
use Systemsdk\PhpCPD\CodeCloneFile;
use Systemsdk\PhpCPD\CodeCloneMap;
use Systemsdk\PhpCPD\Detector\Detector;
use Systemsdk\PhpCPD\Detector\Strategy\DefaultStrategy;
use Systemsdk\PhpCPD\Detector\Strategy\StrategyConfiguration;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTree\ApproximateCloneDetectingSuffixTree;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTree\Sentinel;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTree\Token;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTreeStrategy;
use Systemsdk\PhpCPD\Detector\SuppressionGuard;
use Systemsdk\PhpCPD\Finder\FileFinder;

use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function ob_get_clean;
use function ob_start;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const JSON_THROW_ON_ERROR;

final class CodeCloneAndGuardTest extends TestCase
{
    public function testLinesAppliesIndentationAfterInitialCacheAcrossLineEndings(): void
    {
        $fileA = tempnam(sys_get_temp_dir(), 'phpcpd_clone_a_');
        $fileB = tempnam(sys_get_temp_dir(), 'phpcpd_clone_b_');
        self::assertIsString($fileA);
        self::assertIsString($fileB);

        try {
            // 1. LF line endings with empty line
            file_put_contents($fileA, "<?php\n\$a = 1;\n\n\$b = 2;\n");
            file_put_contents($fileB, "<?php\n\$a = 1;\n\n\$b = 2;\n");

            $clone = new CodeClone(
                new CodeCloneFile($fileA, 2, 5),
                new CodeCloneFile($fileB, 2, 5),
                3,
                10
            );

            self::assertSame("\$a = 1;\n\n\$b = 2;\n", $clone->lines());
            self::assertSame("    \$a = 1;\n    \n    \$b = 2;\n", $clone->lines('    '));
            self::assertSame("\$a = 1;\n\n\$b = 2;\n", $clone->lines(''));

            // 2. CRLF line endings
            file_put_contents($fileA, "<?php\r\n\$a = 1;\r\n\r\n\$b = 2;\r\n");
            $crlfClone = new CodeClone(
                new CodeCloneFile($fileA, 2, 5),
                new CodeCloneFile($fileB, 2, 5),
                3,
                10
            );

            self::assertSame("    \$a = 1;\r\n    \r\n    \$b = 2;\r\n", $crlfClone->lines('    '));
            self::assertSame("\$a = 1;\r\n\r\n\$b = 2;\r\n", $crlfClone->lines());

            // 3. No trailing newline at EOF
            file_put_contents($fileA, "<?php\n\$lastLineNoEol = 42;");
            $noEolClone = new CodeClone(
                new CodeCloneFile($fileA, 2, 3),
                new CodeCloneFile($fileB, 2, 3),
                1,
                5
            );

            self::assertSame('    $lastLineNoEol = 42;', $noEolClone->lines('    '));

            // 4. Empty slice (0 lines)
            $emptyClone = new CodeClone(
                new CodeCloneFile($fileA, 2, 2),
                new CodeCloneFile($fileB, 2, 2),
                0,
                0
            );

            self::assertSame('', $emptyClone->lines('    '));
        } finally {
            @unlink($fileA);
            @unlink($fileB);
        }
    }

    public function testIsExactCachesResultAndInvalidatesThroughCodeCloneMapMerge(): void
    {
        $fileA = tempnam(sys_get_temp_dir(), 'phpcpd_exact_a_');
        $fileB = tempnam(sys_get_temp_dir(), 'phpcpd_exact_b_');
        $fileC = tempnam(sys_get_temp_dir(), 'phpcpd_exact_c_');
        self::assertIsString($fileA);
        self::assertIsString($fileB);
        self::assertIsString($fileC);

        try {
            file_put_contents($fileA, "<?php\n\$x = 10;\n");
            file_put_contents($fileB, "<?php\n\$x = 10;\n");
            file_put_contents($fileC, "<?php\n\$y = 10;\n");

            $map = new CodeCloneMap();
            $cloneAb = new CodeClone(
                new CodeCloneFile($fileA, 2, 3),
                new CodeCloneFile($fileB, 2, 3),
                1,
                5
            );
            $map->add($cloneAb);

            self::assertTrue($cloneAb->isExact());

            // Delete $fileB to prove subsequent call uses cached boolean without disk I/O
            unlink($fileB);
            self::assertTrue($cloneAb->isExact());

            // Restore $fileB and merge a 3rd inconsistent file via CodeCloneMap::add()
            file_put_contents($fileB, "<?php\n\$x = 10;\n");
            $cloneAc = new CodeClone(
                new CodeCloneFile($fileA, 2, 3),
                new CodeCloneFile($fileC, 2, 3),
                1,
                5
            );
            $map->add($cloneAc);

            self::assertFalse($cloneAb->isExact());
        } finally {
            @unlink($fileA);
            @unlink($fileB);
            @unlink($fileC);
        }
    }

    public function testSuppressionGuardCacheWorksIdenticallyAcrossBothStrategies(): void
    {
        $guard = new SuppressionGuard();
        $virtualPath = '/non-existent-virtual-dir/VirtualClass.php';
        $code = <<<'PHP'
<?php
use Systemsdk\PhpCPD\Attributes\SuppressCpd;

final class VirtualClass
{
    #[SuppressCpd]
    public function ignored(): int
    {
        return 1;
    }
}
PHP;

        $ranges = $guard->getSuppressedRanges($virtualPath, $code);

        self::assertSame([[
            'start' => 6,
            'end' => 9,
        ]], $ranges);
        self::assertTrue($guard->isLineSuppressed($virtualPath, 8));
        self::assertFalse($guard->isLineSuppressed($virtualPath, 4));

        // Verify shared SuppressionGuard instance across Rabin-Karp and Suffix-Tree strategies
        $sharedGuard = new SuppressionGuard();
        $suppressDir = __DIR__ . '/../Fixture/SuppressCase1';
        $suppressDir2 = __DIR__ . '/../Fixture/SuppressCase2';
        $files = new FileFinder()->find([$suppressDir, $suppressDir2], ['.php'], []);

        $rkArgs = new ArgumentsBuilder()->build(['phpcpd', '--min-lines', '5', '--min-tokens', '15', $suppressDir]);
        $stArgs = new ArgumentsBuilder()->build([
            'phpcpd',
            '--algorithm',
            'suffix-tree',
            '--min-lines',
            '5',
            '--min-tokens',
            '15',
            $suppressDir,
        ]);

        $rkResult = new Detector(new DefaultStrategy(new StrategyConfiguration($rkArgs), $sharedGuard))
            ->copyPasteDetection($files);
        $stResult = new Detector(new SuffixTreeStrategy(new StrategyConfiguration($stArgs), $sharedGuard))
            ->copyPasteDetection($files);

        self::assertSame($rkResult->count(), $stResult->count());
        self::assertSame($rkResult->getSuppressedClones(), $stResult->getSuppressedClones());
        self::assertSame($rkResult->getSuppressedLines(), $stResult->getSuppressedLines());
        self::assertGreaterThan(0, $rkResult->getSuppressedClones());
    }

    public function testVerboseOutputDoesNotCorruptUnindentedLogFragments(): void
    {
        $pmdFile = tempnam(sys_get_temp_dir(), 'phpcpd_pmd_');
        $jsonFile = tempnam(sys_get_temp_dir(), 'phpcpd_json_');
        $sarifFile = tempnam(sys_get_temp_dir(), 'phpcpd_sarif_');
        self::assertIsString($pmdFile);
        self::assertIsString($jsonFile);
        self::assertIsString($sarifFile);

        try {
            $app = new Application();

            ob_start();
            $exitCode = $app->run([
                'phpcpd',
                '--verbose',
                '--log-pmd',
                $pmdFile,
                '--log-json',
                $jsonFile,
                '--log-sarif',
                $sarifFile,
                __DIR__ . '/../Fixture/a.php',
                __DIR__ . '/../Fixture/b.php',
            ]);
            $output = (string)ob_get_clean();

            self::assertSame(1, $exitCode);
            self::assertStringContainsString("\n    \$a = 2 + 3;\n", $output);

            /** @var array{clones: array<int, array{codefragment: string}>} $jsonData */
            $jsonData = json_decode((string)file_get_contents($jsonFile), true, 512, JSON_THROW_ON_ERROR);
            self::assertStringStartsWith('$a = 2 + 3;', $jsonData['clones'][0]['codefragment']);

            $pmdXml = (string)file_get_contents($pmdFile);
            self::assertStringContainsString('<![CDATA[$a = 2 + 3;', $pmdXml);

            $sarifContent = (string)file_get_contents($sarifFile);
            self::assertStringContainsString('"text":"$a = 2 + 3;', $sarifContent);
        } finally {
            @unlink($pmdFile);
            @unlink($jsonFile);
            @unlink($sarifFile);
        }
    }

    public function testSuffixTreeLazilyAllocatesEditDistanceBufferOnlyWhenNeeded(): void
    {
        $word = [];
        for ($block = 0; $block < 2; $block++) {
            for ($i = 0; $i < 12; $i++) {
                $val = ($block === 1 && $i === 10) ? '$changed' : '$same_' . $i;
                $word[] = new Token(320, 'T_VARIABLE', $i + 1 + ($block * 20), 'test.php', $val);
            }
        }
        $word[] = new Sentinel();

        $tree = new ApproximateCloneDetectingSuffixTree($word);
        $edBufferProp = new ReflectionProperty(ApproximateCloneDetectingSuffixTree::class, 'edBuffer');

        // 1. Exact mode (maxErrors = 0) must keep edBuffer empty
        $exactClones = $tree->findClones(10, 0, 5);
        $edBufferBefore = $edBufferProp->getValue($tree);
        self::assertSame([], $edBufferBefore);
        self::assertCount(1, $exactClones);

        // 2. Approximate mode (maxErrors = 1) on the same tree allocates edBuffer on demand
        $approxClones = $tree->findClones(12, 1, 5);
        $edBufferAfter = $edBufferProp->getValue($tree);
        self::assertIsArray($edBufferAfter);
        self::assertCount(1024, $edBufferAfter);
        self::assertCount(1, $approxClones);

        // 3. Negative maxErrors (-1) must not trigger undefined array key warnings
        $negativeClones = $tree->findClones(12, -1, 5);
        self::assertSame([], $negativeClones);
    }
}
