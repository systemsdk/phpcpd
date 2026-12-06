<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Support;

use function intdiv;
use function is_int;
use function is_nan;
use function max;
use function round;
use function sprintf;

use const PHP_INT_MAX;

final readonly class Duration
{
    private const int NANOSECONDS_PER_MICROSECOND = 1_000;
    private const int NANOSECONDS_PER_MILLISECOND = 1_000_000;
    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;
    private const int MILLISECONDS_PER_SECOND = 1_000;
    private const int SECONDS_PER_MINUTE = 60;
    private const int MINUTES_PER_HOUR = 60;

    private function __construct(
        private int $nanoseconds
    ) {
    }

    public static function fromNanoseconds(int|float $nanoseconds): self
    {
        return new self(self::sanitizeNanoseconds($nanoseconds));
    }

    public static function fromMicroseconds(int|float $microseconds): self
    {
        return new self(self::sanitizeNanoseconds($microseconds * self::NANOSECONDS_PER_MICROSECOND));
    }

    public function asNanoseconds(): int
    {
        return $this->nanoseconds;
    }

    public function asMicroseconds(): float
    {
        return $this->nanoseconds / self::NANOSECONDS_PER_MICROSECOND;
    }

    public function asMilliseconds(): float
    {
        return $this->nanoseconds / self::NANOSECONDS_PER_MILLISECOND;
    }

    public function asSeconds(): float
    {
        return $this->nanoseconds / self::NANOSECONDS_PER_SECOND;
    }

    public function asString(): string
    {
        $totalMilliseconds = intdiv($this->nanoseconds, self::NANOSECONDS_PER_MILLISECOND);
        $milliseconds = $totalMilliseconds % self::MILLISECONDS_PER_SECOND;

        $totalSeconds = intdiv($totalMilliseconds, self::MILLISECONDS_PER_SECOND);
        $seconds = $totalSeconds % self::SECONDS_PER_MINUTE;

        $totalMinutes = intdiv($totalSeconds, self::SECONDS_PER_MINUTE);
        $minutes = $totalMinutes % self::MINUTES_PER_HOUR;
        $hours = intdiv($totalMinutes, self::MINUTES_PER_HOUR);

        if ($hours > 0) {
            return $milliseconds > 0
                ? sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $seconds, $milliseconds)
                : sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
        }

        return $milliseconds > 0
            ? sprintf('%02d:%02d.%03d', $minutes, $seconds, $milliseconds)
            : sprintf('%02d:%02d', $minutes, $seconds);
    }

    private static function sanitizeNanoseconds(int|float $nanoseconds): int
    {
        if (is_int($nanoseconds)) {
            return max(0, $nanoseconds);
        }

        if ($nanoseconds <= 0.0 || is_nan($nanoseconds)) {
            return 0;
        }

        if ($nanoseconds >= (float)PHP_INT_MAX) {
            return PHP_INT_MAX;
        }

        return (int)round($nanoseconds);
    }
}
