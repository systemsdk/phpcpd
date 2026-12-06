<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Detector\Strategy;

use Systemsdk\PhpCPD\CodeClone;
use Systemsdk\PhpCPD\CodeCloneFile;
use Systemsdk\PhpCPD\CodeCloneMap;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTree\AbstractToken;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTree\ApproximateCloneDetectingSuffixTree;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTree\Sentinel;
use Systemsdk\PhpCPD\Detector\Strategy\SuffixTree\Token;
use Systemsdk\PhpCPD\Detector\Traits\ProgressBarTrait;
use Systemsdk\PhpCPD\Exceptions\MissingResultException;
use Systemsdk\PhpCPD\Exceptions\ProcessingResultException;

use function array_keys;
use function count;
use function file_get_contents;
use function is_array;
use function ord;
use function substr_count;
use function token_get_all;
use function uniqid;

use const T_ATTRIBUTE;
use const T_VARIABLE;

/**
 * The suffix tree strategy was implemented in PHP for PHPCPD by Olle Härstedt.
 *
 * This PHP implementation is based on the Java implementation archived that is available at
 * https://www.cqse.eu/en/news/blog/conqat-end-of-life/ under the Apache License 2.0.
 *
 * The aforementioned Java implementation is based on the algorithm described in
 * https://dl.acm.org/doi/10.1109/ICSE.2009.5070547. This paper is available at
 * https://www.cqse.eu/fileadmin/content/news/publications/2009-do-code-clones-matter.pdf.
 */
final class SuffixTreeStrategy extends AbstractStrategy
{
    use ProgressBarTrait;

    private const string PROGRESS_BAR_SEARCH_CLONES_TITLE = 'Search for clones';
    private const string PROGRESS_BAR_PROCESS_CLONES_TITLE = 'Clones processing';
    private const string PROGRESS_BAR_POST_PROCESS_DONE_TITLE = 'Post process done';

    /**
     * @var array<int, AbstractToken>
     */
    private array $word = [];

    /**
     * @var array<string, int>
     */
    private array $fileEndPositions = [];

    private ?CodeCloneMap $result = null;

    public function processFile(string $file, CodeCloneMap $result): void
    {
        $content = (string)file_get_contents($file);
        $suppressedRanges = $this->guard->getSuppressedRanges($file, $content);
        $hasSuppressed = $suppressedRanges !== [];

        foreach ($suppressedRanges as $range) {
            $result->addSuppressed($range['end'] - $range['start'] + 1);
        }
        $tokens = token_get_all($content);
        $attributeDepth = 0;
        $wasSuppressed = false;
        // Line on which the next single-character token starts. token_get_all() reports the line only for
        // array tokens, so it is the start line of the previous array token plus the newlines it contains
        // (e.g. a T_WHITESPACE "\n    " before a "}" ends on the next line).
        $lastTokenLine = 0;

        $result->addToNumberOfLines(substr_count($content, "\n"));

        unset($content);

        foreach (array_keys($tokens) as $key) {
            /** @var array{0: int, 1:string, 2:int}|string $token */
            $token = $tokens[$key];

            if (is_array($token)) {
                $tokenLine = (int)$token[2];
                $lastTokenLine = $tokenLine + substr_count($token[1], "\n");

                // 1. Check for #[SuppressCpd] and insert a barrier wall
                if ($hasSuppressed && $this->guard->isLineSuppressed($file, $tokenLine)) {
                    if (!$wasSuppressed) {
                        // Insert a unique fake barrier token.
                        // It has ID -1 and an absolutely unique value, so the Suffix Tree
                        // will never find a match for it and will stop the clone search at this point.
                        $this->word[] = new Token(
                            -1,
                            'T_SUPPRESSED_BARRIER',
                            $tokenLine,
                            $file,
                            uniqid('barrier_', true)
                        );
                        $wasSuppressed = true;
                    }

                    continue; // Skip the actual token, keeping it out of the engine
                }

                // Exited the suppressed zone
                $wasSuppressed = false;

                // 2. Handle PHP 8 Attributes entry
                if ($token[0] === T_ATTRIBUTE) {
                    $attributeDepth = 1; // Start depth counting

                    continue; // Skip the T_ATTRIBUTE token itself
                }

                // 3. Record valid tokens (only if we are NOT inside an attribute)
                if ($attributeDepth === 0 && !isset($this->tokensIgnoreList[$token[0]])) {
                    $tokenValue = $token[1];

                    if ($token[0] === T_VARIABLE && $this->config->fuzzy()) {
                        $tokenValue = 'variable';
                    }

                    $this->word[] = new Token(
                        $token[0],
                        token_name($token[0]),
                        $tokenLine,
                        $file,
                        $tokenValue
                    );
                }
            } else {
                // 4. Handle single-character string tokens (e.g., '+', '*', '{', '[')
                $tokenLine = $lastTokenLine > 0 ? $lastTokenLine : 1;

                if ($hasSuppressed && $this->guard->isLineSuppressed($file, $tokenLine)) {
                    continue;
                }

                if ($attributeDepth > 0) {
                    // This safely calculates the nesting level of arrays inside attributes
                    if ($token === '[') {
                        $attributeDepth++;
                    } elseif ($token === ']') {
                        $attributeDepth--;
                    }
                } else {
                    // FIX: Process single-character operators to distinguish math/logic differences
                    $this->word[] = new Token(
                        ord($token),
                        $token,
                        $tokenLine,
                        $file,
                        $token
                    );
                }
            }
        }

        $lastIndex = count($this->word) - 1;

        if ($lastIndex >= 0 && $this->word[$lastIndex]->file === $file) {
            $this->fileEndPositions[$file] = $lastIndex;

            if ($this->word[$lastIndex]->tokenCode !== -1) {
                $this->word[] = new Token(
                    -1,
                    'T_EOF_BARRIER',
                    $this->word[$lastIndex]->line,
                    $file,
                    uniqid('eof_', true)
                );
            }
        }

        $this->result = $result;
    }

    /**
     * @throws MissingResultException
     * @throws ProcessingResultException
     */
    public function postProcess(bool $useProgressBar): void
    {
        if (empty($this->result)) {
            throw new MissingResultException('Missing result');
        }

        $totalSteps = 2;

        if ($useProgressBar) {
            $this->progressBar(0, $totalSteps, self::PROGRESS_BAR_SEARCH_CLONES_TITLE);
        }

        // Sentinel = End of word
        $this->word[] = new Sentinel();

        $cloneInfos = new ApproximateCloneDetectingSuffixTree($this->word)->findClones(
            $this->config->minTokens(),
            $this->config->editDistance(),
            $this->config->headEquality()
        );

        if ($useProgressBar) {
            $this->progressBar(1, $totalSteps, self::PROGRESS_BAR_PROCESS_CLONES_TITLE);
        }

        foreach ($cloneInfos as $cloneInfo) {
            $others = $cloneInfo->otherClones;

            // Get the exact boundaries of the Original (Head) with O(1) protection against out-of-bounds
            $cloneLength = $this->processCloneLength($cloneInfo->position, $cloneInfo->length, $cloneInfo->token->file);
            $headLastToken = $this->getLastToken($cloneInfo->position, $cloneLength);
            $headLines = $headLastToken->line + 1 - $cloneInfo->token->line;

            // If the clone size meets our limits
            if ($headLines >= $this->config->minLines()) {
                // Add all copies to the result
                for ($j = 0, $count = $others->size(); $j < $count; $j++) {
                    /** @var int $otherPosition */
                    $otherPosition = $others->getFirst($j);
                    /** @var int $otherLength */
                    $otherLength = $others->getSecond($j);
                    $otherToken = $this->word[$otherPosition];

                    // Calculate exact boundaries for each copy using its own token length:
                    // with edit distance > 0 the copies may differ in length from the head.
                    $otherCloneLength = $this->processCloneLength($otherPosition, $otherLength, $otherToken->file);
                    $otherLastToken = $this->getLastToken($otherPosition, $otherCloneLength);
                    $otherLines = $otherLastToken->line + 1 - $otherToken->line;

                    /** @phpstan-ignore method.nonObject */
                    $this->result->add(
                        new CodeClone(
                            new CodeCloneFile(
                                $cloneInfo->token->file,
                                $cloneInfo->token->line,
                                $cloneInfo->token->line + $headLines
                            ),
                            new CodeCloneFile($otherToken->file, $otherToken->line, $otherToken->line + $otherLines),
                            $headLines,
                            $cloneLength
                        )
                    );
                }
            }
        }

        if ($useProgressBar) {
            $this->progressBar(2, $totalSteps, self::PROGRESS_BAR_POST_PROCESS_DONE_TITLE);
        }
    }

    private function processCloneLength(int $position, int $cloneLength, string $file): int
    {
        if (!isset($this->fileEndPositions[$file])) {
            return $cloneLength;
        }

        $maxAllowedLength = $this->fileEndPositions[$file] - $position + 1;

        if ($cloneLength > $maxAllowedLength) {
            return $maxAllowedLength;
        }

        return $cloneLength;
    }

    private function getLastToken(int $position, int $cloneLength): AbstractToken
    {
        $lastToken = $this->word[$position + $cloneLength - 1];
        // If we stumbled upon the Sentinel or a barrier token, rewind one step.
        if ($lastToken instanceof Sentinel || $lastToken->tokenCode === -1) {
            $lastToken = $this->word[$position + $cloneLength - 2];
        }

        return $lastToken;
    }
}
