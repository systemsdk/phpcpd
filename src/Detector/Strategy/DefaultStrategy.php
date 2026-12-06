<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Detector\Strategy;

use Systemsdk\PhpCPD\CodeClone;
use Systemsdk\PhpCPD\CodeCloneFile;
use Systemsdk\PhpCPD\CodeCloneMap;
use Systemsdk\PhpCPD\Exceptions\ProcessingResultException;

use function array_key_first;
use function array_keys;
use function count;
use function crc32;
use function file_get_contents;
use function intdiv;
use function is_array;
use function is_int;
use function min;
use function ord;
use function pack;
use function strlen;
use function substr;
use function substr_count;
use function token_get_all;
use function uniqid;
use function unpack;

use const T_ATTRIBUTE;
use const T_VARIABLE;

/**
 *  This is a Rabin-Karp with an additional normalization steps before the hashing happens.
 *
 *  1. Tokenization
 *  2. Deletion of logic neutral tokens like T_CLOSE_TAG;T_COMMENT; T_DOC_COMMENT; T_INLINE_HTML; T_NS_SEPARATOR;
 *      T_OPEN_TAG; T_OPEN_TAG_WITH_ECHO; T_USE; T_WHITESPACE;
 *  3. If needed deletion of variable names
 *  4. Normalization of token + value using crc32
 *  5. Now the classic Rabin-Karp hashing takes place
 */
final class DefaultStrategy extends AbstractStrategy
{
    /**
     * Window hash => [file, real start line, token index] of the first occurrence of this window.
     *
     * @var array<string, array{0: string, 1: int, 2: int}>
     */
    private array $hashes = [];

    /**
     * File => real (physical) start line of every hashed token, packed as unsigned 32-bit big endian integers
     * (4 bytes per token, much less memory than a PHP array). It is needed to calculate the end line of the
     * first occurrence of a clone from its own tokens: the same tokens can span a different number of lines
     * in another file (multi-line attributes, comments, formatting).
     *
     * @var array<string, string>
     */
    private array $tokenRealLines = [];

    /**
     * File => normalized hash of every hashed token, packed the same way. It is used to check that a run of
     * matching windows really continues the same first occurrence (consecutive windows may match different places).
     *
     * @var array<string, string>
     */
    private array $tokenHashes = [];

    /**
     * @throws ProcessingResultException
     */
    public function processFile(string $file, CodeCloneMap $result): void
    {
        $buffer = (string)file_get_contents($file);
        $suppressedRanges = $this->guard->getSuppressedRanges($file, $buffer);
        $hasSuppressed = $suppressedRanges !== [];

        foreach ($suppressedRanges as $range) {
            $result->addSuppressed($range['end'] - $range['start'] + 1);
        }
        /** @var array<int, int> $currentTokenPositions */
        $currentTokenPositions = [];
        /** @var array<int, int> $currentTokenRealPositions */
        $currentTokenRealPositions = [];

        /** @var array<int, int> $tokenHashes */
        $tokenHashes = [];

        $tokens = token_get_all($buffer);
        $tokenNr = 0;
        $lastTokenLine = 0;
        // Line on which the next single-character token starts. token_get_all() reports the line only for
        // array tokens, so it is the start line of the previous array token plus the newlines it contains
        // (e.g. a T_WHITESPACE "\n    " before a "}" ends on the next line).
        $nextCharLine = 0;
        $attributeDepth = 0;
        $wasSuppressed = false;

        $result->addToNumberOfLines(substr_count($buffer, "\n"));

        unset($buffer);

        foreach (array_keys($tokens) as $key) {
            /** @var array{0: int, 1:string, 2:int}|string $token */
            $token = $tokens[$key];

            if (is_array($token)) {
                $tokenLine = (int)$token[2];
                $nextCharLine = $tokenLine + substr_count($token[1], "\n");

                // If the current line is protected by #[SuppressCpd]
                if ($hasSuppressed && $this->guard->isLineSuppressed($file, $tokenLine)) {
                    // If we JUST entered the suppressed zone, place a Barrier Wall
                    if (!$wasSuppressed) {
                        if ($tokenNr === 0) {
                            $currentTokenPositions[$tokenNr] = 0;
                        } else {
                            $currentTokenPositions[$tokenNr] = $currentTokenPositions[$tokenNr - 1];
                        }

                        $currentTokenRealPositions[$tokenNr] = $tokenLine;

                        // Create a globally unique token (Barrier) to poison any sliding window
                        // that tries to cross this area. This prevents wormhole bugs.
                        $tokenHashes[] = (crc32(uniqid('barrier', true)) ^ 255) & 0x7FFFFFFF;
                        $tokenNr++;
                        $wasSuppressed = true;
                    }

                    $lastTokenLine = $tokenLine;

                    continue; // Skip the actual token, keeping it out of the engine
                }

                // We are in normal code, reset the flag
                $wasSuppressed = false;

                // 2. Handle PHP 8 Attributes entry
                if ($token[0] === T_ATTRIBUTE) {
                    $attributeDepth = 1; // Start depth counting
                    $lastTokenLine = $tokenLine;

                    continue; // Skip the T_ATTRIBUTE token itself
                }

                // 3. Record valid tokens (only if we are NOT inside an attribute)
                if ($attributeDepth === 0 && !isset($this->tokensIgnoreList[$token[0]])) {
                    if ($tokenNr === 0) {
                        $currentTokenPositions[$tokenNr] = $tokenLine - $lastTokenLine;
                    } else {
                        $currentTokenPositions[$tokenNr] = $currentTokenPositions[$tokenNr - 1] + $tokenLine
                            - $lastTokenLine;
                    }

                    $currentTokenRealPositions[$tokenNr++] = $tokenLine;

                    if ($token[0] === T_VARIABLE && $this->config->fuzzy()) {
                        $token[1] = 'variable';
                    }

                    $tokenHashes[] = (crc32($token[1]) ^ ($token[0] & 255)) & 0x7FFFFFFF;
                }

                $lastTokenLine = $tokenLine;
            } else {
                // 4. Handle single-character string tokens (e.g., '+', '*', '{', '[')
                $tokenLine = $nextCharLine > 0 ? $nextCharLine : 1;

                if ($hasSuppressed && $this->guard->isLineSuppressed($file, $tokenLine)) {
                    $lastTokenLine = $tokenLine;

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
                    // FIX: Add single-character operators to the token stream for Rabin-Karp hashing.
                    // The logical position advances the same way as for array tokens, so a "}" that
                    // starts a new line moves the clone end to that line.
                    if ($tokenNr === 0) {
                        $currentTokenPositions[$tokenNr] = 0;
                    } else {
                        $currentTokenPositions[$tokenNr] = $currentTokenPositions[$tokenNr - 1] + $tokenLine
                            - $lastTokenLine;
                    }

                    $currentTokenRealPositions[$tokenNr++] = $tokenLine;

                    // Use the ASCII value of the character as its token type
                    $tokenHashes[] = (crc32($token) ^ (ord($token) & 255)) & 0x7FFFFFFF;
                }

                $lastTokenLine = $tokenLine;
            }
        }

        $count = count($currentTokenPositions);
        $minTokens = $this->config->minTokens();

        if ($count < $minTokens) {
            return;
        }

        // Registered before hashing, so that a clone whose first occurrence is in this same file can use it too
        $this->tokenRealLines[$file] = pack('N*', ...$currentTokenRealPositions);
        $this->tokenHashes[$file] = pack('N*', ...$tokenHashes);

        // ---------------------------------------------------------
        // DOUBLE POLYNOMIAL ROLLING HASH SETUP (O(1) sliding window)
        // ---------------------------------------------------------
        $base1 = 31;
        $mod1 = 2147483647; // 2^31 - 1
        $base2 = 37;
        $mod2 = 2147483629; // 2^31 - 19

        $power1 = 1;
        $power2 = 1;
        for ($i = 0; $i < $minTokens - 1; $i++) {
            $power1 = ($power1 * $base1) % $mod1;
            $power2 = ($power2 * $base2) % $mod2;
        }

        $hash1 = 0;
        $hash2 = 0;

        // Initial window hash computation
        for ($i = 0; $i < $minTokens; $i++) {
            $hash1 = (($hash1 * $base1) % $mod1 + ($tokenHashes[$i] % $mod1)) % $mod1;
            $hash2 = (($hash2 * $base2) % $mod2 + ($tokenHashes[$i] % $mod2)) % $mod2;
        }

        // Window start token => window hash for every window of the current run of matching windows
        /** @var array<int, string> $runHashes */
        $runHashes = [];
        $tokenNr = 0;

        while ($tokenNr <= $count - $minTokens) {
            $hash = pack('NN', $hash1, $hash2);

            if (isset($this->hashes[$hash])) {
                $runHashes[$tokenNr] = $hash;
            } else {
                if ($runHashes !== []) {
                    $this->processResult(
                        $result,
                        $runHashes,
                        $tokenNr,
                        $currentTokenPositions,
                        $currentTokenRealPositions,
                        $file
                    );
                    $runHashes = [];
                }

                $this->hashes[$hash] = [$file, $currentTokenRealPositions[$tokenNr], $tokenNr];
            }

            // ROLLING THE HASH: O(1) update for the next iteration
            if ($tokenNr < $count - $minTokens) {
                $outToken = $tokenHashes[$tokenNr];
                $inToken = $tokenHashes[$tokenNr + $minTokens];

                // Roll Hash 1: Subtract old token, shift left, add new token
                $sub1 = ($outToken % $mod1 * $power1) % $mod1;
                $hash1 = ($hash1 - $sub1) % $mod1;
                if ($hash1 < 0) {
                    $hash1 += $mod1;
                }
                $hash1 = ($hash1 * $base1) % $mod1;
                $hash1 = ($hash1 + ($inToken % $mod1)) % $mod1;

                // Roll Hash 2: Subtract old token, shift left, add new token
                $sub2 = ($outToken % $mod2 * $power2) % $mod2;
                $hash2 = ($hash2 - $sub2) % $mod2;
                if ($hash2 < 0) {
                    $hash2 += $mod2;
                }
                $hash2 = ($hash2 * $base2) % $mod2;
                $hash2 = ($hash2 + ($inToken % $mod2)) % $mod2;
            }

            $tokenNr++;
        }

        if ($runHashes !== []) {
            $this->processResult(
                $result,
                $runHashes,
                $tokenNr,
                $currentTokenPositions,
                $currentTokenRealPositions,
                $file
            );
        }
    }

    /**
     * Reports a run of consecutive matching windows that ends before the window $tokenNr.
     *
     * Every window of the run matches some earlier place, but not necessarily the same one: the run may continue
     * with windows that match another place (e.g. the end of one method and the start of the next method exist
     * together elsewhere). So the run is compared token by token with the first occurrence of its first window,
     * and where they differ the rest of the run is re-anchored on the first occurrence of the window starting there.
     * As a result both occurrences of every reported clone have exactly the same tokens, each with its own lines.
     *
     * @param array<int, string> $runHashes window start token => window hash, for every window of the run
     * @param array<int, int> $currentTokenPositions
     * @param array<int, int> $currentTokenRealPositions
     *
     * @throws ProcessingResultException
     */
    private function processResult(
        CodeCloneMap $result,
        array $runHashes,
        int $tokenNr,
        array $currentTokenPositions,
        array $currentTokenRealPositions,
        string $file
    ): void {
        $minTokens = $this->config->minTokens();
        $lastWindow = $tokenNr - 1;
        $lastToken = $lastWindow + $minTokens - 1;
        $tokenHashes = $this->tokenHashes[$file];
        $runStart = (int)array_key_first($runHashes);
        $position = $runStart;
        $extendBackward = false;

        while ($position <= $lastWindow) {
            [$fileA, $firstLineA, $firstTokenA] = $this->hashes[$runHashes[$position]];

            if ($extendBackward) {
                // The clone that covers the rest of the run starts with the window found for it, but the tokens
                // before it can be equal to the tokens before its first occurrence too: start where they differ
                $extendBackward = false;
                $backward = self::commonSuffixLength(
                    $this->tokenHashes[$fileA],
                    $firstTokenA,
                    $tokenHashes,
                    $position,
                    $position - $runStart
                );

                if ($backward > 0) {
                    $position -= $backward;
                    $firstTokenA -= $backward;
                    $firstLineA = self::packedValue($this->tokenRealLines[$fileA], $firstTokenA);
                }
            }

            $length = self::commonPrefixLength(
                $this->tokenHashes[$fileA],
                $firstTokenA,
                $tokenHashes,
                $position,
                $lastToken + 1 - $position
            );

            if ($length < $minTokens) {
                // Only possible on a hash collision: the window is not a real duplicate
                $position++;

                continue;
            }

            $this->addClone(
                $result,
                $file,
                $position,
                $position + $length - 1,
                $fileA,
                $firstLineA,
                $firstTokenA,
                $currentTokenPositions,
                $currentTokenRealPositions
            );

            $end = $position + $length;

            if ($end <= $lastWindow || $end > $lastToken) {
                $position = $end;

                continue;
            }

            // The rest of the run ($end..$lastToken) is duplicated too, but no window of the run starts there.
            // Continue with the earliest window of the run whose first occurrence reaches beyond this clone,
            // otherwise these tokens would be lost.
            $position = $this->nextWindowReachingBeyond(
                $runHashes,
                $tokenHashes,
                $position,
                $end,
                $lastWindow,
                $lastToken,
                $fileA,
                $firstTokenA - $position
            );
            $extendBackward = true;
        }
    }

    /**
     * Returns the earliest window after $position whose first occurrence has at least $minTokens equal tokens and
     * reaches beyond $end, or $lastWindow + 1 if there is none.
     *
     * @param array<int, string> $runHashes
     */
    private function nextWindowReachingBeyond(
        array $runHashes,
        string $tokenHashes,
        int $position,
        int $end,
        int $lastWindow,
        int $lastToken,
        string $fileA,
        int $shiftA
    ): int {
        $minTokens = $this->config->minTokens();

        for ($window = $position + 1; $window <= $lastWindow; $window++) {
            [$fileW, , $firstTokenW] = $this->hashes[$runHashes[$window]];

            // Same first occurrence, only shifted: it ends at $end as well
            if ($fileW === $fileA && $firstTokenW - $window === $shiftA) {
                continue;
            }

            $length = self::commonPrefixLength(
                $this->tokenHashes[$fileW],
                $firstTokenW,
                $tokenHashes,
                $window,
                $lastToken + 1 - $window
            );

            if ($length >= $minTokens && $window + $length > $end) {
                return $window;
            }
        }

        return $lastWindow + 1;
    }

    /**
     * @param array<int, int> $currentTokenPositions
     * @param array<int, int> $currentTokenRealPositions
     *
     * @throws ProcessingResultException
     */
    private function addClone(
        CodeCloneMap $result,
        string $file,
        int $firstToken,
        int $lastToken,
        string $fileA,
        int $firstLineA,
        int $firstTokenA,
        array $currentTokenPositions,
        array $currentTokenRealPositions
    ): void {
        $firstRealLine = $currentTokenRealPositions[$firstToken];
        // Logical lines (comments and suppressed code are not counted) are used for the --min-lines check
        $numLines = $currentTokenPositions[$lastToken] + 1 - $currentTokenPositions[$firstToken];

        if (($fileA === $file && $firstLineA === $firstRealLine) || $numLines < $this->config->minLines()) {
            return;
        }

        // The first occurrence has the same tokens, but its own lines: the same tokens can span a different
        // number of lines there (e.g. multi-line attributes, comments or other formatting between them).
        $lastRealLineA = self::packedValue($this->tokenRealLines[$fileA], $firstTokenA + $lastToken - $firstToken);
        $numberOfLinesA = $lastRealLineA + 1 - $firstLineA;

        $result->add(
            new CodeClone(
                new CodeCloneFile($fileA, $firstLineA, $lastRealLineA + 1),
                new CodeCloneFile($file, $firstRealLine, $currentTokenRealPositions[$lastToken] + 1),
                $numberOfLinesA,
                $lastToken + 1 - $firstToken,
                // Only copies of exactly the same tokens of the first occurrence are copies of each other. The text of
                // its lines is not enough: matches of different tokens can start and end on the same lines.
                $fileA . ':' . $firstTokenA . ':' . ($lastToken + 1 - $firstToken)
            )
        );
    }

    /**
     * Number of equal tokens at the given positions of two packed token sequences (4 bytes per token),
     * at most $maxLength.
     */
    private static function commonPrefixLength(
        string $tokensA,
        int $positionA,
        string $tokensB,
        int $positionB,
        int $maxLength
    ): int {
        $maxLength = min(
            $maxLength,
            intdiv(strlen($tokensA), 4) - $positionA,
            intdiv(strlen($tokensB), 4) - $positionB
        );

        if ($maxLength <= 0) {
            return 0;
        }

        // Usual case: the whole run continues the first occurrence (a single comparison)
        if (substr($tokensA, $positionA * 4, $maxLength * 4) === substr($tokensB, $positionB * 4, $maxLength * 4)) {
            return $maxLength;
        }

        // Binary search of the longest equal prefix: the first $low tokens are equal, the first $high are not
        $low = 0;
        $high = $maxLength;

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if (substr($tokensA, $positionA * 4, $middle * 4) === substr($tokensB, $positionB * 4, $middle * 4)) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * Number of equal tokens directly before the given positions of two packed token sequences (4 bytes per token),
     * at most $maxLength.
     */
    private static function commonSuffixLength(
        string $tokensA,
        int $positionA,
        string $tokensB,
        int $positionB,
        int $maxLength
    ): int {
        $maxLength = min($maxLength, $positionA, $positionB);

        if ($maxLength <= 0) {
            return 0;
        }

        // Binary search of the longest equal suffix: the last $low tokens are equal, the last $high are not
        $low = 0;
        $high = $maxLength + 1;

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if (
                substr($tokensA, ($positionA - $middle) * 4, $middle * 4)
                === substr($tokensB, ($positionB - $middle) * 4, $middle * 4)
            ) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    private static function packedValue(string $packed, int $index): int
    {
        $values = unpack('N', $packed, $index * 4);
        $value = is_array($values) ? ($values[1] ?? 0) : 0;

        return is_int($value) ? $value : 0;
    }
}
