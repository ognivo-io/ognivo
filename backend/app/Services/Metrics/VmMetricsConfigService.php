<?php

declare(strict_types=1);

namespace App\Services\Metrics;

use App\Models\SystemSetting;
use App\Support\Cast;
use InvalidArgumentException;
use Throwable;

/**
 * Single source of truth for instance metrics feature flags, collection intervals,
 * VictoriaMetrics retention, available UI ranges, and query bucket planning.
 */
final class VmMetricsConfigService
{
    /**
     * Supported time range identifiers ordered from shortest to longest.
     *
     * @var list<string>
     */
    public const array SUPPORTED_RANGES = ['1h', '6h', '24h', '7d', '30d'];

    /**
     * Supported metric series identifiers exposed by the query API.
     *
     * @var list<string>
     */
    public const array SUPPORTED_METRICS = ['cpu', 'memory', 'disk_space', 'disk_io', 'network'];

    public const int MAX_POINTS_CAP = 500;

    /**
     * Determine whether instance metrics collection and query API are enabled.
     */
    public function isEnabled(): bool
    {
        /** @var mixed $setting */
        $setting = $this->getSystemSettingOrNull('metrics.enabled');
        if ($setting !== null) {
            return $setting === true || $setting === 'true' || $setting === 1 || $setting === '1';
        }

        return Cast::bool(config('metrics.enabled', true), true);
    }

    /**
     * Return the collection interval in seconds, clamped to [30, 300].
     */
    public function intervalSeconds(): int
    {
        $val = $this->getIntSetting('metrics.interval_seconds', 'metrics.interval_seconds', 60);

        return max(30, min(300, $val));
    }

    /**
     * Return the per-node hypervisor scrape HTTP timeout in seconds, clamped to [1, 10].
     */
    public function requestTimeoutSeconds(): int
    {
        $val = Cast::int(config('metrics.request_timeout_seconds', 10), 10);

        return max(1, min(10, $val));
    }

    /**
     * Return unified VictoriaMetrics retention in days (minimum 1).
     */
    public function retentionDays(): int
    {
        $val = Cast::int(config('metrics.retention_days', 35), 35);

        return max(1, $val);
    }

    /**
     * Determine whether deleting a VM immediately purges its VictoriaMetrics series.
     */
    public function purgeOnDelete(): bool
    {
        return Cast::bool(config('metrics.purge_on_delete', true), true);
    }

    public function victoriaMetricsUrl(): string
    {
        return rtrim(Cast::string(config('metrics.victoriametrics.url', 'http://victoriametrics:8428'), 'http://victoriametrics:8428'), '/');
    }

    public function victoriaMetricsHttpUser(): string
    {
        return Cast::string(config('metrics.victoriametrics.http_user', 'ognivo_metrics'), 'ognivo_metrics');
    }

    public function victoriaMetricsHttpPassword(): string
    {
        return Cast::string(config('metrics.victoriametrics.http_password', ''), '');
    }

    public function victoriaMetricsTimeoutSeconds(): int
    {
        return max(1, Cast::int(config('metrics.victoriametrics.timeout_seconds', 5), 5));
    }

    /**
     * Return the deduplication window in seconds for cross-tenant admin metric view audits (minimum 60).
     */
    public function auditWindowSeconds(): int
    {
        $val = Cast::int(config('metrics.audit_window_seconds', 900), 900);

        return max(60, $val);
    }

    /**
     * Return the list of UI time ranges supported by configured VictoriaMetrics retention.
     *
     * @return list<string>
     */
    public function availableRanges(): array
    {
        $retentionDays = $this->retentionDays();

        $checks = [
            '1h' => $retentionDays >= 1,
            '6h' => $retentionDays >= 1,
            '24h' => $retentionDays >= 1,
            '7d' => $retentionDays >= 7,
            '30d' => $retentionDays >= 30,
        ];

        $available = [];
        foreach ($checks as $range => $isSupported) {
            if ($isSupported) {
                $available[] = $range;
            }
        }

        return $available;
    }

    /**
     * Check whether a time range is currently available under configured retention.
     */
    public function isRangeAvailable(string $range): bool
    {
        return in_array($range, $this->availableRanges(), true);
    }

    /**
     * Resolve bucket width, bucket count, and refresh interval for a query range.
     *
     * @return array{
     *     range: string,
     *     tier: string,
     *     duration_seconds: int,
     *     tier_resolution_seconds: int,
     *     bucket_width_seconds: int,
     *     bucket_count: int,
     *     refresh_interval_seconds: int
     * }
     *
     * @throws InvalidArgumentException If the range is unsupported or maxPoints is outside [1, MAX_POINTS_CAP].
     */
    public function resolveQueryPlan(string $range, int $maxPoints = self::MAX_POINTS_CAP): array
    {
        if ($maxPoints < 1 || $maxPoints > self::MAX_POINTS_CAP) {
            throw new InvalidArgumentException(sprintf(
                'max_points must be between 1 and %d, got %d.',
                self::MAX_POINTS_CAP,
                $maxPoints,
            ));
        }

        $interval = $this->intervalSeconds();

        [$duration, $baseResolution, $refreshInterval] = match ($range) {
            '1h' => [3600, $interval, $interval],
            '6h' => [21600, $interval, $interval],
            '24h' => [86400, 300, 300],
            '7d' => [604800, 300, 3600],
            '30d' => [2592000, 3600, 3600],
            default => throw new InvalidArgumentException(sprintf('Unsupported metrics range "%s".', $range)),
        };

        $nativePoints = max(1, intdiv($duration, $baseResolution));
        $multiplier = max(1, (int) ceil($nativePoints / $maxPoints));
        $bucketWidth = $multiplier * $baseResolution;
        $bucketCount = max(1, intdiv($duration, $bucketWidth));

        return [
            'range' => $range,
            'tier' => 'victoriametrics',
            'duration_seconds' => $duration,
            'tier_resolution_seconds' => $baseResolution,
            'bucket_width_seconds' => $bucketWidth,
            'bucket_count' => $bucketCount,
            'refresh_interval_seconds' => $refreshInterval,
        ];
    }

    /**
     * Resolve an integer setting from SystemSetting with fallback to config().
     */
    private function getIntSetting(string $settingKey, string $configKey, int $default): int
    {
        /** @var mixed $setting */
        $setting = $this->getSystemSettingOrNull($settingKey);

        return is_numeric($setting)
            ? (int) $setting
            : Cast::int(config($configKey, $default), $default);
    }

    /**
     * Read a SystemSetting safely, returning null when the settings table is unavailable.
     */
    private function getSystemSettingOrNull(string $key): mixed
    {
        try {
            return SystemSetting::getSetting($key);
        } catch (Throwable) {
            return null;
        }
    }
}
