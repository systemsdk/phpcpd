<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Exceptions;

use RuntimeException;

final class TimerException extends RuntimeException implements Exception
{
    public static function notStarted(): self
    {
        return new self('Timer::start() has to be called before Timer::stop()');
    }
}
