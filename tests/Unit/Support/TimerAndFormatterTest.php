<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Systemsdk\PhpCPD\Exceptions\TimerException;
use Systemsdk\PhpCPD\Support\Duration;
use Systemsdk\PhpCPD\Support\ResourceUsageFormatter;
use Systemsdk\PhpCPD\Support\Timer;

use const INF;
use const NAN;
use const PHP_INT_MAX;

final class TimerAndFormatterTest extends TestCase
{
    public function testDurationConversionsAndFormatting(): void
    {
        $zero = Duration::fromNanoseconds(0);
        self::assertSame(0, $zero->asNanoseconds());
        self::assertSame('00:00', $zero->asString());

        $negative = Duration::fromNanoseconds(-500);
        self::assertSame(0, $negative->asNanoseconds());
        self::assertSame('00:00', $negative->asString());

        $subMillisecond = Duration::fromNanoseconds(999_999);
        self::assertSame(999_999, $subMillisecond->asNanoseconds());
        self::assertSame('00:00', $subMillisecond->asString());

        $subSecond = Duration::fromMicroseconds(373_000);
        self::assertSame(373_000_000, $subSecond->asNanoseconds());
        self::assertSame(373_000.0, $subSecond->asMicroseconds());
        self::assertSame(373.0, $subSecond->asMilliseconds());
        self::assertSame(0.373, $subSecond->asSeconds());
        self::assertSame('00:00.373', $subSecond->asString());

        $minutesWithoutMillis = Duration::fromNanoseconds(125_000_000_000);
        self::assertSame('02:05', $minutesWithoutMillis->asString());

        $nearMinute = Duration::fromNanoseconds(59_999_000_000);
        self::assertSame('00:59.999', $nearMinute->asString());

        $multiHour = Duration::fromNanoseconds(3_723_045_000_000);
        self::assertSame('01:02:03.045', $multiHour->asString());

        $exactHour = Duration::fromNanoseconds(3_600_000_000_000);
        self::assertSame('01:00:00', $exactHour->asString());

        $hundredHours = Duration::fromNanoseconds(360_000_000_000_000);
        self::assertSame('100:00:00', $hundredHours->asString());
    }

    public function testDurationFloatSanitizationAndRounding(): void
    {
        self::assertSame(1_500_001, Duration::fromNanoseconds(1_500_000.6)->asNanoseconds());
        self::assertSame(20, Duration::fromMicroseconds(0.01999)->asNanoseconds());
        self::assertSame(0, Duration::fromNanoseconds(NAN)->asNanoseconds());
        self::assertSame(0, Duration::fromNanoseconds(-INF)->asNanoseconds());
        self::assertSame(0, Duration::fromNanoseconds(-0.5)->asNanoseconds());
        self::assertSame(PHP_INT_MAX, Duration::fromNanoseconds(INF)->asNanoseconds());
        self::assertSame(PHP_INT_MAX, Duration::fromNanoseconds(1.0e25)->asNanoseconds());
        self::assertSame(0, Duration::fromMicroseconds(NAN)->asNanoseconds());
        self::assertSame(0, Duration::fromMicroseconds(-2.5)->asNanoseconds());
        self::assertSame(PHP_INT_MAX, Duration::fromMicroseconds(PHP_INT_MAX)->asNanoseconds());
    }

    public function testTimerMeasuresElapsedTimeAndSupportsStack(): void
    {
        $timer = new Timer();
        $timer->start();
        $timer->start();

        $inner = $timer->stop();
        $outer = $timer->stop();

        self::assertGreaterThanOrEqual(0, $inner->asNanoseconds());
        self::assertGreaterThanOrEqual($inner->asNanoseconds(), $outer->asNanoseconds());
    }

    public function testTimerThrowsWhenStoppedBeforeStart(): void
    {
        $timer = new Timer();

        try {
            $timer->stop();
            self::fail('Expected TimerException was not thrown.');
        } catch (TimerException $exception) {
            self::assertSame('Timer::start() has to be called before Timer::stop()', $exception->getMessage());
        }
    }

    public function testResourceUsageFormatterFormatsMemoryUnitsAndOutput(): void
    {
        $formatter = new ResourceUsageFormatter();

        self::assertSame('0 bytes', $formatter->formatBytes(-100));
        self::assertSame('0 bytes', $formatter->formatBytes(0));
        self::assertSame('1 byte', $formatter->formatBytes(1));
        self::assertSame('512 bytes', $formatter->formatBytes(512));
        self::assertSame('1023 bytes', $formatter->formatBytes(1_023));
        self::assertSame('1.00 KB', $formatter->formatBytes(1_024));
        self::assertSame('1.00 MB', $formatter->formatBytes(1_048_576));
        self::assertSame('10.50 MB', $formatter->formatBytes(11_010_048));
        self::assertSame('1.00 GB', $formatter->formatBytes(1_073_741_824));
        self::assertSame('2.00 GB', $formatter->formatBytes(2_147_483_648));

        $usage = $formatter->resourceUsage(Duration::fromNanoseconds(250_000_000));
        self::assertMatchesRegularExpression('/^Time: 00:00\.250, Memory: \d+(\.\d{2})? (bytes?|KB|MB|GB)$/', $usage);
    }
}
