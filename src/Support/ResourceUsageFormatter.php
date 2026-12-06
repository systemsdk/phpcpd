<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Support;

use function max;
use function memory_get_peak_usage;
use function sprintf;

final readonly class ResourceUsageFormatter
{
    private const int BYTES_PER_GB = 1_073_741_824;
    private const int BYTES_PER_MB = 1_048_576;
    private const int BYTES_PER_KB = 1_024;

    public function resourceUsage(Duration $duration): string
    {
        return sprintf(
            'Time: %s, Memory: %s',
            $duration->asString(),
            $this->formatBytes(memory_get_peak_usage(true))
        );
    }

    public function formatBytes(int $bytes): string
    {
        $clampedBytes = max(0, $bytes);

        return match (true) {
            $clampedBytes >= self::BYTES_PER_GB => sprintf('%.2f GB', $clampedBytes / self::BYTES_PER_GB),
            $clampedBytes >= self::BYTES_PER_MB => sprintf('%.2f MB', $clampedBytes / self::BYTES_PER_MB),
            $clampedBytes >= self::BYTES_PER_KB => sprintf('%.2f KB', $clampedBytes / self::BYTES_PER_KB),
            $clampedBytes === 1 => '1 byte',
            default => $clampedBytes . ' bytes',
        };
    }
}
