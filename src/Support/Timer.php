<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Support;

use Systemsdk\PhpCPD\Exceptions\TimerException;

use function array_pop;
use function hrtime;

final class Timer
{
    /**
     * @var list<int|float>
     */
    private array $startedAt = [];

    public function start(): void
    {
        $this->startedAt[] = hrtime(true);
    }

    /**
     * @throws TimerException
     */
    public function stop(): Duration
    {
        $startTime = array_pop($this->startedAt);

        if ($startTime === null) {
            throw TimerException::notStarted();
        }

        return Duration::fromNanoseconds(hrtime(true) - $startTime);
    }
}
