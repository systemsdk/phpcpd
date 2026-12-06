<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Systemsdk\PhpCPD\Cli\ArgumentsBuilder;
use Systemsdk\PhpCPD\CodeClone;
use Systemsdk\PhpCPD\CodeCloneFile;
use Systemsdk\PhpCPD\Detector\Detector;
use Systemsdk\PhpCPD\Detector\Strategy\AbstractStrategy;
use Systemsdk\PhpCPD\Detector\Strategy\DefaultStrategy;
use Systemsdk\PhpCPD\Detector\Strategy\StrategyConfiguration;
use Systemsdk\PhpCPD\Detector\SuppressionGuard;

use function count;
use function current;
use function file;
use function file_put_contents;
use function next;
use function sort;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class RabinKarpTest extends TestCase
{
    #[DataProvider('strategyProvider')]
    public function testDetectingSimpleClonesWorks(AbstractStrategy $strategy): void
    {
        $clones = new Detector($strategy)->copyPasteDetection([__DIR__ . '/../Fixture/Math.php']);

        $clones = $clones->clones();
        $files = $clones[0]->files();
        /** @var CodeCloneFile $file */
        $file = current($files);

        self::assertSame(__DIR__ . '/../Fixture/Math.php', $file->name());
        self::assertSame(116, $file->startLine());

        /** @var CodeCloneFile $file */
        $file = next($files);

        self::assertSame(__DIR__ . '/../Fixture/Math.php', $file->name());
        self::assertSame(217, $file->startLine());
        // includes the closing "}" of the method on line 175 / 276 (end line is exclusive)
        self::assertSame(277, $file->endLine());
        self::assertSame(60, $clones[0]->numberOfLines());
        self::assertSame(304, $clones[0]->numberOfTokens());

        self::assertSame(
            '    public function div($v1, $v2)
    {
        $v3 = $v1 / ($v2 + $v1);
        if ($v3 > 14)
        {
            $v4 = 0;
            for ($i = 0; $i < $v3; $i++)
            {
                $v4 += ($v2 * $i);
            }
        }
        $v5 = ($v4 < $v3 ? ($v3 - $v4) : ($v4 - $v3));

        $v6 = ($v1 * $v2 * $v3 * $v4 * $v5);

        $d = array($v1, $v2, $v3, $v4, $v5, $v6);

        $v7 = 1;
        for ($i = 0; $i < $v6; $i++)
        {
            shuffle( $d );
            $v7 = $v7 + $i * end($d);
        }

        $v8 = $v7;
        foreach ( $d as $x )
        {
            $v8 *= $x;
        }

        $v3 = $v1 / ($v2 + $v1);
        if ($v3 > 14)
        {
            $v4 = 0;
            for ($i = 0; $i < $v3; $i++)
            {
                $v4 += ($v2 * $i);
            }
        }
        $v5 = ($v4 < $v3 ? ($v3 - $v4) : ($v4 - $v3));

        $v6 = ($v1 * $v2 * $v3 * $v4 * $v5);

        $d = array($v1, $v2, $v3, $v4, $v5, $v6);

        $v7 = 1;
        for ($i = 0; $i < $v6; $i++)
        {
            shuffle( $d );
            $v7 = $v7 + $i * end($d);
        }

        $v8 = $v7;
        foreach ( $d as $x )
        {
            $v8 *= $x;
        }

        return $v8;
    }
',
            $clones[0]->lines()
        );
    }

    #[DataProvider('strategyProvider')]
    public function testDetectingExactDuplicateFilesWorks(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '20',
            4 => '--min-tokens',
            5 => '50',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/a.php',
                __DIR__ . '/../Fixture/b.php',
            ]
        );

        $clones = $clones->clones();
        $files = $clones[0]->files();
        /** @var CodeCloneFile $file */
        $file = current($files);

        self::assertCount(1, $clones);
        self::assertSame(__DIR__ . '/../Fixture/a.php', $file->name());
        // The clone starts with the first duplicated token "(strict_types=1);" on line 3, as in suffix-tree
        self::assertSame(3, $file->startLine());
        self::assertSame(27, $file->endLine());

        /** @var CodeCloneFile $file */
        $file = next($files);

        self::assertSame(__DIR__ . '/../Fixture/b.php', $file->name());
        self::assertSame(3, $file->startLine());
        self::assertSame(27, $file->endLine());
        self::assertSame(24, $clones[0]->numberOfLines());
        self::assertSame(126, $clones[0]->numberOfTokens());
    }

    #[DataProvider('strategyProvider')]
    public function testDetectingClonesInMoreThanTwoFiles(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '20',
            4 => '--min-tokens',
            5 => '60',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/a.php',
                __DIR__ . '/../Fixture/b.php',
                __DIR__ . '/../Fixture/c.php',
            ]
        );

        $clones = $clones->clones();
        $files = $clones[0]->files();
        sort($files);

        /** @var CodeCloneFile $file */
        $file = current($files);

        self::assertCount(1, $clones);
        self::assertSame(__DIR__ . '/../Fixture/a.php', $file->name());
        self::assertSame(3, $file->startLine());

        /** @var CodeCloneFile $file */
        $file = next($files);

        self::assertSame(__DIR__ . '/../Fixture/b.php', $file->name());
        self::assertSame(3, $file->startLine());

        /** @var CodeCloneFile $file */
        $file = next($files);

        self::assertSame(__DIR__ . '/../Fixture/c.php', $file->name());
        self::assertSame(3, $file->startLine());
    }

    #[DataProvider('strategyProvider')]
    public function testClonesAreIgnoredIfTheySpanLessTokensThanMinTokens(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '24',
            4 => '--min-tokens',
            5 => '63',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);
        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/a.php',
                __DIR__ . '/../Fixture/b.php',
            ]
        );

        self::assertCount(0, $clones->clones());
    }

    #[DataProvider('strategyProvider')]
    public function testClonesAreIgnoredIfTheySpanLessLinesThanMinLines(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '24',
            4 => '--min-tokens',
            5 => '63',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);
        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/a.php',
                __DIR__ . '/../Fixture/b.php',
            ]
        );

        self::assertCount(0, $clones->clones());
    }

    #[DataProvider('strategyProvider')]
    public function testFuzzyClonesAreFound(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '5',
            4 => '--min-tokens',
            5 => '20',
            6 => '--fuzzy',
            7 => 'true',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);
        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/a.php',
                __DIR__ . '/../Fixture/d.php',
            ]
        );

        self::assertCount(1, $clones->clones());
    }

    #[DataProvider('strategyProvider')]
    public function testStripComments(AbstractStrategy $strategy): void
    {
        // The clone covers lines 3-17 (15 lines), but the doc comment on lines 8-13 is not counted: 9 lines
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '10',
            4 => '--min-tokens',
            5 => '10',
            6 => '--fuzzy',
            7 => 'true',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);

        $detector = new Detector($strategy);

        $clones = $detector->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/e.php',
                __DIR__ . '/../Fixture/f.php',
            ]
        );

        self::assertCount(0, $clones->clones());

        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '9',
            4 => '--min-tokens',
            5 => '10',
            6 => '--fuzzy',
            7 => 'true',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);

        $clones = $detector->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/e.php',
                __DIR__ . '/../Fixture/f.php',
            ],
        );

        self::assertCount(1, $clones->clones());
    }

    #[DataProvider('strategyProvider')]
    public function testPhp84HooksIsOk(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '5',
            4 => '--min-tokens',
            5 => '30',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/php84_hooks.php',
            ]
        );

        $clones = $clones->clones();
        $files = $clones[0]->files();
        /** @var CodeCloneFile $file1 */
        $file1 = current($files);
        /** @var CodeCloneFile $file2 */
        $file2 = next($files);

        self::assertCount(1, $clones);

        self::assertSame(__DIR__ . '/../Fixture/php84_hooks.php', $file1->name());
        // class names differ, so the clone starts at "{" on the next line and ends with the class "}"
        self::assertSame(6, $file1->startLine());
        self::assertSame(22, $file1->endLine());

        self::assertSame(__DIR__ . '/../Fixture/php84_hooks.php', $file2->name());
        self::assertSame(24, $file2->startLine());
        self::assertSame(40, $file2->endLine());
    }

    #[DataProvider('suppressionFixturesProvider')]
    public function testSuppressionCase1Scenarios(
        string $file,
        int $expectedClones,
        int $headStartLine,
        int $headEndLine,
        int $otherStartLine,
        int $otherEndLine
    ): void {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '3',
            4 => '--min-tokens',
            5 => '10',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy = new DefaultStrategy($config, new SuppressionGuard());
        $clones = new Detector($strategy)->copyPasteDetection([$file]);

        self::assertCount(
            $expectedClones,
            $clones->clones(),
            'Failed asserting clone count for file: ' . basename($file)
        );

        if ($expectedClones === 0) {
            return;
        }

        $foundFiles = $clones->clones()[0]->files();
        self::assertCount(2, $foundFiles);
        /** @var CodeCloneFile $file1 */
        $file1 = current($foundFiles);
        /** @var CodeCloneFile $file2 */
        $file2 = next($foundFiles);
        self::assertSame($file, $file1->name());
        self::assertSame($headStartLine, $file1->startLine());
        self::assertSame($headEndLine, $file1->endLine());
        self::assertSame($file, $file2->name());
        self::assertSame($otherStartLine, $file2->startLine());
        self::assertSame($otherEndLine, $file2->endLine());
    }

    #[DataProvider('strategyProvider')]
    public function testSuppressionCase2Scenarios(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '7',
            4 => '--min-tokens',
            5 => '10',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);
        $path = __DIR__ . '/../Fixture/SuppressCase2/';
        $clones = new Detector($strategy)->copyPasteDetection([
            $path . 'Test1_A.php',
            $path . 'Test1_B.php',
            $path . 'Test1_C.php',
            $path . 'Test2_A.php',
            $path . 'Test2_B.php',
            $path . 'Test2_C.php',
            $path . 'Test3_A.php',
            $path . 'Test3_B.php',
            $path . 'Test3_C.php',
            $path . 'Test4_A.php',
            $path . 'Test4_B.php',
        ]);
        self::assertCount(5, $clones->clones(), 'Failed asserting clones count');

        // Check all 5 clones, keyed by the head file (Test4 and Test1 clones both have 18 lines,
        // so their relative order depends on the input order and is not asserted)
        $expectedResults = [
            $path . 'Test4_A.php' => [2, $path . 'Test4_B.php', 17, 35, 14, 32],
            $path . 'Test1_B.php' => [2, $path . 'Test1_C.php', 8, 26, 8, 26],
            $path . 'Test2_A.php' => [2, $path . 'Test2_C.php', 8, 23, 8, 23],
            // the second foreach copy in Test2_C is not covered by the clone above and must not be lost
            $path . 'Test2_C.php' => [2, $path . 'Test2_A.php', 23, 37, 12, 26],
            $path . 'Test3_C.php' => [2, $path . 'Test3_C.php', 11, 24, 24, 37],
        ];
        $seen = [];
        foreach ($clones->clones() as $clone) {
            $foundFiles = $clone->files();
            /** @var CodeCloneFile $file1 */
            $file1 = current($foundFiles);
            /** @var CodeCloneFile $file2 */
            $file2 = next($foundFiles);
            self::assertArrayHasKey($file1->name(), $expectedResults, 'Unexpected clone head: ' . $file1->name());
            $expected = $expectedResults[$file1->name()];
            $seen[$file1->name()] = true;
            self::assertCount($expected[0], $foundFiles);
            self::assertSame($expected[2], $file1->startLine());
            self::assertSame($expected[3], $file1->endLine());
            self::assertSame($expected[1], $file2->name());
            self::assertSame($expected[4], $file2->startLine());
            self::assertSame($expected[5], $file2->endLine());
        }
        self::assertCount(5, $seen, 'Each expected clone must be reported exactly once');
    }

    #[DataProvider('strategyProvider')]
    public function testMethodsWithDifferentOperatorsAreNotClones(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '10',
            4 => '--min-tokens',
            5 => '20',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy->setConfig($config);
        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/SingleCharacterToken.php',
            ]
        );

        self::assertCount(0, $clones->clones());
    }

    /**
     * Math.php has div() and complex() with identical bodies (complex() has 40 lines of comments and attributes
     * before it),
     * Log/Math.php has them too, but its div() has a return type. The run of matching windows that starts at
     * div() in Math.php matches complex() in Log/Math.php first, then continues with windows that match other
     * places. Previously it was reported as one clone with the length of Math.php for both files
     * (Log/Math.php:92-254 in a file of 152 lines). Now the run is split where it stops matching its first
     * occurrence, and every occurrence gets the lines of its own tokens.
     */
    #[DataProvider('strategyProvider')]
    public function testEveryOccurrenceGetsItsOwnLinesWhenRunMatchesDifferentPlaces(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
        ];
        $strategy->setConfig(new StrategyConfiguration(new ArgumentsBuilder()->build($argv)));
        $logMath = __DIR__ . '/../Fixture/Log/Math.php';
        $math = __DIR__ . '/../Fixture/Math.php';

        $clones = new Detector($strategy)->copyPasteDetection([$logMath, $math]);

        // [first file, start, end, second file, start, end, lines, tokens, exact]
        $expected = [
            [$logMath, 92, 153, $math, 217, 278, 61, 308, true],
            [$math, 116, 176, $logMath, 92, 152, 60, 304, false],
            [$logMath, 32, 91, $logMath, 93, 152, 59, 299, true],
        ];
        $fileLines = [
            $logMath => count((array)file($logMath)),
            $math => count((array)file($math)),
        ];

        self::assertCount(3, $clones->clones());

        foreach ($clones->clones() as $index => $clone) {
            $files = $clone->files();
            self::assertCount(2, $files);
            /** @var CodeCloneFile $file1 */
            $file1 = current($files);
            /** @var CodeCloneFile $file2 */
            $file2 = next($files);

            self::assertSame(
                $expected[$index],
                [
                    $file1->name(),
                    $file1->startLine(),
                    $file1->endLine(),
                    $file2->name(),
                    $file2->startLine(),
                    $file2->endLine(),
                    $clone->numberOfLines(),
                    $clone->numberOfTokens(),
                    $clone->isExact(),
                ]
            );

            foreach ($files as $file) {
                // The end line is exclusive, so it can be at most one line after the last line of the file
                self::assertLessThanOrEqual($fileLines[$file->name()] + 1, $file->endLine());
            }
        }

        self::assertSame(180, $clones->numberOfDuplicatedLines());
        self::assertSame(61, $clones->largestSize());
        self::assertSame(60.0, $clones->averageSize());
    }

    /**
     * The run of matching windows in $c (p1..r2) first matches $a (p1..$v), but $a continues differently, and the
     * rest of the run (q1..r2) matches $d. The tail r1..r2 is shorter than --min-tokens, so no window of the run
     * starts there: previously the run was re-anchored only after the end of the first clone and r1..r2 were lost.
     */
    #[DataProvider('strategyProvider')]
    public function testTailOfRunShorterThanMinTokensIsNotLost(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-tokens',
            3 => '20',
            4 => '--min-lines',
            5 => '1',
        ];
        $strategy->setConfig(new StrategyConfiguration(new ArgumentsBuilder()->build($argv)));
        $shared = "q1();\nq2();\nq3();\nf(1);\n\$v;\n";
        $a = $this->createTempPhpFile("p1();\np2();\np3();\n" . $shared . "j1();\nj2();\n");
        $d = $this->createTempPhpFile($shared . "r1();\nr2();\nj3();\nj4();\n");
        $c = $this->createTempPhpFile("m1();\np1();\np2();\np3();\n" . $shared . "r1();\nr2();\n");

        try {
            $clones = new Detector($strategy)->copyPasteDetection([$a, $d, $c]);

            // [first file, start, end, second file, start, end, lines, tokens]
            self::assertSame(
                [
                    [$a, 3, 11, $c, 4, 12, 8, 31],
                    [$d, 3, 10, $c, 7, 14, 7, 27],
                ],
                $this->cloneSummaries($clones->clones())
            );
        } finally {
            @unlink($a);
            @unlink($d);
            @unlink($c);
        }
    }

    /**
     * As above, but $d has all of p1..r2 and its p1..$v is a copy of $a: the clone that covers the tail of the run
     * in $c must start where the copy in $d starts (p1), not at the window found for the tail.
     */
    #[DataProvider('strategyProvider')]
    public function testTailCloneStartsWhereItsFirstOccurrenceStarts(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-tokens',
            3 => '20',
            4 => '--min-lines',
            5 => '1',
        ];
        $strategy->setConfig(new StrategyConfiguration(new ArgumentsBuilder()->build($argv)));
        $shared = "p1();\np2();\np3();\nq1();\nq2();\nq3();\nf(1);\n\$v;\n";
        $a = $this->createTempPhpFile($shared . "j1();\nj2();\n");
        $d = $this->createTempPhpFile($shared . "r1();\nr2();\nj3();\nj4();\n");
        $c = $this->createTempPhpFile("m1();\n" . $shared . "r1();\nr2();\n");

        try {
            $clones = new Detector($strategy)->copyPasteDetection([$a, $d, $c]);

            // [first file, start, end, second file, start, end, lines, tokens]
            self::assertSame(
                [
                    [$d, 3, 13, $c, 4, 14, 10, 39],
                    [$a, 3, 11, $d, 3, 11, 8, 31],
                ],
                $this->cloneSummaries($clones->clones())
            );
        } finally {
            @unlink($a);
            @unlink($d);
            @unlink($c);
        }
    }

    /**
     * $x matches 20 tokens of the line in $h ("a();" .. "e();") and $y matches 23 tokens of the same line ("();" of
     * "d();" .. "i();"). Both clones have the same first occurrence lines, but different tokens: $x and $y share only
     * 7 tokens ("();e();"), so they are not clones of each other and must not be merged into one clone.
     */
    #[DataProvider('strategyProvider')]
    public function testMatchesOfDifferentTokensOnTheSameLinesAreNotMerged(AbstractStrategy $strategy): void
    {
        $argv = [
            1 => '.',
            2 => '--min-tokens',
            3 => '20',
            4 => '--min-lines',
            5 => '1',
        ];
        $strategy->setConfig(new StrategyConfiguration(new ArgumentsBuilder()->build($argv)));
        $h = $this->createTempPhpFile("a(); b(); c(); d(); e(); f(); g(); h(); i();\n");
        $x = $this->createTempPhpFile("x1();\na(); b(); c(); d(); e();\n");
        $y = $this->createTempPhpFile("y1();\ne(); f(); g(); h(); i();\n");

        try {
            $clones = new Detector($strategy)->copyPasteDetection([$h, $x, $y]);

            // [first file, start, end, second file, start, end, lines, tokens]
            self::assertSame(
                [
                    [$y, 3, 5, $h, 3, 4, 2, 23],
                    [$h, 3, 4, $x, 4, 5, 1, 20],
                ],
                $this->cloneSummaries($clones->clones())
            );
        } finally {
            @unlink($h);
            @unlink($x);
            @unlink($y);
        }
    }

    /**
     * @return array<int, array<int, AbstractStrategy>>
     */
    public static function strategyProvider(): array
    {
        // Build default config.
        $argv = [
            1 => '.',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);

        return [
            [new DefaultStrategy($config, new SuppressionGuard())],
        ];
    }

    /**
     * @return array<string, array<int, int|string>>
     */
    public static function suppressionFixturesProvider(): array
    {
        $path = __DIR__ . '/../Fixture/SuppressCase1/';

        return [
            'Method Scope' => [$path . 'Test1_method.php', 0, 0, 0, 0, 0],
            'Class Scope' => [$path . 'Test2_class.php', 1, 33, 41, 42, 50],
            'Complex Syntax' => [$path . 'Test3_complex.php', 0, 0, 0, 0, 0],
            'Mixed Content' => [$path . 'Test4_mixed.php', 1, 21, 30, 42, 51],
            'PHP 8.4 Hooks' => [$path . 'Test5_php84.php', 0, 0, 0, 0, 0],
        ];
    }

    private function createTempPhpFile(string $code): string
    {
        $file = tempnam(sys_get_temp_dir(), 'phpcpd_rk_');
        self::assertIsString($file);
        file_put_contents($file, "<?php\n\n" . $code);

        return $file;
    }

    /**
     * @param array<int, CodeClone> $clones
     *
     * @return array<int, array<int, int|string>>
     */
    private function cloneSummaries(array $clones): array
    {
        $summaries = [];

        foreach ($clones as $clone) {
            $summary = [];

            foreach ($clone->files() as $file) {
                $summary[] = $file->name();
                $summary[] = $file->startLine();
                $summary[] = $file->endLine();
            }

            $summary[] = $clone->numberOfLines();
            $summary[] = $clone->numberOfTokens();
            $summaries[] = $summary;
        }

        return $summaries;
    }
}
