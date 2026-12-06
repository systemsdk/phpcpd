<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Systemsdk\PhpCPD\Cli\ArgumentsBuilder;
use Systemsdk\PhpCPD\CodeCloneFile;
use Systemsdk\PhpCPD\Detector\Detector;
use Systemsdk\PhpCPD\Detector\Strategy\DefaultStrategy;
use Systemsdk\PhpCPD\Detector\Strategy\StrategyConfiguration;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTreeStrategy;
use Systemsdk\PhpCPD\Detector\SuppressionGuard;

final class SuffixTreeTest extends TestCase
{
    public function testEditDistanceAndValue5WithSuffixtreeReturnsClones(): void
    {
        $argv = [
            1 => '.',
            2 => '--edit-distance',
            3 => '5',
            4 => '--min-tokens',
            5 => '60',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/editdistance1.php',
                __DIR__ . '/../Fixture/editdistance2.php',
            ],
        );

        $clones = $clones->clones();
        self::assertCount(1, $clones);
        // The 5 allowed edits are used up on lines 14-15 / 12-13, so the clone ends with the closing "}"
        // (editdistance1.php:26 / editdistance2.php:24): "$a = 10;" vs "foo();" would need 3 more edits.
        self::assertEquals(24, $clones[0]->numberOfLines());
        self::assertEquals(174, $clones[0]->numberOfTokens());

        // let's check files
        $files = $clones[0]->files();
        self::assertCount(2, $files);
        self::assertArrayHasKey(__DIR__ . '/../Fixture/editdistance1.php:3', $files);
        self::assertArrayHasKey(__DIR__ . '/../Fixture/editdistance2.php:3', $files);
        $file1 = $files[__DIR__ . '/../Fixture/editdistance1.php:3'];
        self::assertSame(3, $file1->startLine());
        // head must keep its own length, not the (longer) length of the other occurrence
        self::assertSame(27, $file1->endLine());
        $file2 = $files[__DIR__ . '/../Fixture/editdistance2.php:3'];
        self::assertSame(3, $file2->startLine());
        // other occurrence must use its own length and include the closing "}" on line 24
        self::assertSame(25, $file2->endLine());
    }

    public function testNoEditDistanceWithRabinkarpReturnsNoClones(): void
    {
        $argv = [
            1 => '.',
            2 => '--min-tokens',
            3 => '110',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy = new DefaultStrategy($config, new SuppressionGuard());

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/editdistance1.php',
                __DIR__ . '/../Fixture/editdistance2.php',
            ],
        );

        $clones = $clones->clones();
        self::assertCount(0, $clones);
    }

    public function testNoEditDistanceWithSuffixtreeReturnsNoClones(): void
    {
        $argv = [
            1 => '.',
            2 => '--min-tokens',
            3 => '110',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/editdistance1.php',
                __DIR__ . '/../Fixture/editdistance2.php',
            ],
        );

        $clones = $clones->clones();
        self::assertCount(0, $clones);
    }

    public function testNoEditDistanceWithSuffixtreeReturns1Clone(): void
    {
        $argv = [
            1 => '.',
            2 => '--min-tokens',
            3 => '30',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/Math.php',
            ],
        );

        $clones = $clones->clones();
        self::assertCount(1, $clones);

        // let's check clone
        $clone = $clones[0];
        self::assertEquals(60, $clone->numberOfLines());
        self::assertEquals(304, $clone->numberOfTokens());
        $files = $clone->files();
        self::assertCount(2, $files);
        self::assertArrayHasKey(__DIR__ . '/../Fixture/Math.php:116', $files);
        self::assertArrayHasKey(__DIR__ . '/../Fixture/Math.php:217', $files);
        $file1 = $files[__DIR__ . '/../Fixture/Math.php:116'];
        self::assertEquals(__DIR__ . '/../Fixture/Math.php', $file1->name());
        self::assertEquals(116, $file1->startLine());
        $file2 = $files[__DIR__ . '/../Fixture/Math.php:217'];
        self::assertEquals(__DIR__ . '/../Fixture/Math.php', $file2->name());
        self::assertEquals(217, $file2->startLine());
        // method body ends with "}" on line 276 (end line is exclusive)
        self::assertEquals(277, $file2->endLine());
    }

    public function testNoEditDistanceWithSuffixtreeReturns2Clones(): void
    {
        $argv = [
            1 => '.',
            2 => '--min-tokens',
            3 => '30',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/editdistance1.php',
                __DIR__ . '/../Fixture/editdistance2.php',
            ],
        );

        $clones = $clones->clones();
        self::assertCount(2, $clones);

        // Both clones have the same number of lines, so locate them by head position instead of by order
        $firstClone = null;
        $secondClone = null;
        foreach ($clones as $clone) {
            $cloneFiles = $clone->files();
            if (isset($cloneFiles[__DIR__ . '/../Fixture/editdistance1.php:3'])) {
                $firstClone = $clone;
            } elseif (isset($cloneFiles[__DIR__ . '/../Fixture/editdistance1.php:15'])) {
                $secondClone = $clone;
            }
        }
        self::assertNotNull($firstClone);
        self::assertNotNull($secondClone);

        // let's check first clone
        self::assertEquals(12, $firstClone->numberOfLines());
        self::assertEquals(61, $firstClone->numberOfTokens());
        $files = $firstClone->files();
        self::assertCount(2, $files);
        self::assertArrayHasKey(__DIR__ . '/../Fixture/editdistance1.php:3', $files);
        self::assertArrayHasKey(__DIR__ . '/../Fixture/editdistance2.php:3', $files);
        $file1 = $files[__DIR__ . '/../Fixture/editdistance1.php:3'];
        self::assertEquals(__DIR__ . '/../Fixture/editdistance1.php', $file1->name());
        self::assertEquals(3, $file1->startLine());
        $file2 = $files[__DIR__ . '/../Fixture/editdistance2.php:3'];
        self::assertEquals(__DIR__ . '/../Fixture/editdistance2.php', $file2->name());
        self::assertEquals(3, $file2->startLine());
        self::assertEquals(13, $file2->endLine());

        // let's check second clone
        self::assertEquals(12, $secondClone->numberOfLines());
        self::assertEquals(100, $secondClone->numberOfTokens());
        $files = $secondClone->files();
        self::assertCount(2, $files);
        self::assertArrayHasKey(__DIR__ . '/../Fixture/editdistance1.php:15', $files);
        self::assertArrayHasKey(__DIR__ . '/../Fixture/editdistance2.php:13', $files);
        $file1 = $files[__DIR__ . '/../Fixture/editdistance1.php:15'];
        self::assertEquals(__DIR__ . '/../Fixture/editdistance1.php', $file1->name());
        self::assertEquals(15, $file1->startLine());
        $file2 = $files[__DIR__ . '/../Fixture/editdistance2.php:13'];
        self::assertEquals(__DIR__ . '/../Fixture/editdistance2.php', $file2->name());
        self::assertEquals(13, $file2->startLine());
        // includes the closing "}" on line 24 (end line is exclusive)
        self::assertEquals(25, $file2->endLine());
    }

    public function testPhp84HooksIsOk(): void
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
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());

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
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());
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

    public function testSuppressionCase2Scenarios(): void
    {
        $argv = [
            1 => '.',
            2 => '--min-lines',
            3 => '13',
            4 => '--min-tokens',
            5 => '15',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());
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

    public function testCloneTouchingAnotherCloneInOneLineIsNotLost(): void
    {
        $argv = [
            1 => '.',
            2 => '--edit-distance',
            3 => '5',
            4 => '--fuzzy',
        ];
        $arguments = new ArgumentsBuilder()->build($argv);
        $config = new StrategyConfiguration($arguments);
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());
        $path = __DIR__ . '/../Fixture/SuppressCase2/';
        $clones = new Detector($strategy)->copyPasteDetection([
            $path . 'Test2_A.php',
            $path . 'Test2_C.php',
        ])->clones();

        self::assertCount(2, $clones);
        // the approximate clone ends on line 23 of Test2_C ...
        $files = $clones[0]->files();
        self::assertArrayHasKey($path . 'Test2_A.php:8', $files);
        self::assertArrayHasKey($path . 'Test2_C.php:8', $files);
        self::assertSame(24, $files[$path . 'Test2_C.php:8']->endLine());
        // ... where the second foreach copy starts: sharing one line is not an overlap, the copy must be kept
        $files = $clones[1]->files();
        self::assertCount(2, $files);
        self::assertArrayHasKey($path . 'Test2_C.php:23', $files);
        self::assertSame(37, $files[$path . 'Test2_C.php:23']->endLine());
        self::assertArrayHasKey($path . 'Test2_A.php:12', $files);
        self::assertSame(26, $files[$path . 'Test2_A.php:12']->endLine());
    }

    public function testMethodsWithDifferentOperatorsAreNotClones(): void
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
        $strategy = new SuffixTreeStrategy($config, new SuppressionGuard());

        $clones = new Detector($strategy)->copyPasteDetection(
            [
                __DIR__ . '/../Fixture/SingleCharacterToken.php',
            ],
        );

        $clones = $clones->clones();
        self::assertCount(0, $clones);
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
}
