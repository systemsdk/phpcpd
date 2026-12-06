<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD;

use Countable;
use IteratorAggregate;

use function array_shift;
use function count;
use function max;
use function sprintf;
use function usort;

final class CodeCloneMap implements Countable, IteratorAggregate
{
    /**
     * @var array<int, CodeClone>
     */
    private array $clones = [];

    /**
     * @var array<string, CodeClone>
     */
    private array $clonesById = [];

    private int $numberOfDuplicatedLines = 0;

    private int $numberOfLines = 0;

    private int $largestCloneSize = 0;

    private int $suppressedClones = 0;

    private int $suppressedLines = 0;

    /**
     * @var array<string, bool>
     */
    private array $filesWithClones = [];

    public function add(CodeClone $clone): void
    {
        if (count($clone->files()) < 2) {
            return;
        }

        // Clones with the same group key are copies of the same code: merge them into one clone
        $key = $clone->groupKey();

        if (!isset($this->clonesById[$key])) {
            $this->clones[] = $clone;
            $this->clonesById[$key] = $clone;
        } else {
            $existClone = $this->clonesById[$key];

            foreach ($clone->files() as $file) {
                $existClone->add($file);
            }
        }

        $this->numberOfDuplicatedLines += $clone->numberOfLines() * (count($clone->files()) - 1);

        foreach ($clone->files() as $file) {
            if (!isset($this->filesWithClones[$file->name()])) {
                $this->filesWithClones[$file->name()] = true;
            }
        }

        $this->largestCloneSize = max($this->largestCloneSize, $clone->numberOfLines());
    }

    /**
     * @return array<int, CodeClone>
     */
    public function clones(): array
    {
        return $this->clones;
    }

    public function percentage(): string
    {
        if ($this->numberOfLines > 0) {
            $percent = ($this->numberOfDuplicatedLines / $this->numberOfLines) * 100;
        } else {
            $percent = 100;
        }

        return sprintf('%01.2F%%', $percent);
    }

    public function numberOfLines(): int
    {
        return $this->numberOfLines;
    }

    public function addToNumberOfLines(int $numberOfLines): void
    {
        $this->numberOfLines += $numberOfLines;
    }

    public function count(): int
    {
        return count($this->clones);
    }

    public function numberOfFilesWithClones(): int
    {
        return count($this->filesWithClones);
    }

    public function numberOfDuplicatedLines(): int
    {
        return $this->numberOfDuplicatedLines;
    }

    public function getIterator(): CodeCloneMapIterator
    {
        return new CodeCloneMapIterator($this);
    }

    public function isEmpty(): bool
    {
        return empty($this->clones);
    }

    public function averageSize(): float
    {
        $count = $this->count();

        if ($count === 0) {
            return 0.0;
        }

        // Average size of one clone (the same measure as largestSize()). numberOfDuplicatedLines() can not be
        // used here: it counts the lines of every additional copy, so the "average" could exceed the largest clone.
        $totalSize = 0;

        foreach ($this->clones as $clone) {
            $totalSize += $clone->numberOfLines();
        }

        return $totalSize / $count;
    }

    public function largestSize(): int
    {
        return $this->largestCloneSize;
    }

    public function addSuppressed(int $lines): void
    {
        $this->suppressedClones++;
        $this->suppressedLines += $lines;
    }

    public function getSuppressedClones(): int
    {
        return $this->suppressedClones;
    }

    public function getSuppressedLines(): int
    {
        return $this->suppressedLines;
    }

    public function removeOverlaps(): void
    {
        // 1. Sort clones by size descending (largest clones first)
        usort(
            $this->clones,
            static function (CodeClone $a, CodeClone $b): int {
                return $b->numberOfLines() <=> $a->numberOfLines();
            }
        );

        /** @var array<string, array<int, array{start: int, end: int}>> $coveredRanges */
        $coveredRanges = [];
        /** @var array<int, CodeClone> $validClones */
        $validClones = [];
        $validClonesById = [];
        $newNumberOfDuplicatedLines = 0;
        $newFilesWithClones = [];
        $newLargestCloneSize = 0;

        foreach ($this->clones as $clone) {
            $validFilesInClone = [];
            $coveredFilesInClone = [];

            // 2. Check each file individually for overlaps
            foreach ($clone->files() as $file) {
                $name = $file->name();
                $overlap = false;

                if (isset($coveredRanges[$name])) {
                    $start = $file->startLine();
                    $end = $file->endLine();

                    foreach ($coveredRanges[$name] as $range) {
                        if ($start >= $range['end'] || $end <= $range['start']) {
                            continue;
                        }

                        // Ranges are end-exclusive (end = last line + 1). Ranges that only touch in one boundary
                        // line (the last line of one range is the first line of the other, neither contains the
                        // other) are not an overlap: one clone may end and the next one start on the same line
                        // (e.g. "} foreach (...)"), otherwise the whole next clone would be lost.
                        $touchesStart = $start < $range['start']
                            && $end - 1 === $range['start']
                            && $end < $range['end'];
                        $touchesEnd = $range['start'] < $start
                            && $start === $range['end'] - 1
                            && $range['end'] < $end;

                        if (!$touchesStart && !$touchesEnd) {
                            $overlap = true;
                            break;
                        }
                    }
                }

                // 3. Keep the file only if its lines are not already covered by a larger clone
                if (!$overlap) {
                    $validFilesInClone[] = $file;
                } else {
                    $coveredFilesInClone[] = $file;
                }
            }

            // 3a. A single uncovered occurrence is still a real duplicate (e.g. a third copy of code whose other
            // copies are already reported by a larger clone). Keep it, paired with one already covered occurrence
            // as a reference, so that it is not lost. Only the uncovered occurrence adds duplicated lines.
            if (count($validFilesInClone) === 1 && $coveredFilesInClone !== []) {
                $validFilesInClone[] = $coveredFilesInClone[0];
            }

            // 4. If at least 2 files survive the overlap check, we can form a valid clone
            if (count($validFilesInClone) >= 2) {
                $firstFile = array_shift($validFilesInClone);
                $secondFile = array_shift($validFilesInClone);
                $firstFileLines = $firstFile->endLine() - $firstFile->startLine();
                $newNumberOfLines = $firstFileLines > 0 ? $firstFileLines : $clone->numberOfLines();

                $newClone = new CodeClone(
                    $firstFile,
                    $secondFile,
                    $newNumberOfLines,
                    $clone->numberOfTokens(),
                    $clone->groupKey()
                );

                foreach ($validFilesInClone as $remainingFile) {
                    $newClone->add($remainingFile);
                }

                $validClones[] = $newClone;
                $validClonesById[$newClone->groupKey()] = $newClone;

                $newNumberOfDuplicatedLines += $newClone->numberOfLines() * (count($newClone->files()) - 1);
                $newLargestCloneSize = max($newLargestCloneSize, $newClone->numberOfLines());

                foreach ($newClone->files() as $file) {
                    $name = $file->name();
                    $newFilesWithClones[$name] = true;
                    $coveredRanges[$name][] = [
                        'start' => $file->startLine(),
                        'end' => $file->endLine(),
                    ];
                }
            }
        }

        if (count($validClones) > 1) {
            usort(
                $validClones,
                static function (CodeClone $a, CodeClone $b): int {
                    return $b->numberOfLines() <=> $a->numberOfLines();
                }
            );
        }

        // 5. Overwrite current state with the filtered data
        $this->clones = $validClones;
        $this->clonesById = $validClonesById;
        $this->numberOfDuplicatedLines = $newNumberOfDuplicatedLines;
        $this->filesWithClones = $newFilesWithClones;
        $this->largestCloneSize = $newLargestCloneSize;
    }
}
