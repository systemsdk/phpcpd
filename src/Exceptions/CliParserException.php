<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Exceptions;

use RuntimeException;

use function implode;
use function sprintf;

final class CliParserException extends RuntimeException implements Exception
{
    /**
     * @param list<string> $similarOptions
     */
    public static function unknownOption(string $option, array $similarOptions = []): self
    {
        if ($similarOptions === []) {
            return new self(sprintf('Unknown option "%s"', $option));
        }

        return new self(
            sprintf(
                'Unknown option "%s". Most similar options are %s',
                $option,
                implode(', ', $similarOptions)
            )
        );
    }

    /**
     * @param list<string> $candidates
     */
    public static function ambiguousOption(string $option, array $candidates): self
    {
        return new self(
            sprintf(
                'Option "%s" is ambiguous. Similar options are: %s',
                $option,
                implode(', ', $candidates)
            )
        );
    }

    public static function missingArgument(string $option): self
    {
        return new self(sprintf('Required argument for option "%s" is missing', $option));
    }

    public static function unexpectedArgument(string $option): self
    {
        return new self(sprintf('Option "%s" does not allow an argument', $option));
    }
}
