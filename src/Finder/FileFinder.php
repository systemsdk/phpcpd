<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Finder;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

use function array_keys;
use function basename;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function realpath;
use function rtrim;
use function sort;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strpbrk;
use function substr;

use const SORT_STRING;

final readonly class FileFinder
{
    /**
     * @param array<int, string> $paths
     * @param array<int, string> $suffixes
     * @param array<int, string> $exclude
     *
     * @return list<non-empty-string>
     */
    public function find(array $paths, array $suffixes = [], array $exclude = []): array
    {
        $normalizedSuffixes = $this->normalizeNonEmptyList($suffixes);
        $excludeRegexes = ExcludeFilterIterator::compileExcludeRegexes($exclude);

        /** @var array<non-empty-string, true> $collected */
        $collected = [];

        foreach ($paths as $rawTarget) {
            $this->collectTarget($rawTarget, $normalizedSuffixes, $excludeRegexes, $collected);
        }

        $files = array_keys($collected);
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param array<int, string> $items
     *
     * @return list<non-empty-string>
     */
    private function normalizeNonEmptyList(array $items): array
    {
        $result = [];

        foreach ($items as $item) {
            if ($item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @param list<non-empty-string> $suffixes
     * @param list<non-empty-string> $excludeRegexes
     * @param array<non-empty-string, true> $collected
     */
    private function collectTarget(
        string $rawTarget,
        array $suffixes,
        array $excludeRegexes,
        array &$collected
    ): void {
        if ($rawTarget === '') {
            return;
        }

        if ($this->collectExistingLiteralTarget($rawTarget, $suffixes, $excludeRegexes, $collected)) {
            return;
        }

        $mustBeDir = str_ends_with($rawTarget, '/') || str_ends_with($rawTarget, '\\');
        $normalized = rtrim(ExcludeFilterIterator::normalizePath($rawTarget), '/');

        if ($normalized === '') {
            return;
        }

        if (
            $normalized !== $rawTarget
            && $this->collectExistingLiteralTarget($normalized, $suffixes, $excludeRegexes, $collected, $mustBeDir)
        ) {
            return;
        }

        if (strpbrk($normalized, '*?') !== false) {
            $this->collectFromWildcard($normalized, $mustBeDir, $suffixes, $excludeRegexes, $collected);
        }
    }

    /**
     * @param list<non-empty-string> $suffixes
     * @param list<non-empty-string> $excludeRegexes
     * @param array<non-empty-string, true> $collected
     */
    private function collectExistingLiteralTarget(
        string $targetPath,
        array $suffixes,
        array $excludeRegexes,
        array &$collected,
        bool $mustBeDir = false
    ): bool {
        if (is_dir($targetPath)) {
            $this->collectFromDirectory($targetPath, $suffixes, $excludeRegexes, $collected);

            return true;
        }

        if (!$mustBeDir && is_file($targetPath)) {
            $this->collectSingleFile($targetPath, $suffixes, $excludeRegexes, $collected);

            return true;
        }

        return false;
    }

    /**
     * @param list<non-empty-string> $suffixes
     * @param list<non-empty-string> $excludeRegexes
     * @param array<non-empty-string, true> $collected
     *
     * @noinspection PhpDocMissingThrowsInspection
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function collectFromWildcard(
        string $pattern,
        bool $mustBeDir,
        array $suffixes,
        array $excludeRegexes,
        array &$collected
    ): void {
        [$baseDir, $patternSegments] = $this->splitWildcardBaseAndPattern($pattern);

        if ($patternSegments === [] || !is_dir($baseDir)) {
            return;
        }

        $realBase = $this->resolveAllowedRoot($baseDir, $excludeRegexes);

        if ($realBase === null) {
            return;
        }

        $directoryIterator = $this->openDirectoryIterator($baseDir);

        if ($directoryIterator === null) {
            return;
        }

        [$targetRegex, $maxDepth] = $this->compileWildcardSegments($patternSegments);

        $iterator = new RecursiveIteratorIterator(
            new ExcludeFilterIterator($directoryIterator, $suffixes, $excludeRegexes, [
                $realBase => true,
            ]),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        if ($maxDepth >= 0) {
            $iterator->setMaxDepth($maxDepth);
        }

        $basePrefixLength = strlen($baseDir === '/' ? '/' : rtrim($baseDir, '/') . '/');

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $relativePath = substr($entry->getPathname(), $basePrefixLength);

            if (preg_match($targetRegex, $relativePath) !== 1) {
                continue;
            }

            if ($entry->isDir()) {
                $this->collectFromDirectory($entry->getPathname(), $suffixes, $excludeRegexes, $collected);

                continue;
            }

            if (!$mustBeDir) {
                $this->recordRealFile($entry->getRealPath(), $collected);
            }
        }
    }

    /**
     * @return array{0: non-empty-string, 1: list<non-empty-string>}
     */
    private function splitWildcardBaseAndPattern(string $pattern): array
    {
        $segments = explode('/', $pattern);
        $baseSegments = [];
        $patternSegments = [];
        $inWildcard = false;

        foreach ($segments as $segment) {
            if (!$inWildcard && strpbrk($segment, '*?') !== false) {
                $inWildcard = true;
            }

            if (!$inWildcard) {
                $baseSegments[] = $segment;

                continue;
            }

            if ($segment !== '') {
                $patternSegments[] = $segment;
            }
        }

        if ($baseSegments === []) {
            $baseDir = '.';
        } elseif ($baseSegments === ['']) {
            $baseDir = '/';
        } elseif (count($baseSegments) === 1 && str_ends_with($baseSegments[0], ':')) {
            $baseDir = $baseSegments[0] . '/';
        } else {
            $baseDir = implode('/', $baseSegments);
        }

        return [$baseDir, $patternSegments];
    }

    /**
     * @param list<non-empty-string> $rawSegments
     *
     * @return array{0: non-empty-string, 1: int}
     */
    private function compileWildcardSegments(array $rawSegments): array
    {
        $segments = $this->collapseGlobstarSegments($rawSegments);
        $maxDepth = in_array('**', $segments, true) ? -1 : count($segments) - 1;
        $lastIndex = count($segments) - 1;
        $regex = '';

        foreach ($segments as $index => $segment) {
            if ($segment === '**') {
                if ($index === 0 && $lastIndex === 0) {
                    $regex .= '(?:(?!\.)[^/]+/)*(?!\.)[^/]+';
                } elseif ($index === $lastIndex) {
                    $regex .= '(?:/(?:(?!\.)[^/]+/)*(?!\.)[^/]+)?';
                } else {
                    $regex .= '(?:(?!\.)[^/]+/)*';
                }

                continue;
            }

            $regex .= $this->compileSingleGlobSegment($segment);

            if ($index < $lastIndex && !($index + 1 === $lastIndex && $segments[$index + 1] === '**')) {
                $regex .= '/';
            }
        }

        return ['#^' . $regex . '$#', $maxDepth];
    }

    /**
     * @param list<non-empty-string> $rawSegments
     *
     * @return list<non-empty-string>
     */
    private function collapseGlobstarSegments(array $rawSegments): array
    {
        $normalized = [];

        foreach ($rawSegments as $segment) {
            $canonical = preg_match('#^\*{2,}$#', $segment) === 1 ? '**' : $segment;

            if ($canonical === '**' && $normalized !== [] && $normalized[count($normalized) - 1] === '**') {
                continue;
            }

            $normalized[] = $canonical;
        }

        return $normalized;
    }

    private function compileSingleGlobSegment(string $segment): string
    {
        $quoted = preg_quote($segment, '#');
        $wildcard = (string)preg_replace('#(?:\\\\\\*)+#', '[^/]*', $quoted);
        $wildcard = str_replace('\?', '[^/]', $wildcard);

        if ($segment[0] === '*' || $segment[0] === '?') {
            return '(?!\.)' . $wildcard;
        }

        return $wildcard;
    }

    /**
     * @param list<non-empty-string> $suffixes
     * @param list<non-empty-string> $excludeRegexes
     * @param array<non-empty-string, true> $collected
     */
    private function collectSingleFile(
        string $filePath,
        array $suffixes,
        array $excludeRegexes,
        array &$collected
    ): void {
        if (!ExcludeFilterIterator::matchesSuffix(basename($filePath), $suffixes)) {
            return;
        }

        $realFile = $this->resolveAllowedRoot($filePath, $excludeRegexes);

        if ($realFile !== null) {
            $collected[$realFile] = true;
        }
    }

    /**
     * @param list<non-empty-string> $suffixes
     * @param list<non-empty-string> $excludeRegexes
     * @param array<non-empty-string, true> $collected
     */
    private function collectFromDirectory(
        string $directoryPath,
        array $suffixes,
        array $excludeRegexes,
        array &$collected
    ): void {
        $realRoot = $this->resolveAllowedRoot($directoryPath, $excludeRegexes);

        if ($realRoot === null) {
            return;
        }

        $directoryIterator = $this->openDirectoryIterator($directoryPath);

        if ($directoryIterator === null) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new ExcludeFilterIterator($directoryIterator, $suffixes, $excludeRegexes, [
                $realRoot => true,
            ]),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        /** @var SplFileInfo $fileInfo */
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isDir()) {
                continue;
            }

            $this->recordRealFile($fileInfo->getRealPath(), $collected);
        }
    }

    /**
     * @param list<non-empty-string> $excludeRegexes
     *
     * @return non-empty-string|null
     */
    private function resolveAllowedRoot(string $path, array $excludeRegexes): ?string
    {
        if (ExcludeFilterIterator::isPathExcluded($path, $excludeRegexes)) {
            return null;
        }

        $realPath = realpath($path);

        if ($realPath === false || ExcludeFilterIterator::isPathExcluded($realPath, $excludeRegexes)) {
            return null;
        }

        return $realPath;
    }

    /**
     * @param array<non-empty-string, true> $collected
     */
    private function recordRealFile(string|false $realFile, array &$collected): void
    {
        if ($realFile !== false && $realFile !== '') {
            $collected[$realFile] = true;
        }
    }

    private function openDirectoryIterator(string $directoryPath): ?RecursiveDirectoryIterator
    {
        try {
            return new RecursiveDirectoryIterator(
                $directoryPath,
                FilesystemIterator::FOLLOW_SYMLINKS
                | FilesystemIterator::SKIP_DOTS
                | FilesystemIterator::UNIX_PATHS
            );
        } catch (UnexpectedValueException) {
            return null;
        }
    }
}
