<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD;

use Systemsdk\PhpCPD\Exceptions\ProcessingResultException;

use function array_slice;
use function current;
use function file;
use function implode;
use function is_file;
use function md5;
use function str_ends_with;
use function str_replace;
use function substr;

final class CodeClone
{
    private readonly int $numberOfLines;
    private readonly int $numberOfTokens;
    private readonly string $id;
    private readonly string $groupKey;

    /**
     * @var array<string, CodeCloneFile>
     */
    private array $files = [];
    private ?string $lines = null;
    private ?bool $isExact = null;

    /**
     * @param string|null $groupKey clones with the same group key are merged into one clone by CodeCloneMap
     *                              (default: the id, i.e. the same text of the first file)
     *
     * @throws ProcessingResultException
     */
    public function __construct(
        CodeCloneFile $fileA,
        CodeCloneFile $fileB,
        int $numberOfLines,
        int $numberOfTokens,
        ?string $groupKey = null
    ) {
        $this->add($fileA);
        $this->add($fileB);

        $this->numberOfLines = $numberOfLines;
        $this->numberOfTokens = $numberOfTokens;
        $this->id = md5($this->lines());
        $this->groupKey = $groupKey ?? $this->id;
    }

    public function add(CodeCloneFile $file): void
    {
        $id = $file->id();

        if (!isset($this->files[$id])) {
            $this->files[$id] = $file;
            $this->isExact = null;
        }
    }

    /**
     * @return array<string, CodeCloneFile>
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * @throws ProcessingResultException
     */
    public function lines(string $indent = ''): string
    {
        if ($this->lines === null) {
            /** @var CodeCloneFile $file */
            $file = current($this->files);
            $fileData = file($file->name());

            if ($fileData === false) {
                throw new ProcessingResultException('Unable to read file: ' . $file->name());
            }

            $this->lines = implode(
                '',
                array_slice(
                    $fileData,
                    $file->startLine() - 1,
                    $this->numberOfLines
                )
            );
        }

        if ($indent === '' || $this->lines === '') {
            return $this->lines;
        }

        $hasTrailingNewline = str_ends_with($this->lines, "\n");
        $body = $hasTrailingNewline ? substr($this->lines, 0, -1) : $this->lines;

        return $indent . str_replace("\n", "\n" . $indent, $body) . ($hasTrailingNewline ? "\n" : '');
    }

    public function numberOfLines(): int
    {
        return $this->numberOfLines;
    }

    public function numberOfTokens(): int
    {
        return $this->numberOfTokens;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function groupKey(): string
    {
        return $this->groupKey;
    }

    public function isExact(): bool
    {
        if ($this->isExact !== null) {
            return $this->isExact;
        }

        // 1. Use the already cached text of the first file (it was loaded when __construct called lines())
        $baseText = $this->lines();

        $isFirst = true;

        foreach ($this->files as $file) {
            // Skip the first file to avoid unnecessary I/O requests
            if ($isFirst) {
                $isFirst = false;

                continue;
            }

            $filename = $file->name();

            if (!is_file($filename)) {
                return $this->isExact = false;
            }

            $fileData = file($filename);

            if ($fileData === false) {
                return $this->isExact = false;
            }

            $currentText = implode(
                '',
                array_slice($fileData, $file->startLine() - 1, $this->numberOfLines)
            );

            // 2. Early exit: break the loop on the first mismatch
            if ($currentText !== $baseText) {
                return $this->isExact = false;
            }
        }

        return $this->isExact = true;
    }
}
