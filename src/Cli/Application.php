<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Cli;

use Systemsdk\PhpCPD\Detector\Detector;
use Systemsdk\PhpCPD\Detector\Strategy\AbstractStrategy;
use Systemsdk\PhpCPD\Detector\Strategy\DefaultStrategy;
use Systemsdk\PhpCPD\Detector\Strategy\StrategyConfiguration;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTreeStrategy;
use Systemsdk\PhpCPD\Detector\SuppressionGuard;
use Systemsdk\PhpCPD\Exceptions\Exception;
use Systemsdk\PhpCPD\Exceptions\InvalidStrategyException;
use Systemsdk\PhpCPD\Exceptions\LoggerException;
use Systemsdk\PhpCPD\Exceptions\ProcessingResultException;
use Systemsdk\PhpCPD\Finder\FileFinder;
use Systemsdk\PhpCPD\Log\Json;
use Systemsdk\PhpCPD\Log\PMD;
use Systemsdk\PhpCPD\Log\Sarif;
use Systemsdk\PhpCPD\Log\Text;
use Systemsdk\PhpCPD\Support\ResourceUsageFormatter;
use Systemsdk\PhpCPD\Support\Timer;

use const PHP_EOL;

final class Application
{
    public const string VERSION = '9.3.0';

    /**
     * @param array<int, string> $argv
     */
    public function run(array $argv): int
    {
        try {
            $arguments = new ArgumentsBuilder()->build($argv);
        } catch (Exception $exception) {
            $this->printVersion();
            print PHP_EOL . $exception->getMessage() . PHP_EOL;

            return 1;
        }

        if (!$arguments->isQuiet()) {
            $this->printVersion();
            print PHP_EOL;
        }

        if ($arguments->version()) {
            return 0;
        }

        if ($arguments->help()) {
            $this->help();

            return 0;
        }

        $files = new FileFinder()->find(
            $arguments->directories(),
            $arguments->suffixes(),
            $arguments->exclude()
        );

        if (empty($files)) {
            if (!$arguments->isQuiet()) {
                print 'No files found to scan' . PHP_EOL;
            }

            if ($arguments->ignoreNoFiles()) {
                return 0;
            }

            return 1;
        }

        try {
            $strategy = $this->pickStrategy(
                $arguments->algorithm(),
                new StrategyConfiguration($arguments),
                new SuppressionGuard()
            );
        } catch (InvalidStrategyException $exception) {
            print $exception->getMessage() . PHP_EOL;

            return 1;
        }

        $timer = new Timer();
        $timer->start();

        try {
            $clones = new Detector($strategy, !$arguments->isQuiet())->copyPasteDetection($files);
        } catch (ProcessingResultException $exception) {
            print 'Processing error: ' . $exception->getMessage() . PHP_EOL;

            return 1;
        }

        if (!$arguments->isQuiet()) {
            new Text()->printResult($clones, $arguments->verbose());
        }

        if ($arguments->pmdCpdXmlLogfile()) {
            try {
                new PMD($arguments->pmdCpdXmlLogfile())->processClones($clones);
            } catch (LoggerException $exception) {
                print 'Logger error: ' . $exception->getMessage() . PHP_EOL;

                return 1;
            }
        }

        if ($arguments->jsonLogfile()) {
            try {
                new Json($arguments->jsonLogfile())->processClones($clones);
            } catch (LoggerException $exception) {
                print 'Logger error: ' . $exception->getMessage() . PHP_EOL;

                return 1;
            }
        }

        if ($arguments->sarifLogfile()) {
            try {
                new Sarif($arguments->sarifLogfile())->processClones($clones);
            } catch (LoggerException $exception) {
                print 'Logger error: ' . $exception->getMessage() . PHP_EOL;

                return 1;
            }
        }

        if (!$arguments->isQuiet()) {
            print new ResourceUsageFormatter()->resourceUsage($timer->stop()) . PHP_EOL;
        }

        if ($arguments->ignoreViolationsOnExit()) {
            return 0;
        }

        if ($clones->isEmpty()) {
            return 0;
        }

        $percentage = $clones->numberOfLines() > 0
            ? ($clones->numberOfDuplicatedLines() / $clones->numberOfLines()) * 100
            : 0.0;

        if ($percentage <= $arguments->maxPercentage()) {
            return 0;
        }

        return 1;
    }

    private function printVersion(): void
    {
        print 'Copy/Paste Detector ' . self::VERSION;
    }

    /**
     * @throws InvalidStrategyException
     */
    private function pickStrategy(
        string $algorithm,
        StrategyConfiguration $config,
        SuppressionGuard $guard
    ): AbstractStrategy {
        return match ($algorithm) {
            ArgumentsBuilder::ALGORITHM_RABIN_KARP_NAME => new DefaultStrategy($config, $guard),
            ArgumentsBuilder::ALGORITHM_SUFFIX_TREE_NAME => new SuffixTreeStrategy($config, $guard),
            default => throw new InvalidStrategyException('Unsupported algorithm: ' . $algorithm),
        };
    }

    private function help(): void
    {
        print <<<'EOT'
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

EOT;
    }
}
