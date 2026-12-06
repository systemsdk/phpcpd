<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Cli;

use Systemsdk\PhpCPD\Exceptions\CliParserException;

use function array_slice;
use function count;
use function ksort;
use function levenshtein;
use function mb_substr;
use function ord;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function trim;
use function usort;

use const SORT_STRING;

final readonly class CliParser
{
    private const int ARG_NONE = 0;
    private const int ARG_REQUIRED = 1;
    private const int ARG_OPTIONAL = 2;
    private const int MAX_SUGGESTIONS = 5;

    /**
     * @param array<int, string> $argv
     * @param list<string>|null $longOptions
     *
     * @throws CliParserException
     *
     * @return array{0: list<array{0: string, 1: ?string}>, 1: list<string>}
     */
    public function parse(array $argv, string $shortOptions, ?array $longOptions = null): array
    {
        if ($argv === []) {
            return [[], []];
        }

        $tokens = $this->normalizeTokens($argv);

        if ($tokens === []) {
            return [[], []];
        }

        $count = count($tokens);
        $cursor = 0;

        $shortSpecs = $this->compileShortSpecs($shortOptions);
        $longSpecs = $longOptions !== null ? $this->compileLongSpecs($longOptions) : null;

        $parsedOptions = [];
        $positionalArgs = [];

        while ($cursor < $count) {
            $token = $tokens[$cursor];
            $cursor++;

            if ($token === '') {
                continue;
            }

            if ($token === '--') {
                $this->collectRemainingPositional($tokens, $cursor, $count, $positionalArgs);

                break;
            }

            if ($this->isPositionalToken($token, $longSpecs)) {
                $positionalArgs[] = $token;

                continue;
            }

            if (str_starts_with($token, '--') && $longSpecs !== null) {
                $this->consumeLongOption(substr($token, 2), $longSpecs, $tokens, $cursor, $count, $parsedOptions);

                continue;
            }

            $this->consumeShortCluster(substr($token, 1), $shortSpecs, $tokens, $cursor, $count, $parsedOptions);
        }

        return [$parsedOptions, $positionalArgs];
    }

    /**
     * @param array<int, string> $argv
     *
     * @return list<string>
     */
    private function normalizeTokens(array $argv): array
    {
        if (isset($argv[0]) && $argv[0] !== '' && $argv[0][0] !== '-') {
            unset($argv[0]);
        }

        $normalized = [];

        foreach ($argv as $arg) {
            $normalized[] = trim($arg);
        }

        return $normalized;
    }

    /**
     * @param list<string> $tokens
     * @param list<string> $positionalArgs
     */
    private function collectRemainingPositional(array $tokens, int $cursor, int $count, array &$positionalArgs): void
    {
        for ($i = $cursor; $i < $count; $i++) {
            $positionalArgs[] = $tokens[$i];
        }
    }

    /**
     * @param array<int|string, int>|null $longSpecs
     */
    private function isPositionalToken(string $token, ?array $longSpecs): bool
    {
        if ($token === '-' || $token[0] !== '-') {
            return true;
        }

        return str_starts_with($token, '--') && $longSpecs === null;
    }

    /**
     * @return array<int|string, int>
     */
    private function compileShortSpecs(string $shortOptions): array
    {
        $specs = [];
        $length = strlen($shortOptions);

        for ($i = 0; $i < $length; $i++) {
            $char = $shortOptions[$i];

            if ($char === ':' || $char === '-') {
                continue;
            }

            if ($i + 2 < $length && $shortOptions[$i + 1] === ':' && $shortOptions[$i + 2] === ':') {
                $specs[$char] = self::ARG_OPTIONAL;
                $i += 2;

                continue;
            }

            if ($i + 1 < $length && $shortOptions[$i + 1] === ':') {
                $specs[$char] = self::ARG_REQUIRED;
                $i++;

                continue;
            }

            $specs[$char] = self::ARG_NONE;
        }

        return $specs;
    }

    /**
     * @param list<string> $longOptions
     *
     * @return array<int|string, int>
     */
    private function compileLongSpecs(array $longOptions): array
    {
        $specs = [];

        foreach ($longOptions as $rawOption) {
            if (str_ends_with($rawOption, '==')) {
                $name = substr($rawOption, 0, -2);
                $mode = self::ARG_OPTIONAL;
            } elseif (str_ends_with($rawOption, '=')) {
                $name = substr($rawOption, 0, -1);
                $mode = self::ARG_REQUIRED;
            } else {
                $name = $rawOption;
                $mode = self::ARG_NONE;
            }

            if ($name !== '') {
                $specs[$name] = $mode;
            }
        }

        ksort($specs, SORT_STRING);

        return $specs;
    }

    /**
     * @param array<int|string, int> $shortSpecs
     * @param list<string> $tokens
     * @param list<array{0: string, 1: ?string}> $parsedOptions
     *
     * @throws CliParserException
     */
    private function consumeShortCluster(
        string $cluster,
        array $shortSpecs,
        array $tokens,
        int &$cursor,
        int $count,
        array &$parsedOptions
    ): void {
        $length = strlen($cluster);

        for ($i = 0; $i < $length; $i++) {
            $char = $cluster[$i];

            if (!isset($shortSpecs[$char])) {
                $unknownChar = ord($char) >= 0x80
                    ? mb_substr(substr($cluster, $i), 0, 1, 'UTF-8')
                    : $char;

                throw CliParserException::unknownOption('-' . $unknownChar);
            }

            $mode = $shortSpecs[$char];

            if ($mode === self::ARG_NONE) {
                $parsedOptions[] = [$char, null];

                continue;
            }

            if ($i + 1 < $length) {
                $parsedOptions[] = [$char, substr($cluster, $i + 1)];

                return;
            }

            if ($mode === self::ARG_OPTIONAL) {
                $parsedOptions[] = [$char, null];

                continue;
            }

            if ($cursor >= $count) {
                throw CliParserException::missingArgument('-' . $char);
            }

            $parsedOptions[] = [$char, $tokens[$cursor]];
            $cursor++;
        }
    }

    /**
     * @param array<int|string, int> $longSpecs
     * @param list<string> $tokens
     * @param list<array{0: string, 1: ?string}> $parsedOptions
     *
     * @throws CliParserException
     */
    private function consumeLongOption(
        string $rawOption,
        array $longSpecs,
        array $tokens,
        int &$cursor,
        int $count,
        array &$parsedOptions
    ): void {
        $equalsPos = strpos($rawOption, '=');
        $inputName = $equalsPos !== false ? substr($rawOption, 0, $equalsPos) : $rawOption;
        $inlineValue = $equalsPos !== false ? substr($rawOption, $equalsPos + 1) : null;

        if ($inputName === '') {
            throw CliParserException::unknownOption('--', $this->findClosestOptions('', $longSpecs));
        }

        $canonicalName = $this->resolveLongOptionName($inputName, $longSpecs);
        $value = $this->resolveLongOptionValue(
            $inputName,
            $longSpecs[$canonicalName],
            $inlineValue,
            $tokens,
            $cursor,
            $count
        );

        $parsedOptions[] = ['--' . $canonicalName, $value];
    }

    /**
     * @param array<int|string, int> $longSpecs
     *
     * @throws CliParserException
     */
    private function resolveLongOptionName(string $inputName, array $longSpecs): string
    {
        if (isset($longSpecs[$inputName])) {
            return $inputName;
        }

        $prefixMatches = [];
        foreach ($longSpecs as $rawSpecName => $_mode) {
            $specName = (string)$rawSpecName;
            if (str_starts_with($specName, $inputName)) {
                $prefixMatches[] = $specName;
            }
        }

        if (count($prefixMatches) === 1) {
            return $prefixMatches[0];
        }

        if ($prefixMatches !== []) {
            $candidates = [];
            foreach ($prefixMatches as $match) {
                $candidates[] = '--' . $match;
            }

            throw CliParserException::ambiguousOption('--' . $inputName, $candidates);
        }

        throw CliParserException::unknownOption('--' . $inputName, $this->findClosestOptions($inputName, $longSpecs));
    }

    /**
     * @param list<string> $tokens
     *
     * @throws CliParserException
     */
    private function resolveLongOptionValue(
        string $inputName,
        int $mode,
        ?string $inlineValue,
        array $tokens,
        int &$cursor,
        int $count
    ): ?string {
        if ($mode === self::ARG_NONE) {
            if ($inlineValue !== null) {
                throw CliParserException::unexpectedArgument('--' . $inputName);
            }

            return null;
        }

        if ($mode === self::ARG_OPTIONAL) {
            return $inlineValue;
        }

        if ($inlineValue !== null && $inlineValue !== '') {
            return $inlineValue;
        }

        if ($cursor >= $count) {
            throw CliParserException::missingArgument('--' . $inputName);
        }

        $value = $tokens[$cursor];
        $cursor++;

        return $value;
    }

    /**
     * @param array<int|string, int> $longSpecs
     *
     * @return list<string>
     */
    private function findClosestOptions(string $inputName, array $longSpecs): array
    {
        $scored = [];

        foreach ($longSpecs as $rawSpecName => $_mode) {
            $specName = (string)$rawSpecName;
            $scored[] = [levenshtein($specName, $inputName), '--' . $specName];
        }

        usort(
            $scored,
            static fn (array $left, array $right): int => $left[0] <=> $right[0]
        );

        $suggestions = [];
        foreach (array_slice($scored, 0, self::MAX_SUGGESTIONS) as [, $formattedOption]) {
            $suggestions[] = $formattedOption;
        }

        return $suggestions;
    }
}
