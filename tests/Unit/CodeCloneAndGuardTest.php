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

use function current;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function next;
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

    public function testCodeCloneMapMergesClonesByGroupKey(): void
    {
        $fileA = tempnam(sys_get_temp_dir(), 'phpcpd_group_a_');
        $fileB = tempnam(sys_get_temp_dir(), 'phpcpd_group_b_');
        $fileC = tempnam(sys_get_temp_dir(), 'phpcpd_group_c_');
        self::assertIsString($fileA);
        self::assertIsString($fileB);
        self::assertIsString($fileC);

        try {
            file_put_contents($fileA, "<?php\n\$x = 10; \$y = 20;\n");
            file_put_contents($fileB, "<?php\n\$x = 10;\n");
            file_put_contents($fileC, "<?php\n\$y = 20;\n");

            // Without a group key, the group key is the id (the text of the lines of the first file)
            $default = new CodeClone(new CodeCloneFile($fileA, 2, 3), new CodeCloneFile($fileB, 2, 3), 1, 4);
            self::assertSame($default->id(), $default->groupKey());

            // Same first file lines (same id), but different group keys: they must stay separate clones
            $map = new CodeCloneMap();
            $cloneAb = new CodeClone(new CodeCloneFile($fileA, 2, 3), new CodeCloneFile($fileB, 2, 3), 1, 4, 'a:0:4');
            $cloneAc = new CodeClone(new CodeCloneFile($fileA, 2, 3), new CodeCloneFile($fileC, 2, 3), 1, 4, 'a:4:4');
            self::assertSame($cloneAb->id(), $cloneAc->id());
            self::assertSame('a:0:4', $cloneAb->groupKey());
            $map->add($cloneAb);
            $map->add($cloneAc);

            self::assertCount(2, $map->clones());
            self::assertCount(2, $cloneAb->files());
            self::assertCount(2, $cloneAc->files());
            self::assertSame(2, $map->numberOfDuplicatedLines());

            // The same group key: merged into one clone
            $map->add(
                new CodeClone(new CodeCloneFile($fileA, 2, 3), new CodeCloneFile($fileC, 2, 3), 1, 4, 'a:0:4')
            );

            self::assertCount(2, $map->clones());
            self::assertCount(3, $cloneAb->files());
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

        // The range must include the closing "}" on line 10 (it follows a multi-line whitespace token)
        self::assertSame([[
            'start' => 6,
            'end' => 10,
        ]], $ranges);
        self::assertTrue($guard->isLineSuppressed($virtualPath, 8));
        self::assertTrue($guard->isLineSuppressed($virtualPath, 10));
        self::assertFalse($guard->isLineSuppressed($virtualPath, 11));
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
            // --verbose indents the fragment in the console output only
            self::assertStringContainsString("\n    declare(strict_types=1);\n", $output);
            self::assertStringContainsString("\n    \$a = 2 + 3;\n", $output);

            /** @var array{clones: array<int, array{codefragment: string}>} $jsonData */
            $jsonData = json_decode((string)file_get_contents($jsonFile), true, 512, JSON_THROW_ON_ERROR);
            self::assertStringStartsWith('declare(strict_types=1);', $jsonData['clones'][0]['codefragment']);
            self::assertStringContainsString("\n\$a = 2 + 3;\n", $jsonData['clones'][0]['codefragment']);

            $pmdXml = (string)file_get_contents($pmdFile);
            self::assertStringContainsString('<![CDATA[declare(strict_types=1);', $pmdXml);

            $sarifContent = (string)file_get_contents($sarifFile);
            self::assertStringContainsString('"text":"declare(strict_types=1);', $sarifContent);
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

    public function testSuffixTreeEofBarrierPreventsCrossFileFalsePositiveClones(): void
    {
        $fileA = tempnam(sys_get_temp_dir(), 'phpcpd_eof_a_');
        $fileB = tempnam(sys_get_temp_dir(), 'phpcpd_eof_b_');
        $fileC = tempnam(sys_get_temp_dir(), 'phpcpd_eof_c_');
        self::assertIsString($fileA);
        self::assertIsString($fileB);
        self::assertIsString($fileC);

        try {
            // Each file has ~60 tokens (< minTokens=100), so no single file can contain a 100-token clone.
            // Without T_EOF_BARRIER, concatenating fileA+fileB and fileB+fileC would form a 120-token cross-file match.
            $body = "<?php\n";
            for ($i = 1; $i <= 12; $i++) {
                $body .= '$v' . $i . ' = ' . $i . ' + ' . ($i * 2) . ";\n";
            }

            file_put_contents($fileA, $body);
            file_put_contents($fileB, $body);
            file_put_contents($fileC, $body);

            $files = [$fileA, $fileB, $fileC];
            $rkArgs = new ArgumentsBuilder()->build(['phpcpd', '--min-lines', '5', '--min-tokens', '100', $fileA]);
            $stArgs = new ArgumentsBuilder()->build([
                'phpcpd',
                '--algorithm',
                'suffix-tree',
                '--edit-distance',
                '5',
                '--min-lines',
                '5',
                '--min-tokens',
                '100',
                $fileA,
            ]);

            $rkMap = new Detector(new DefaultStrategy(new StrategyConfiguration($rkArgs), new SuppressionGuard()))
                ->copyPasteDetection($files);
            $stMap = new Detector(new SuffixTreeStrategy(new StrategyConfiguration($stArgs), new SuppressionGuard()))
                ->copyPasteDetection($files);

            self::assertTrue($rkMap->isEmpty());
            self::assertTrue($stMap->isEmpty());
        } finally {
            @unlink($fileA);
            @unlink($fileB);
            @unlink($fileC);
        }
    }

    public function testSuffixTreeBandedEditDistanceMatchesInsertionsDeletionsAndSubstitutions(): void
    {
        $word = [];

        // Block 1: 40 tokens exact prefix + 3 tokens ('A', 'B', 'C') + 20 tokens exact tail = 63 tokens
        for ($i = 0; $i < 40; $i++) {
            $word[] = new Token(320, 'T_VARIABLE', $i + 1, 'f1.php', '$p_' . $i);
        }
        $word[] = new Token(320, 'T_VARIABLE', 41, 'f1.php', '$mid_A');
        $word[] = new Token(320, 'T_VARIABLE', 42, 'f1.php', '$mid_B');
        $word[] = new Token(320, 'T_VARIABLE', 43, 'f1.php', '$mid_C');
        for ($i = 0; $i < 20; $i++) {
            $word[] = new Token(320, 'T_VARIABLE', 44 + $i, 'f1.php', '$t_' . $i);
        }

        $word[] = new Token(-1, 'T_EOF_BARRIER', 64, 'f1.php', 'eof_1');

        // Block 2: 40 tokens exact prefix + substitution ('$mid_X'), deletion ('$mid_B' omitted),
        // insertion ('$ins_1', '$ins_2') + '$mid_C' + 20 tokens exact tail (total edit distance = 4)
        for ($i = 0; $i < 40; $i++) {
            $word[] = new Token(320, 'T_VARIABLE', $i + 1, 'f2.php', '$p_' . $i);
        }
        $word[] = new Token(320, 'T_VARIABLE', 41, 'f2.php', '$mid_X');
        $word[] = new Token(320, 'T_VARIABLE', 42, 'f2.php', '$ins_1');
        $word[] = new Token(320, 'T_VARIABLE', 43, 'f2.php', '$ins_2');
        $word[] = new Token(320, 'T_VARIABLE', 44, 'f2.php', '$mid_C');
        for ($i = 0; $i < 20; $i++) {
            $word[] = new Token(320, 'T_VARIABLE', 45 + $i, 'f2.php', '$t_' . $i);
        }

        $word[] = new Sentinel();

        $tree = new ApproximateCloneDetectingSuffixTree($word);

        // With maxErrors = 2, edit distance 4 cannot bridge the middle gap to reach minLength = 55
        self::assertSame([], $tree->findClones(55, 2, 10));

        // With maxErrors = 4, banded Levenshtein bridges substitution + deletion + insertions
        $clones = $tree->findClones(55, 4, 10);
        self::assertCount(1, $clones);
        self::assertGreaterThanOrEqual(63, $clones[0]->length);
    }

    public function testRemoveOverlapsRecalculatesLineCountWhenPrimaryFileIsFilteredOut(): void
    {
        $fileA = tempnam(sys_get_temp_dir(), 'phpcpd_ov_a_');
        $fileB = tempnam(sys_get_temp_dir(), 'phpcpd_ov_b_');
        $fileC = tempnam(sys_get_temp_dir(), 'phpcpd_ov_c_');
        $fileD = tempnam(sys_get_temp_dir(), 'phpcpd_ov_d_');
        self::assertIsString($fileA);
        self::assertIsString($fileB);
        self::assertIsString($fileC);
        self::assertIsString($fileD);

        try {
            $content120 = "<?php\n";
            for ($i = 1; $i <= 120; $i++) {
                $content120 .= '$line_' . $i . ' = ' . $i . ";\n";
            }

            file_put_contents($fileA, $content120);
            file_put_contents($fileB, $content120);
            file_put_contents($fileC, $content120);
            file_put_contents($fileD, $content120);

            $map = new CodeCloneMap();

            // Clone 1: 100 lines in fileA (10..110) and fileD (10..110)
            $largeClone = new CodeClone(
                new CodeCloneFile($fileA, 10, 110),
                new CodeCloneFile($fileD, 10, 110),
                100,
                300
            );
            $map->add($largeClone);

            // Clone 2 (inconsistent): primary fileA has 90 lines (20..110, overlaps Clone 1),
            // while surviving files fileB and fileC each span only 40 lines (10..50).
            $inconsistentClone = new CodeClone(
                new CodeCloneFile($fileA, 20, 110),
                new CodeCloneFile($fileB, 10, 50),
                90,
                250
            );
            $inconsistentClone->add(new CodeCloneFile($fileC, 10, 50));
            $map->add($inconsistentClone);

            $map->removeOverlaps();

            $clones = $map->clones();
            self::assertCount(2, $clones);
            self::assertSame(100, $clones[0]->numberOfLines());
            self::assertSame(40, $clones[1]->numberOfLines());
            self::assertSame(140, $map->numberOfDuplicatedLines());
            self::assertSame(100, $map->largestSize());
        } finally {
            @unlink($fileA);
            @unlink($fileB);
            @unlink($fileC);
            @unlink($fileD);
        }
    }

    public function testRemoveOverlapsKeepsSingleUncoveredOccurrencePairedWithCoveredReference(): void
    {
        $fileA = tempnam(sys_get_temp_dir(), 'phpcpd_ov_a_');
        $fileC = tempnam(sys_get_temp_dir(), 'phpcpd_ov_c_');
        self::assertIsString($fileA);
        self::assertIsString($fileC);

        try {
            $content = "<?php\n";
            for ($i = 1; $i <= 60; $i++) {
                $content .= '$line_' . $i . ' = ' . $i . ";\n";
            }

            file_put_contents($fileA, $content);
            file_put_contents($fileC, $content);

            $map = new CodeCloneMap();

            // Clone 1: fileA (8..23) <-> fileC (8..23)
            $map->add(new CodeClone(
                new CodeCloneFile($fileA, 8, 23),
                new CodeCloneFile($fileC, 8, 23),
                15,
                120
            ));

            // Clone 2: fileA (12..26) <-> fileC (23..37), a third copy of the code inside fileC.
            // fileA:12-26 overlaps Clone 1, but fileC:23-37 is not covered by anything and must be kept.
            $map->add(new CodeClone(
                new CodeCloneFile($fileA, 12, 26),
                new CodeCloneFile($fileC, 23, 37),
                14,
                110
            ));

            // Clone 3: every occurrence is already covered by Clone 1 and Clone 2 -> dropped.
            $map->add(new CodeClone(
                new CodeCloneFile($fileC, 12, 23),
                new CodeCloneFile($fileC, 23, 34),
                11,
                100
            ));

            $map->removeOverlaps();

            $clones = $map->clones();
            self::assertCount(2, $clones);

            $files = $clones[1]->files();
            self::assertCount(2, $files);
            /** @var CodeCloneFile $uncovered */
            $uncovered = current($files);
            /** @var CodeCloneFile $reference */
            $reference = next($files);
            // the uncovered occurrence comes first, the covered one is kept only as a reference
            self::assertSame($fileC, $uncovered->name());
            self::assertSame(23, $uncovered->startLine());
            self::assertSame(37, $uncovered->endLine());
            self::assertSame($fileA, $reference->name());
            self::assertSame(12, $reference->startLine());
            self::assertSame(14, $clones[1]->numberOfLines());

            // only the uncovered occurrence adds duplicated lines: 15 (clone 1) + 14 (clone 2)
            self::assertSame(29, $map->numberOfDuplicatedLines());
        } finally {
            @unlink($fileA);
            @unlink($fileC);
        }
    }

    public function testRemoveOverlapsKeepsClonesThatOnlyTouchInOneBoundaryLine(): void
    {
        $fileA = tempnam(sys_get_temp_dir(), 'phpcpd_touch_a_');
        $fileB = tempnam(sys_get_temp_dir(), 'phpcpd_touch_b_');
        self::assertIsString($fileA);
        self::assertIsString($fileB);

        try {
            $content = "<?php\n";
            for ($i = 1; $i <= 60; $i++) {
                $content .= '$line_' . $i . ' = ' . $i . ";\n";
            }

            file_put_contents($fileA, $content);
            file_put_contents($fileB, $content);

            $map = new CodeCloneMap();
            // ranges are end-exclusive: 8-24 covers lines 8..23
            $map->add(new CodeClone(new CodeCloneFile($fileA, 8, 24), new CodeCloneFile($fileB, 8, 24), 16, 130));
            // starts on line 23, the last line of the first clone -> touching, kept
            $map->add(new CodeClone(new CodeCloneFile($fileA, 23, 37), new CodeCloneFile($fileB, 23, 37), 14, 110));
            // ends on line 8, the first line of the first clone -> touching, kept
            $map->add(new CodeClone(new CodeCloneFile($fileA, 3, 9), new CodeCloneFile($fileB, 3, 9), 6, 100));
            // shares lines 22 and 23 with the first clone -> real overlap, dropped
            $map->add(new CodeClone(new CodeCloneFile($fileA, 22, 27), new CodeCloneFile($fileB, 22, 27), 5, 100));
            // one line fully inside the first clone -> real overlap, dropped
            $map->add(new CodeClone(new CodeCloneFile($fileA, 23, 24), new CodeCloneFile($fileB, 23, 24), 1, 100));

            $map->removeOverlaps();

            $clones = $map->clones();
            self::assertCount(3, $clones);
            self::assertSame(16, $clones[0]->numberOfLines());
            self::assertSame(14, $clones[1]->numberOfLines());
            self::assertSame(6, $clones[2]->numberOfLines());

            foreach ($clones[1]->files() as $file) {
                self::assertSame(23, $file->startLine());
                self::assertSame(37, $file->endLine());
            }

            foreach ($clones[2]->files() as $file) {
                self::assertSame(3, $file->startLine());
                self::assertSame(9, $file->endLine());
            }

            self::assertSame(36, $map->numberOfDuplicatedLines());
        } finally {
            @unlink($fileA);
            @unlink($fileB);
        }
    }

    public function testAverageSizeIsAverageCloneSizeAndNeverExceedsLargestSize(): void
    {
        self::assertSame(0.0, new CodeCloneMap()->averageSize());

        $fileA = tempnam(sys_get_temp_dir(), 'phpcpd_avg_a_');
        $fileB = tempnam(sys_get_temp_dir(), 'phpcpd_avg_b_');
        self::assertIsString($fileA);
        self::assertIsString($fileB);

        try {
            $content = "<?php\n";
            for ($i = 1; $i <= 200; $i++) {
                $content .= '$line_' . $i . ' = ' . $i . ";\n";
            }

            file_put_contents($fileA, $content);
            file_put_contents($fileB, $content);

            $map = new CodeCloneMap();

            // Clone 1: 60 lines in 4 places
            $clone = new CodeClone(new CodeCloneFile($fileA, 2, 62), new CodeCloneFile($fileB, 2, 62), 60, 300);
            $clone->add(new CodeCloneFile($fileA, 70, 130));
            $clone->add(new CodeCloneFile($fileB, 70, 130));
            $map->add($clone);

            // Clone 2: 20 lines in 2 places
            $map->add(
                new CodeClone(new CodeCloneFile($fileA, 140, 160), new CodeCloneFile($fileB, 140, 160), 20, 100)
            );

            // every additional copy counts: 60 * 3 + 20 * 1
            self::assertSame(200, $map->numberOfDuplicatedLines());
            self::assertSame(60, $map->largestSize());
            // (60 + 20) / 2, previously 200 / 2 = 100, more than the largest clone
            self::assertSame(40.0, $map->averageSize());
        } finally {
            @unlink($fileA);
            @unlink($fileB);
        }
    }
}
