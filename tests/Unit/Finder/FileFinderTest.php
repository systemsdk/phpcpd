<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Tests\Unit\Finder;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use SplFileInfo;
use Systemsdk\PhpCPD\Cli\Application;
use Systemsdk\PhpCPD\Finder\ExcludeFilterIterator;
use Systemsdk\PhpCPD\Finder\FileFinder;

use function chdir;
use function chmod;
use function file_put_contents;
use function function_exists;
use function getcwd;
use function is_dir;
use function is_link;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function posix_geteuid;
use function realpath;
use function rmdir;
use function str_replace;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class FileFinderTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/phpcpd_finder_' . uniqid('', true);
        mkdir($this->tempDir . '/.dotparent/project/.git', 0777, true);
        mkdir($this->tempDir . '/.dotparent/project/src/Sub', 0777, true);
        mkdir($this->tempDir . '/.dotparent/project/vendor/pkg', 0777, true);

        file_put_contents($this->tempDir . '/.dotparent/project/.git/ignored.php', '<?php');
        file_put_contents($this->tempDir . '/.dotparent/project/.hidden_allowed.php', '<?php');
        file_put_contents($this->tempDir . '/.dotparent/project/src/Alpha.php', '<?php');
        file_put_contents($this->tempDir . '/.dotparent/project/src/Beta.inc', '<?php');
        file_put_contents($this->tempDir . '/.dotparent/project/src/Notes.md', '# doc');
        file_put_contents($this->tempDir . '/.dotparent/project/src/Sub/Gamma.php', '<?php');
        file_put_contents($this->tempDir . '/.dotparent/project/vendor/pkg/Lib.php', '<?php');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeDirectory($this->tempDir);
    }

    public function testFindsFilesSkipsHiddenDirsDeduplicatesAndSorts(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        $finder = new FileFinder();

        $files = $finder->find(
            [$projectRoot, $projectRoot . '/src'],
            ['.php', '.inc'],
            ['vendor']
        );

        $expected = [
            (string)realpath($projectRoot . '/.hidden_allowed.php'),
            (string)realpath($projectRoot . '/src/Alpha.php'),
            (string)realpath($projectRoot . '/src/Beta.inc'),
            (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
        ];

        self::assertSame($expected, $files);
    }

    public function testEmptyExcludeReturnsAllMatchingFilesUntouched(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        $finder = new FileFinder();

        $files = $finder->find([$projectRoot], ['.php'], []);

        $expected = [
            (string)realpath($projectRoot . '/.hidden_allowed.php'),
            (string)realpath($projectRoot . '/src/Alpha.php'),
            (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
            (string)realpath($projectRoot . '/vendor/pkg/Lib.php'),
        ];

        self::assertSame($expected, $files);
    }

    public function testCrossPlatformExactSegmentParityWithLegacyFilterExcludedFiles(): void
    {
        $regexes = ExcludeFilterIterator::compileExcludeRegexes([
            '',
            '.',
            './',
            'Vendor',
            'tests/',
            'App\\Services\\',
            'C:\\Work\\Project\\Storage\\',
        ]);

        // Exact segment matches (both Unix '/' and Windows '\' file paths)
        self::assertTrue(ExcludeFilterIterator::isPathExcluded('/var/www/Vendor/FileA.php', $regexes));
        self::assertTrue(ExcludeFilterIterator::isPathExcluded('C:\\var\\www\\Vendor\\FileA.php', $regexes));
        self::assertTrue(ExcludeFilterIterator::isPathExcluded('Vendor/FileA.php', $regexes));
        self::assertTrue(ExcludeFilterIterator::isPathExcluded('/var/www/Vendor', $regexes));
        self::assertTrue(ExcludeFilterIterator::isPathExcluded('/var/www/tests/UnitTest.php', $regexes));
        self::assertTrue(ExcludeFilterIterator::isPathExcluded('C:\\Repo\\App\\Services\\Order.php', $regexes));
        self::assertTrue(ExcludeFilterIterator::isPathExcluded('C:\\Work\\Project\\Storage\\Cache.php', $regexes));

        // Non-matching sibling segments (must NOT trigger substring false positives)
        self::assertFalse(ExcludeFilterIterator::isPathExcluded('/var/www/Vendor2/FileA.php', $regexes));
        self::assertFalse(ExcludeFilterIterator::isPathExcluded('C:\\var\\www\\MyVendor\\FileA.php', $regexes));
        self::assertFalse(ExcludeFilterIterator::isPathExcluded('/var/www/tests_integration/UnitTest.php', $regexes));
        self::assertFalse(ExcludeFilterIterator::isPathExcluded('/var/www/App/ServicesExtra/Order.php', $regexes));
        self::assertFalse(ExcludeFilterIterator::isPathExcluded('C:\\Work\\Project\\Storage2\\Cache.php', $regexes));
    }

    public function testExcludesPathsWithRegexSpecialCharactersAndBracketsSafely(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        mkdir($projectRoot . '/src/Pages/[id]', 0777, true);
        mkdir($projectRoot . '/src/Pages/v1.0+beta(1)', 0777, true);
        file_put_contents($projectRoot . '/src/Pages/[id]/Show.php', '<?php');
        file_put_contents($projectRoot . '/src/Pages/v1.0+beta(1)/Index.php', '<?php');
        file_put_contents($projectRoot . '/src/Pages/Home.php', '<?php');

        $finder = new FileFinder();
        $files = $finder->find(
            [$projectRoot . '/src/Pages'],
            ['.php'],
            ['Pages/[id]', 'v1.0+beta(1)']
        );

        self::assertSame(
            [(string)realpath($projectRoot . '/src/Pages/Home.php')],
            $files
        );
    }

    public function testSupportsWildcardAndGlobstarPatternsInExcludesOutsideCwd(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        mkdir($projectRoot . '/modules/Auth/Tests', 0777, true);
        mkdir($projectRoot . '/modules/Auth/Src', 0777, true);
        mkdir($projectRoot . '/src/Generated', 0777, true);
        mkdir($projectRoot . '/src/Domain/Billing/Generated', 0777, true);
        mkdir($projectRoot . '/src/Domain/Billing/Generated2', 0777, true);
        mkdir($projectRoot . '/src/Legacy/Old/Deep', 0777, true);
        mkdir($projectRoot . '/src/Sub/DeepSkip', 0777, true);
        mkdir($projectRoot . '/Vendor1', 0777, true);
        mkdir($projectRoot . '/VendorPortal', 0777, true);

        file_put_contents($projectRoot . '/modules/Auth/Tests/AuthTest.php', '<?php');
        file_put_contents($projectRoot . '/modules/Auth/Src/AuthService.php', '<?php');
        file_put_contents($projectRoot . '/src/Generated/RootDto.php', '<?php');
        file_put_contents($projectRoot . '/src/Domain/Billing/Generated/DeepDto.php', '<?php');
        file_put_contents($projectRoot . '/src/Domain/Billing/Generated2/KeepDto.php', '<?php');
        file_put_contents($projectRoot . '/src/Legacy/Old/Deep/Deprecated.php', '<?php');
        file_put_contents($projectRoot . '/src/Sub/DeepSkip/Ignored.php', '<?php');
        file_put_contents($projectRoot . '/Vendor1/Skip.php', '<?php');
        file_put_contents($projectRoot . '/VendorPortal/Keep.php', '<?php');

        $finder = new FileFinder();
        $files = $finder->find(
            [$projectRoot],
            ['.php'],
            [
                'vendor',
                '.hidden_allowed.php',
                'modules/*/Tests',
                'src/**/Generated',
                '**/DeepSkip',
                'src/Legacy/**',
                'Vendor?',
            ]
        );

        $expected = [
            (string)realpath($projectRoot . '/VendorPortal/Keep.php'),
            (string)realpath($projectRoot . '/modules/Auth/Src/AuthService.php'),
            (string)realpath($projectRoot . '/src/Alpha.php'),
            (string)realpath($projectRoot . '/src/Domain/Billing/Generated2/KeepDto.php'),
            (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
        ];

        self::assertSame($expected, $files);
    }

    public function testSupportsDirectFilePathsAndFileGlobs(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        $finder = new FileFinder();

        $files = $finder->find(
            [
                $projectRoot . '/src/Alpha.php',
                $projectRoot . '/src/Notes.md',
                $projectRoot . '/src/Sub/*.php',
                $projectRoot . '/vendor/pkg/Lib.php',
            ],
            ['.php'],
            ['vendor']
        );

        $expected = [
            (string)realpath($projectRoot . '/src/Alpha.php'),
            (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
        ];

        self::assertSame($expected, $files);
    }

    public function testSupportsGlobstarAndNormalizedExcludeVariants(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        $finder = new FileFinder();

        $files = $finder->find(
            [$projectRoot . '/**/*.php'],
            ['.php'],
            ['./vendor/', 'src\\Sub\\']
        );

        $expected = [
            (string)realpath($projectRoot . '/src/Alpha.php'),
        ];

        self::assertSame($expected, $files);
    }

    public function testSupportsAbsolutePathSymlinkDirAndNestedFileInsideSymlinkExcludes(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        $externalDir = $this->tempDir . '/external_shared';
        mkdir($externalDir, 0777, true);
        file_put_contents($externalDir . '/KeepShared.php', '<?php');
        file_put_contents($externalDir . '/SkipShared.php', '<?php');

        $linkSub = $projectRoot . '/linked_sub';
        $linkExt = $projectRoot . '/linked_ext';
        symlink($projectRoot . '/src/Sub', $linkSub);
        symlink($externalDir, $linkExt);

        $finder = new FileFinder();
        $files = $finder->find(
            [$projectRoot],
            ['.php'],
            [
                (string)realpath($projectRoot . '/vendor'),
                'linked_sub',
                'src/Sub',
                'linked_ext/SkipShared.php',
            ]
        );

        $expected = [
            (string)realpath($projectRoot . '/.hidden_allowed.php'),
            (string)realpath($projectRoot . '/src/Alpha.php'),
            (string)realpath($externalDir . '/KeepShared.php'),
        ];

        self::assertSame($expected, $files);

        // Scanning an excluded symlink root directly must also return zero files
        self::assertSame([], $finder->find([$linkSub], ['.php'], ['linked_sub']));
    }

    public function testApplicationScansDirectFileArgumentsEndToEnd(): void
    {
        $application = new Application();
        $argv = [
            'phpcpd',
            'tests/Fixture/Math.php',
        ];

        ob_start();
        $exitCode = $application->run($argv);
        $output = (string)ob_get_clean();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Found 1 code clones', $output);
    }

    public function testHandlesLiteralBracketTargetsAndGlobstarOverBracketDirectories(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        mkdir($projectRoot . '/src/Pages/[id]/Deep', 0777, true);
        file_put_contents($projectRoot . '/src/Pages/[id]/Show.php', '<?php');
        file_put_contents($projectRoot . '/src/Pages/[id]/Deep/SubShow.php', '<?php');

        $finder = new FileFinder();

        // 1. Direct literal file containing [id]
        self::assertSame(
            [(string)realpath($projectRoot . '/src/Pages/[id]/Show.php')],
            $finder->find([$projectRoot . '/src/Pages/[id]/Show.php'], ['.php'])
        );

        // 2. Direct literal directory containing [id]
        self::assertSame(
            [
                (string)realpath($projectRoot . '/src/Pages/[id]/Deep/SubShow.php'),
                (string)realpath($projectRoot . '/src/Pages/[id]/Show.php'),
            ],
            $finder->find([$projectRoot . '/src/Pages/[id]'], ['.php'])
        );

        // 3. Globstar target traversing through [id] directory
        self::assertSame(
            [
                (string)realpath($projectRoot . '/src/Alpha.php'),
                (string)realpath($projectRoot . '/src/Pages/[id]/Deep/SubShow.php'),
                (string)realpath($projectRoot . '/src/Pages/[id]/Show.php'),
                (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
            ],
            $finder->find([$projectRoot . '/src/**/*.php'], ['.php'])
        );
    }

    public function testPreventsInfiniteLoopsOnCyclicSymlinksAndIgnoresDanglingSymlinks(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        mkdir($projectRoot . '/cycle_a', 0777, true);
        mkdir($projectRoot . '/cycle_b', 0777, true);
        file_put_contents($projectRoot . '/cycle_a/One.php', '<?php');
        file_put_contents($projectRoot . '/cycle_b/Two.php', '<?php');

        // Self/ancestor loops and mutual 2-node cycle
        symlink($projectRoot, $projectRoot . '/src/loop_root');
        symlink($projectRoot . '/src', $projectRoot . '/src/Sub/loop_src');
        symlink($projectRoot . '/cycle_b', $projectRoot . '/cycle_a/to_b');
        symlink($projectRoot . '/cycle_a', $projectRoot . '/cycle_b/to_a');

        // Dangling symlinks
        symlink($projectRoot . '/does_not_exist.php', $projectRoot . '/src/dangling_file.php');
        symlink($projectRoot . '/does_not_exist_dir', $projectRoot . '/src/dangling_dir');

        $finder = new FileFinder();
        $files = $finder->find([$projectRoot], ['.php'], ['vendor', '.hidden_allowed.php']);

        $expected = [
            (string)realpath($projectRoot . '/cycle_a/One.php'),
            (string)realpath($projectRoot . '/cycle_b/Two.php'),
            (string)realpath($projectRoot . '/src/Alpha.php'),
            (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
        ];

        self::assertSame($expected, $files);
    }

    public function testSupportsDirectoryGlobsWindowsBackslashesAndNormalizedSlashes(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        mkdir($projectRoot . '/modules/User/Application', 0777, true);
        mkdir($projectRoot . '/modules/Billing/Application', 0777, true);
        mkdir($projectRoot . '/src/Controller', 0777, true);
        mkdir($projectRoot . '/src/Http/Api/Controller', 0777, true);

        file_put_contents($projectRoot . '/modules/User/Application/Handler.php', '<?php');
        file_put_contents($projectRoot . '/modules/Billing/Application/Invoice.php', '<?php');
        file_put_contents($projectRoot . '/modules/RootLoose.php', '<?php');
        file_put_contents($projectRoot . '/src/Controller/RootCtrl.php', '<?php');
        file_put_contents($projectRoot . '/src/Http/Api/Controller/ApiCtrl.php', '<?php');

        $finder = new FileFinder();

        // Directory glob ('modules/*/Application'), trailing-slash dir glob ('modules/*/'),
        // and 0-or-more globstar ('src/**/Controller/*.php')
        $files = $finder->find(
            [
                '',
                '///nonexistent_target_xyz',
                $projectRoot . '/nonexistent/**/*.php',
                $projectRoot . '/modules/*/Application',
                $projectRoot . '/src/**/Controller/*.php',
                str_replace('/', '\\', $projectRoot . '/src/Sub'),
            ],
            ['.php'],
            ['', '.', './', '/', '///', 'Billing//Application', 'src/./Sub///']
        );

        $expected = [
            (string)realpath($projectRoot . '/modules/User/Application/Handler.php'),
            (string)realpath($projectRoot . '/src/Controller/RootCtrl.php'),
            (string)realpath($projectRoot . '/src/Http/Api/Controller/ApiCtrl.php'),
        ];

        self::assertSame($expected, $files);

        // Trailing slash on wildcard ('modules/*/') must match only directories, skipping 'RootLoose.php'
        self::assertSame(
            [
                (string)realpath($projectRoot . '/modules/Billing/Application/Invoice.php'),
                (string)realpath($projectRoot . '/modules/User/Application/Handler.php'),
            ],
            $finder->find([$projectRoot . '/modules/*/'], ['.php'])
        );

        // Degenerate-only exclude list compiles to empty array and empty suffixes matches all files
        self::assertSame([], ExcludeFilterIterator::compileExcludeRegexes(['', '.', './', '/', '///', './.']));
        self::assertSame('src/Sub', ExcludeFilterIterator::normalizePath('src/Sub/.'));
        self::assertCount(1, ExcludeFilterIterator::compileExcludeRegexes(['**', '***', '**/**']));
        self::assertCount(3, $finder->find([$projectRoot . '/src'], [], ['Sub', 'Pages', 'Controller', 'Http']));
    }

    public function testSupportsCwdRelativeWildcardsAndAllReadmeTargetPatterns(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        mkdir($projectRoot . '/Controller', 0777, true);
        mkdir($projectRoot . '/src/Controller', 0777, true);
        mkdir($projectRoot . '/src/Http/Api/Controller', 0777, true);
        mkdir($projectRoot . '/modules/User/Application/Command/CreateUser', 0777, true);
        mkdir($projectRoot . '/modules/Billing/Infrastructure', 0777, true);
        mkdir($projectRoot . '/config', 0777, true);

        file_put_contents($projectRoot . '/RootEntry.php', '<?php');
        file_put_contents($projectRoot . '/RootModule.module', '<?php');
        file_put_contents($projectRoot . '/Controller/TopCtrl.php', '<?php');
        file_put_contents($projectRoot . '/src/Kernel.php', '<?php');
        file_put_contents($projectRoot . '/src/autoload_static.php', '<?php');
        file_put_contents($projectRoot . '/src/Sub/autoload_static.php', '<?php');
        file_put_contents($projectRoot . '/src/Controller/SrcCtrl.php', '<?php');
        file_put_contents($projectRoot . '/src/Http/Api/Controller/ApiCtrl.php', '<?php');
        file_put_contents($projectRoot . '/modules/User/Application/Command/CreateUser/Handler.php', '<?php');
        file_put_contents($projectRoot . '/modules/Billing/Infrastructure/Repo.php', '<?php');
        file_put_contents($projectRoot . '/config/routes.php', '<?php');

        $previousCwd = (string)getcwd();
        chdir($projectRoot);

        try {
            $finder = new FileFinder();

            // 1. Exact readme.md wildcard example: "src/**/Controller/*.php" + "modules/*/Application" (deeply nested)
            self::assertSame(
                [
                    (string)realpath($projectRoot . '/modules/User/Application/Command/CreateUser/Handler.php'),
                    (string)realpath($projectRoot . '/src/Controller/SrcCtrl.php'),
                    (string)realpath($projectRoot . '/src/Http/Api/Controller/ApiCtrl.php'),
                ],
                $finder->find(['src/**/Controller/*.php', 'modules/*/Application'], ['.php'])
            );

            // 2. CWD-level '*.php' (skips hidden '.hidden_allowed.php') vs explicit '.*.php'
            self::assertSame(
                [(string)realpath($projectRoot . '/RootEntry.php')],
                $finder->find(['*.php'], ['.php'])
            );
            self::assertSame(
                [(string)realpath($projectRoot . '/.hidden_allowed.php')],
                $finder->find(['.*.php'], ['.php'])
            );

            // 3. Leading '**/' from CWD ('**/Controller/*.php') matches both depth 0 ('Controller/') and deep paths
            self::assertSame(
                [
                    (string)realpath($projectRoot . '/Controller/TopCtrl.php'),
                    (string)realpath($projectRoot . '/src/Controller/SrcCtrl.php'),
                    (string)realpath($projectRoot . '/src/Http/Api/Controller/ApiCtrl.php'),
                ],
                $finder->find(['**/Controller/*.php'], ['.php'])
            );

            // 4. Standalone '**' and '**/*.module' from CWD + multiple suffixes (.php, .inc, .module from readme.md)
            self::assertSame(
                [(string)realpath($projectRoot . '/RootModule.module')],
                $finder->find(['**'], ['.module'])
            );
            self::assertSame(
                [
                    (string)realpath($projectRoot . '/RootModule.module'),
                    (string)realpath($projectRoot . '/src/Beta.inc'),
                ],
                $finder->find(['.'], ['.inc', '.module'], ['vendor'])
            );

            // 5. readme.md exclude example #4: relative file 'src/Kernel.php' + exact filename 'autoload_static.php'
            self::assertSame(
                [
                    (string)realpath($projectRoot . '/config/routes.php'),
                    (string)realpath($projectRoot . '/src/Alpha.php'),
                    (string)realpath($projectRoot . '/src/Controller/SrcCtrl.php'),
                    (string)realpath($projectRoot . '/src/Http/Api/Controller/ApiCtrl.php'),
                    (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
                ],
                $finder->find(
                    ['src', 'config/routes.php'],
                    ['.php'],
                    ['src/Kernel.php', 'autoload_static.php']
                )
            );
        } finally {
            chdir($previousCwd);
        }
    }

    public function testSupportsQuestionMarkMixedGlobsTrailingGlobstarsAndDegenerateTargets(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        mkdir($projectRoot . '/src/Api/V1', 0777, true);
        mkdir($projectRoot . '/src/Api/V2', 0777, true);
        mkdir($projectRoot . '/src/Api/V10', 0777, true);
        mkdir($projectRoot . '/src/Pages/[id]', 0777, true);

        file_put_contents($projectRoot . '/src/Api/V1/OrderCreateService.php', '<?php');
        file_put_contents($projectRoot . '/src/Api/V2/OrderCancelService.php', '<?php');
        file_put_contents($projectRoot . '/src/Api/V2/.OrderHiddenService.php', '<?php');
        file_put_contents($projectRoot . '/src/Api/V10/OrderLegacyService.php', '<?php');
        file_put_contents($projectRoot . '/src/Pages/[id]/Edit.php', '<?php');

        $finder = new FileFinder();

        // 1. Single-char '?' + partial '*' segment ('V?/Order*Service.php') skips V10 and hidden dot-file
        self::assertSame(
            [
                (string)realpath($projectRoot . '/src/Api/V1/OrderCreateService.php'),
                (string)realpath($projectRoot . '/src/Api/V2/OrderCancelService.php'),
            ],
            $finder->find([$projectRoot . '/src/Api/V?/Order*Service.php'], ['.php'])
        );

        // 2. Wildcards combined with literal '[id]' directory both in base and after '**'
        self::assertSame(
            [(string)realpath($projectRoot . '/src/Pages/[id]/Edit.php')],
            $finder->find([$projectRoot . '/src/Pages/[id]/*.php'], ['.php'])
        );
        self::assertSame(
            [(string)realpath($projectRoot . '/src/Pages/[id]/Edit.php')],
            $finder->find([$projectRoot . '/src/**/Pages/[id]/*.php'], ['.php'])
        );

        // 3. Mixed file + directory wildcard 'src/*' (scans matched dirs including dot-files inside them),
        //    vs file glob 'src/**/*.php' (skips dot-prefixed filenames), trailing 'src/**', and collapsed '**/**/***'
        self::assertSame(
            [
                (string)realpath($projectRoot . '/src/Alpha.php'),
                (string)realpath($projectRoot . '/src/Api/V1/OrderCreateService.php'),
                (string)realpath($projectRoot . '/src/Api/V10/OrderLegacyService.php'),
                (string)realpath($projectRoot . '/src/Api/V2/.OrderHiddenService.php'),
                (string)realpath($projectRoot . '/src/Api/V2/OrderCancelService.php'),
                (string)realpath($projectRoot . '/src/Pages/[id]/Edit.php'),
                (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
            ],
            $finder->find([$projectRoot . '/src/*'], ['.php'])
        );
        self::assertCount(6, $finder->find([$projectRoot . '/src/**/*.php'], ['.php']));
        self::assertCount(7, $finder->find([$projectRoot . '/src/**'], ['.php']));
        self::assertSame(
            [
                (string)realpath($projectRoot . '/src/Api/V1/OrderCreateService.php'),
                (string)realpath($projectRoot . '/src/Api/V2/.OrderHiddenService.php'),
                (string)realpath($projectRoot . '/src/Api/V2/OrderCancelService.php'),
            ],
            $finder->find([$projectRoot . '/src/*//**/**/V?/**'], ['.php'])
        );
        self::assertSame(
            [
                (string)realpath($projectRoot . '/src/Api/V1/OrderCreateService.php'),
                (string)realpath($projectRoot . '/src/Api/V2/OrderCancelService.php'),
            ],
            $finder->find([$projectRoot . '/src/*//**/**/V?/**/*.php'], ['.php'])
        );

        // 4. Degenerate backslash-only, root-anchored nonexistent glob, and Windows drive-letter glob
        self::assertSame(
            [],
            $finder->find(['\\\\\\', '/nonexistent_phpcpd_root_xyz_*', 'Z:/*.php'], ['.php'])
        );
    }

    public function testExcludesWildcardBaseAndSymlinksPointingToExcludedTargets(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        $linkToVendor = $projectRoot . '/src/allowed_alias';
        symlink($projectRoot . '/vendor', $linkToVendor);

        $finder = new FileFinder();

        // 1. Wildcard whose base directory is directly excluded ('vendor/**/*.php')
        self::assertSame([], $finder->find([$projectRoot . '/vendor/**/*.php'], ['.php'], ['vendor']));

        // 2. Direct target and wildcard target via symlink whose realpath is excluded
        self::assertSame([], $finder->find([$linkToVendor], ['.php'], ['vendor']));
        self::assertSame([], $finder->find([$linkToVendor . '/**/*.php'], ['.php'], ['vendor']));

        // 3. Traversal inside 'src' prunes 'src/allowed_alias' because its realpath matches 'vendor'
        self::assertSame(
            [
                (string)realpath($projectRoot . '/src/Alpha.php'),
                (string)realpath($projectRoot . '/src/Sub/Gamma.php'),
            ],
            $finder->find([$projectRoot . '/src'], ['.php'], ['vendor'])
        );
    }

    public function testSkipsUnreadableDirectoriesAndSupportsCliWildcardTargetsEndToEnd(): void
    {
        $projectRoot = $this->tempDir . '/.dotparent/project';
        $lockedDir = $projectRoot . '/locked_dir';
        mkdir($lockedDir, 0777, true);
        file_put_contents($lockedDir . '/Secret.php', '<?php');

        $finder = new FileFinder();

        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            chmod($lockedDir, 0000);

            try {
                self::assertSame([], $finder->find([$lockedDir], ['.php']));
                self::assertSame([], $finder->find([$lockedDir . '/*.php'], ['.php']));
            } finally {
                chmod($lockedDir, 0777);
            }
        }

        // End-to-end CLI wildcard target: matches both tests/Fixture/Math.php and tests/Fixture/Log/Math.php,
        // and '--exclude=Log' prunes tests/Fixture/Log/Math.php leaving only tests/Fixture/Math.php
        $application = new Application();
        ob_start();
        $exitCode = $application->run([
            'phpcpd',
            '--exclude=Log',
            'tests/Fixture/**/Math.php',
        ]);
        $output = (string)ob_get_clean();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Found 1 code clones', $output);
    }

    private function removeDirectory(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }

        if (!is_dir($dir)) {
            return;
        }

        @chmod($dir, 0777);
        $iterator = new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            $itemPath = $item->getPathname();

            if (is_link($itemPath) || !$item->isDir()) {
                @unlink($itemPath);

                continue;
            }

            $this->removeDirectory($itemPath);
        }

        @rmdir($dir);
    }
}
