<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Finder;

use RecursiveDirectoryIterator;
use RecursiveFilterIterator;
use SplFileInfo;

use function array_chunk;
use function array_keys;
use function implode;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strpbrk;
use function substr;

final class ExcludeFilterIterator extends RecursiveFilterIterator
{
    private const int REGEX_CHUNK_SIZE = 200;

    private string $acceptedDirRealPath = '';

    /**
     * @param list<non-empty-string> $suffixes
     * @param list<non-empty-string> $excludeRegexes
     * @param array<non-empty-string, true> $ancestorDirs
     */
    public function __construct(
        RecursiveDirectoryIterator $iterator,
        private readonly array $suffixes,
        private readonly array $excludeRegexes,
        private readonly array $ancestorDirs = []
    ) {
        parent::__construct($iterator);
    }

    /**
     * Pre-compiles exact path segment and wildcard ('*', '?', '**') exclusion regexes.
     *
     * Preserves 100% of cross-platform exact segment matching semantics:
     * - Windows backslashes '\' are normalized to '/'
     * - Redundant slashes '//', '/./', leading './' prefixes, and trailing '/' slashes are stripped
     * - Segment boundaries '(?:^|/)...(?:/|$)' prevent substring collisions (e.g. 'Vendor' vs 'Vendor2')
     *
     * @param array<int, string> $exclude
     *
     * @return list<non-empty-string>
     */
    public static function compileExcludeRegexes(array $exclude): array
    {
        if ($exclude === []) {
            return [];
        }

        $uniqueFragments = [];

        foreach ($exclude as $rawPattern) {
            $normalized = self::normalizeExcludeEntry($rawPattern);

            if ($normalized === '' || $normalized === '.') {
                continue;
            }

            $uniqueFragments[self::toRegexFragment($normalized)] = true;
        }

        if ($uniqueFragments === []) {
            return [];
        }

        $compiled = [];

        foreach (array_chunk(array_keys($uniqueFragments), self::REGEX_CHUNK_SIZE) as $chunk) {
            $compiled[] = '#(?:^|/)(?:' . implode('|', $chunk) . ')(?:/|$)#';
        }

        return $compiled;
    }

    /**
     * Normalizes path separators, redundant '//' or '/./' segments, and leading './' prefixes.
     */
    public static function normalizePath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        if (str_contains($path, '\\')) {
            $path = str_replace('\\', '/', $path);
        }

        if (str_contains($path, '//')) {
            $path = (string)preg_replace('#/+#', '/', $path);
        }

        while (str_contains($path, '/./')) {
            $path = str_replace('/./', '/', $path);
        }

        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        if (str_ends_with($path, '/.')) {
            $path = substr($path, 0, -2);
        }

        return $path;
    }

    /**
     * @param list<non-empty-string> $suffixes
     */
    public static function matchesSuffix(string $filename, array $suffixes): bool
    {
        if ($suffixes === []) {
            return true;
        }

        foreach ($suffixes as $suffix) {
            if (str_ends_with($filename, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<non-empty-string> $excludeRegexes
     */
    public static function isPathExcluded(string $path, array $excludeRegexes): bool
    {
        if ($excludeRegexes === []) {
            return false;
        }

        $normalizedPath = self::normalizePath($path);

        foreach ($excludeRegexes as $regex) {
            if (preg_match($regex, $normalizedPath) === 1) {
                return true;
            }
        }

        return false;
    }

    public function accept(): bool
    {
        $this->acceptedDirRealPath = '';
        $entry = $this->current();

        if (!$entry instanceof SplFileInfo) {
            return false;
        }

        $filename = $entry->getFilename();

        if ($entry->isDir()) {
            return $this->isAllowedDirectory($entry, $filename);
        }

        if (!self::matchesSuffix($filename, $this->suffixes)) {
            return false;
        }

        if ($this->excludeRegexes === []) {
            return true;
        }

        return $this->isAllowedFile($entry);
    }

    public function hasChildren(): bool
    {
        return $this->fetchDirectoryIterator()->hasChildren();
    }

    public function getChildren(): self
    {
        $childAncestors = $this->ancestorDirs;
        $realDir = $this->acceptedDirRealPath !== ''
            ? $this->acceptedDirRealPath
            : $this->fetchDirectoryIterator()->getRealPath();

        if ($realDir !== false && $realDir !== '') {
            $childAncestors[$realDir] = true;
        }

        return new self(
            $this->fetchDirectoryIterator()->getChildren(),
            $this->suffixes,
            $this->excludeRegexes,
            $childAncestors
        );
    }

    private static function normalizeExcludeEntry(string $rawPattern): string
    {
        if ($rawPattern === '') {
            return '';
        }

        $normalized = self::normalizePath(rtrim(str_replace('\\', '/', $rawPattern), '/'));
        $normalized = rtrim($normalized, '/');

        if (str_contains($normalized, '***')) {
            $normalized = (string)preg_replace('#\*{3,}#', '**', $normalized);
        }

        while (str_contains($normalized, '**/**')) {
            $normalized = str_replace('**/**', '**', $normalized);
        }

        return $normalized;
    }

    private static function toRegexFragment(string $normalized): string
    {
        $quoted = preg_quote($normalized, '#');

        if (strpbrk($normalized, '*?') === false) {
            return $quoted;
        }

        if ($normalized === '**') {
            return '.*';
        }

        $fragment = (string)preg_replace('#(?:/\\\\\\*\\\\\\*)+/#', '/(?:.+/)?', $quoted);

        if (str_starts_with($fragment, '\*\*/')) {
            $fragment = substr($fragment, 5);
        }

        if (str_ends_with($fragment, '/\*\*')) {
            $fragment = substr($fragment, 0, -5) . '(?:/.*)?';
        }

        return str_replace(['\*\*', '\*', '\?'], ['.*', '[^/]*', '[^/]'], $fragment);
    }

    private function isAllowedDirectory(SplFileInfo $entry, string $filename): bool
    {
        if ($filename === '' || $filename[0] === '.') {
            return false;
        }

        if ($this->excludeRegexes !== [] && self::isPathExcluded($entry->getPathname(), $this->excludeRegexes)) {
            return false;
        }

        $realDir = $entry->getRealPath();

        if ($realDir === false || $realDir === '' || isset($this->ancestorDirs[$realDir])) {
            return false;
        }

        if ($this->excludeRegexes !== [] && self::isPathExcluded($realDir, $this->excludeRegexes)) {
            return false;
        }

        $this->acceptedDirRealPath = $realDir;

        return true;
    }

    private function isAllowedFile(SplFileInfo $entry): bool
    {
        if (self::isPathExcluded($entry->getPathname(), $this->excludeRegexes)) {
            return false;
        }

        $realPath = $entry->getRealPath();

        if ($realPath === false || $realPath === '') {
            return false;
        }

        return !self::isPathExcluded($realPath, $this->excludeRegexes);
    }

    private function fetchDirectoryIterator(): RecursiveDirectoryIterator
    {
        /** @var RecursiveDirectoryIterator $inner */
        $inner = $this->getInnerIterator();

        return $inner;
    }
}
