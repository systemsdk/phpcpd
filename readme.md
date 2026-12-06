# PHP Copy/Paste Detector (PHPCPD)
An enterprise-grade static analysis tool for detecting code duplication in modern PHP applications.

`phpcpd` analyzes your PHP source code to find structurally identical clones, helping your team reduce technical debt, enforce DRY (Don't Repeat Yourself) principles, and maintain high architectural standards.

Optimized for modern workflows, this tool provides seamless integration with CI/CD pipelines, GitHub Code Scanning (SARIF), and enterprise reporting systems.

Note: This repository is an actively maintained, heavily upgraded continuation of the abandoned [sebastianbergmann/phpcpd](https://github.com/sebastianbergmann/phpcpd). It has been re-architected with a **zero-dependency runtime** to meet the strict demands of enterprise environments and modern PHP 8.4+ standards.

[![PHP Copy/Paste Detector](https://github.com/systemsdk/phpcpd/actions/workflows/ci.yml/badge.svg)](https://github.com/systemsdk/phpcpd/actions/workflows/ci.yml)
[![Coverage Status](https://coveralls.io/repos/github/systemsdk/phpcpd/badge.svg)](https://coveralls.io/github/systemsdk/phpcpd)
[![License](https://img.shields.io/badge/license-BSD-blue.svg)](LICENSE)

[Source code](https://github.com/systemsdk/phpcpd.git)

## Requirements

* **PHP 8.4** or later
* Standard PHP extensions: `ext-dom` and `ext-mbstring` (enabled by default in standard PHP installations)

## Installation

### Composer (Recommended)
The preferred method to install `phpcpd` is as a development-time dependency using [Composer](https://getcomposer.org/):

```bash
composer require --dev systemsdk/phpcpd
```

### Standalone PHAR (Manual Installation)
If you prefer not to manage this tool via Composer, you can download the standalone [PHP Archive (PHAR)](https://php.net/phar) — a self-contained, zero-dependency executable archive.

1. Download the latest `phpcpd.phar` (or `phpcpd-latest.phar`) from the [Releases page](https://github.com/systemsdk/phpcpd/tree/master/releases).
2. Make the archive executable and keep it in your project root or move it into your global `$PATH`:

```bash
chmod +x phpcpd.phar
# Run locally:
./phpcpd.phar --version
# Or install globally:
sudo mv phpcpd.phar /usr/local/bin/phpcpd
```

## Usage example
```bash
$ ./vendor/bin/phpcpd --fuzzy --verbose src tests
Copy/Paste Detector 9.3.0
 458/458 [==============================>] 100% Loading & Processing
Found 1 code clones with 17 duplicated lines in 1 files:

  - /var/www/html/tests/Application/Identity/Transport/Controller/Api/V1/ApiKeyControllerTest.php:138-155 (17 lines) [inconsistent]
    /var/www/html/tests/Application/Identity/Transport/Controller/Api/V1/ApiKeyControllerTest.php:163-180

    public function testThatFindOneActionForRootUserReturnsSuccessResponse(): void
    {
        $client = $this->getTestClient('john-root', 'password-root');

        $resource = static::getContainer()->get(ApiKeyResource::class);
        $apiKeyEntity = $resource->findOneBy([
            'description' => 'ApiKey Description: api',
        ]);
        self::assertInstanceOf(ApiKey::class, $apiKeyEntity);

        $client->request('GET', static::$baseUrl . '/' . $apiKeyEntity->getId());
        $response = $client->getResponse();
        $content = $response->getContent();
        self::assertNotFalse($content);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), "Response:\n" . $response);
        $responseData = JSON::decode($content, true);
        $this->checkBasicFieldsInResponse($responseData);

0.05% duplicated lines out of 32210 total lines of code.
Average code clone size is 17 lines, the largest code clone has 17 lines

ℹ️  Note: 1 clone(s) (38 lines) were suppressed by #[SuppressCpd] attribute(s).

Time: 00:00.373, Memory: 10.00 MB
```

### Selecting Targets (Directories, Individual Files, and Globs)
`phpcpd` accepts any combination of directories, individual file paths, and wildcard (`*`, `**`) patterns as scan targets:

```bash
# Scan multiple directories
./vendor/bin/phpcpd src tests

# Scan specific individual files directly
./vendor/bin/phpcpd src/Service/OrderService.php src/Service/InvoiceService.php

# Mix directories and individual files
./vendor/bin/phpcpd src config/routes.php bootstrap/app.php

# Scan using wildcards (*) and recursive globstar (**) patterns
# Tip: Quote glob patterns so phpcpd expands '**' consistently across all shells
./vendor/bin/phpcpd "src/**/Controller/*.php" "modules/*/Application"

# Scan additional file extensions alongside .php
./vendor/bin/phpcpd --suffix .php --suffix .inc --suffix .module src

# Run via the standalone PHAR archive
php phpcpd.phar --fuzzy --verbose src tests
```

## Configuration
Instead of passing multiple arguments via the command line, `phpcpd` supports a fluent PHP configuration builder. This allows you to define your analysis rules cleanly, keep your CI/CD pipelines readable, and version-control your settings.

To set up your configuration:

1. Copy the [`phpcpd.config.php.dist`](https://github.com/systemsdk/phpcpd/blob/master/phpcpd.config.php.dist) template into the root directory of your project as `phpcpd.config.php`.
2. Adjust the target paths, algorithms, thresholds, exclusions, and report formats to suit your project:

```php
<?php

declare(strict_types=1);

use Systemsdk\PhpCPD\Config\Config;

return Config::make()
    ->withDirectories(['src', 'tests', 'config/routes.php'])
    ->withSuffixes(['.php'])
    ->exclude([
        'vendor',
        'tests/Fixtures',
    ])
    ->withMinLines(5)
    ->withMinTokens(100)
    ->useRabinKarpAlgorithm()
    ->withFuzzy(true);
```

By default, running `./vendor/bin/phpcpd` (with no arguments) automatically locates `phpcpd.config.php` in the current working directory.

**CLI Override Rules:**
* **Scan targets:** Passing directories or files on the CLI replaces `->withDirectories([...])` for that run.
* **Single-value options** (such as `--min-lines`, `--algorithm`, `--max-percentage`, or `--log-sarif`): CLI values override the configuration file.
* **Repeatable options** (`--exclude` and `--suffix`): CLI values are appended to the list configured in `phpcpd.config.php`.

## Suppressing False Positives
You can tell PHPCPD to ignore specific parts of your code using the `#[SuppressCpd]` attribute. This is particularly useful for generated code, large arrays, or boilerplate methods where duplication is intentional or unavoidable.

To use it, simply add the `#[SuppressCpd]` attribute directly above the class, method, or function you want to exclude from the analysis:

```php
use Systemsdk\PhpCPD\Attributes\SuppressCpd;

// 1. Suppress an entire class
#[SuppressCpd]
class LegacyDataFixtures
{
    // All methods and properties inside this class will be ignored
}

// 2. Suppress a specific method
class ReportGenerator
{
    #[SuppressCpd]
    public function generateBoilerplate(): void
    {
        // This specific method will be ignored, but the rest of the class is analyzed
    }
}

// 3. Suppress a standalone function
#[SuppressCpd]
function globalHelperFunction() {
    // ...
}
```

Note: For transparency and enterprise auditing, `phpcpd` tracks all suppressed clones. The total number of suppressed instances and lines is printed in the CLI output and recorded in the PMD-CPD XML (HTML) and JSON reports.

## Advanced Suffix Tree Engine

`phpcpd` features a completely overhauled, highly optimized **Suffix Tree** algorithm designed for deep structural analysis and Type-3 fuzzy clone detection.

Unlike traditional sliding-window approaches, the Suffix Tree builds a global graph of the entire project, naturally discovering the absolute longest common substrings and clustering identical code blocks into single nodes.

**Under-the-Hood Optimizations:**
* **Zero Memory Bloat & No Collisions:** The engine utilizes PHP native arrays instead of complex objects, completely eliminating hash collisions, achieving zero memory bloat, and boosting baseline performance by up to 17%.
* **O(N) "Fast Path" for Exact Matches:** When running with `--edit-distance=0`, the engine completely bypasses heavy O(N²) Levenshtein distance matrices. It uses direct token-by-token comparison, delivering a 90%+ speedup on highly dense mathematical files.
* **Early Scanning Cutoff:** The tree traversal is mathematically constrained by your `--min-tokens` limit. If a branch has fewer remaining tokens than the required minimum, the engine immediately halts the evaluation, reducing execution time by up to 40% even during deep fuzzy analysis.
* **Character-Level Precision:** Single-character primitive tokens (like `+`, `*`, `=`, `{`) are strictly captured via their ASCII values. This guarantees flawless structural comparison and eliminates false positives between methods that share the same skeleton but use different logic or math.

**Overlapping clones (both algorithms):** Before the report is printed, clones are filtered from the largest to the smallest, and a copy whose lines are already covered by a larger reported clone is dropped, so the same code is not reported twice. Line ranges are end-exclusive (`3-27 (24 lines)` means lines 3–26). Two clones that only share one boundary line (one ends and the next one starts on the same line, e.g. `} foreach (...) {`) are both kept. Known limitations:
* A smaller clone that partially overlaps a larger one is not trimmed, it is dropped as a whole. Its few extra lines are not reported (e.g. the tail of an approximate clone found with `--edit-distance`), unless only one of its copies is uncovered: such a copy is still reported, paired with an already reported copy.
* Filtering is greedy, so reporting one clone can in rare cases hide a smaller overlapping one.
* With `--edit-distance > 0`, an approximate clone may end inside the first statement of the following code (the allowed edits are spent on it), so two copies of a repeated block in the same file can share one line.

## HTML Report
`phpcpd` supports generating visual HTML reports for easier analysis of duplicated code. To utilize this feature, you must have the [Xalan](https://xalan.apache.org/) XSLT processor installed on your local machine or within your Docker environment.

For detailed instructions on how to generate and view these reports, please refer to the [HTML Report Documentation](https://github.com/systemsdk/phpcpd/blob/master/docs/report.md).

## GitHub Code Scanning (SARIF Report)
`phpcpd` supports exporting results in the SARIF 2.1.0 (Static Analysis Results Interchange Format) standard. This allows you to integrate the tool seamlessly with GitHub Code Scanning, GitLab CI, and other modern security dashboards.

You can generate a SARIF report by using the `--log-sarif` CLI option or by defining `->withSarifLogfile('reports/phpcpd/phpcpd-report.sarif')` in your configuration file.

### Example: GitHub Actions Integration
To automatically run `phpcpd` on every push and display the duplicated code directly in your GitHub Pull Requests, add the following workflow to your repository (e.g., `.github/workflows/ci.yml`):

```yaml
name: PHP Copy/Paste Detector

on:
    push:
        branches:
            - main
            - develop
    pull_request:
        branches:
            - main
            - develop

jobs:
    analyze:
        name: Code Duplication Analysis
        runs-on: ubuntu-latest
        permissions:
            security-events: write
            actions: read
            contents: read
        steps:
            - name: Checkout repository
              uses: actions/checkout@v4
            - name: Setup PHP
              uses: shivammathur/setup-php@v2
              with:
                  php-version: '8.5'
                  coverage: none
            - name: Install dependencies
              run: composer install --prefer-dist --no-progress
            - name: Run PHPCPD and generate SARIF
              # We use continue-on-error so the workflow doesn't fail before the upload step
              run: ./vendor/bin/phpcpd --log-sarif=reports/phpcpd/phpcpd-report.sarif src
              continue-on-error: true
            - name: Upload SARIF report to GitHub Security
              uses: github/codeql-action/upload-sarif@v4
              if: always()
              with:
                  sarif_file: reports/phpcpd/phpcpd-report.sarif
                  category: phpcpd
```

## Excluding Files and Directories (Exact Segment Matching)
`phpcpd` features a native, zero-dependency file finder built around **exact path segment matching** and **early directory pruning** (solving long-standing upstream issues such as [Issue #202](https://github.com/sebastianbergmann/phpcpd/issues/202)):

* **No Substring False Positives:** Excluding `vendor` safely ignores any `vendor/` directory, without accidentally excluding sibling directories named `vendor2/` or `my-vendor/`.
* **Early Directory Pruning (Zero Wasted I/O):** Excluded directories are pruned **during directory traversal** before `phpcpd` descends into them — files inside ignored folders (such as `vendor` or `var/cache`) are never opened or read into memory.
* **Automatic Hidden Directory Skipping:** Dot-prefixed subdirectories (such as `.git`, `.idea`, and `.phpunit.cache`) inside scanned roots are skipped automatically without needing `--exclude`.
* **Wildcard & Globstar (`*`, `?`, `**`) Support:** In addition to exact path segments, exclusions also accept wildcard and recursive `**` glob patterns.
* **Cross-Platform Path Normalization:** Leading `./`, trailing slashes (`vendor/`), Windows backslashes (`App\Legacy`), symlinks, and absolute paths (`/var/www/app/storage`) are normalized automatically.

### Using the CLI
Pass `--exclude <path>` (or `--exclude=<path>`) as many times as needed to exclude directories, nested sub-paths, individual files, or glob patterns:

```bash
# 1. Exclude single or multiple directories (both space and '=' syntax are supported)
./vendor/bin/phpcpd --exclude vendor --exclude var src tests
./vendor/bin/phpcpd --exclude=vendor --exclude=var src tests

# 2. Exact segment matching (prevents accidental substring collisions)
# Ignores 'src/Vendor/', while still scanning 'src/Vendor2/' and 'src/VendorPortal/'
./vendor/bin/phpcpd --exclude Vendor src

# 3. Exclude specific nested directory paths
# Ignores 'tests/Fixtures' and 'app/Legacy/Migrations', while scanning the rest of 'tests' and 'app'
./vendor/bin/phpcpd --exclude tests/Fixtures --exclude app/Legacy/Migrations app tests

# 4. Exclude individual files (by relative path or exact filename)
# Excludes 'src/Kernel.php' specifically, plus any 'autoload_static.php' file anywhere in the tree
./vendor/bin/phpcpd --exclude src/Kernel.php --exclude autoload_static.php src

# 5. Exclude using wildcards (*) and recursive globstar (**) patterns
# Tip: Always quote wildcard patterns so phpcpd expands them instead of your shell
./vendor/bin/phpcpd --exclude "modules/*/Tests" --exclude "src/**/Generated" modules src

# 6. Full CI/CD pipeline example combining targets, exclusions, thresholds, and SARIF output
./vendor/bin/phpcpd \
    --fuzzy \
    --min-lines=5 \
    --min-tokens=100 \
    --exclude=vendor \
    --exclude="src/**/Fixtures" \
    --exclude=src/Legacy/GeneratedClient.php \
    --log-sarif=reports/phpcpd/phpcpd-report.sarif \
    src config/routes.php
```

### Using `phpcpd.config.php`
For a permanent, version-controlled setup, pass an array of exact path segments, relative/absolute paths, or glob patterns to `->exclude([...])` in your `phpcpd.config.php`:

```php
// ...
    ->exclude([
        'vendor',                      // Excludes any directory segment named "vendor" (keeps "vendor2")
        'tests/Fixtures',              // Excludes a specific nested directory sequence
        'src/Legacy/Generated.php',    // Excludes a specific file by relative path
        'autoload_static.php',         // Excludes any file with this exact name in any subdirectory
        'modules/*/Tests',             // Excludes directories matching a wildcard pattern
        'src/**/Generated',            // Excludes directories at any depth matching a globstar pattern
    ])
// ...
```

## Command-Line Options
You can customize the behavior of `phpcpd` using the following command-line options. Options that accept values support both `--option <value>` and `--option=<value>` syntax, and `--` can be used to stop option parsing.

```bash
Usage:
  phpcpd [options] <directory|file>...

Options for selecting files:
  --suffix <suffix>   Include files with names ending on <suffix> (default: .php; can be given multiple times)
  --exclude <path>    Exclude files/directories matching exact path segment or glob <path> (can be given multiple times)

Options for analysing files:
  --algorithm <name>  Select which algorithm to use ('rabin-karp' (default) or 'suffix-tree')
  --fuzzy             Fuzz variable names
  --min-lines <N>     Minimum number of identical lines (default: 5)
  --min-tokens <N>    Minimum number of identical tokens (default: 100)
  --edit-distance <N> Distance in number of edits between two clones (only for suffix-tree; default: 0)
  --head-equality <N> Minimum equality at start of clone (only for suffix-tree; default: 30)
  --verbose           Print results details
  --quiet             Disable all output except file logs and error messages
  --ignore-no-files   Return a success exit code if no files were found

Options for CI/CD:
  --max-percentage <N>         Fail only if the percentage of duplicated lines exceeds this threshold (default: 0.0)
  --ignore-violations-on-exit  Always exit with 0, regardless of violations found

Options for report generation:
  --log-pmd <file>    Write log in PMD-CPD XML format to <file>
  --log-json <file>   Write log in JSON format to <file>
  --log-sarif <file>  Write log in SARIF 2.1.0 format to <file>

General options:
  -v, --version       Display version
  -h, --help          Display help
```

## Additional Guidelines
* [General Guidelines for the Support Team](https://github.com/systemsdk/phpcpd/blob/master/docs/support.md)
* [HTML Report Generation Documentation](https://github.com/systemsdk/phpcpd/blob/master/docs/report.md)
