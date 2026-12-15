<?php

declare(strict_types=1);

namespace App\Services\Metrics;

use App\Contracts\MetricsStoreInterface;
use App\DTO\Metrics\VmMetricBucketDTO;
use App\Models\VirtualMachine;
use App\Support\Cast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Queries VM telemetry series from VictoriaMetrics with dynamic bucket widening,
 * capacity total resolution via Redis/VM attributes, and explicit gap/unavailability markers.
 */
final class VmMetricsQueryService
{
    /**
     * Metric availability bitmask mapping for each internal metric key.
     *
     * @var array<string, int>
     */
    private const array SERIES_AVAIL_BITS = [
        'cpu' => VmMetricsCollectorService::BIT_CPU,
        'memory' => VmMetricsCollectorService::BIT_RAM,
        'disk_space' => VmMetricsCollectorService::BIT_DISK_SPACE,
        'disk_io' => VmMetricsCollectorService::BIT_DISK_IO,
        'network' => VmMetricsCollectorService::BIT_NETWORK,
    ];

    /**
     * @var list<string>
     */
    private const array METRIC_KEYS = ['cpu', 'ram', 'disk', 'disk_read', 'disk_write', 'net_rx', 'net_tx'];

    public function __construct(
        private readonly ?VmMetricsConfigService $config = null,
        private readonly ?MetricsStoreInterface $store = null,
    ) {}

    /**
     * Query VM telemetry metrics for a given time range, requested metric groups, and point budget.
     *
     * @param  list<string>|null  $requestedMetrics
     * @return array{
     *     virtual_machine_id: int,
     *     instance_type: string,
     *     status: string,
     *     range: string,
     *     tier: string,
     *     bucket_width_seconds: int,
     *     refresh_interval_seconds: int,
     *     available_ranges: list<string>,
     *     last_sample_at: string|null,
     *     totals: array{
     *         cpu_cores: int,
     *         memory_total_bytes: int,
     *         disk_total_bytes: int
     *     },
     *     series: array<string, array<string, mixed>>
     * }
     */
    public function query(
        VirtualMachine $vm,
        string $range = '1h',
        ?array $requestedMetrics = null,
        int $maxPoints = 500,
        ?int $nowEpoch = null,
    ): array {
        $cfg = $this->config ?? app(VmMetricsConfigService::class);
        $plan = $cfg->resolveQueryPlan($range, $maxPoints);
        $metrics = $requestedMetrics !== null && $requestedMetrics !== []
            ? array_values(array_intersect(VmMetricsConfigService::SUPPORTED_METRICS, $requestedMetrics))
            : VmMetricsConfigService::SUPPORTED_METRICS;

        $now = $nowEpoch ?? time();
        $step = $plan['bucket_width_seconds'];
        $count = $plan['bucket_count'];
        $endTs = intdiv($now, $step) * $step;
        $startTs = $endTs - (($count - 1) * $step);

        $storeResult = ($this->store ?? app(MetricsStoreInterface::class))->queryBuckets(
            virtualMachineId: $vm->id,
            tenantId: $vm->user_id,
            startTs: $startTs,
            endTs: $endTs,
            stepSeconds: $step,
            retentionDays: $cfg->retentionDays(),
        );

        /** @var list<int> $gridTimestamps */
        $gridTimestamps = [];
        /** @var array<int, array{
         *     has_rows: bool,
         *     avail_mask: int,
         *     metrics: array<string, array{avg: float|int|null, min: float|int|null, max: float|int|null}>
         * }> $buckets
         */
        $buckets = [];

        for ($i = 0; $i < $count; $i++) {
            $gridTs = $startTs + ($i * $step);
            $gridTimestamps[] = $gridTs;
            $buckets[$gridTs] = $this->normalizeBucket($storeResult->buckets[$gridTs] ?? null);
        }

        $series = $this->buildSeries($metrics, $gridTimestamps, $buckets);
        $totals = $this->resolveTotals($vm);
        $lastSampleAt = $storeResult->lastSampleTs !== null
            ? Carbon::createFromTimestampUTC($storeResult->lastSampleTs)->toIso8601ZuluString()
            : null;

        return [
            'virtual_machine_id' => $vm->id,
            'instance_type' => $vm->instance_type->value,
            'status' => (string) $vm->status,
            'range' => $plan['range'],
            'tier' => $plan['tier'],
            'bucket_width_seconds' => $plan['bucket_width_seconds'],
            'refresh_interval_seconds' => $plan['refresh_interval_seconds'],
            'available_ranges' => $cfg->availableRanges(),
            'last_sample_at' => $lastSampleAt,
            'totals' => $totals,
            'series' => $series,
        ];
    }

    /**
     * @return array{
     *     has_rows: bool,
     *     avail_mask: int,
     *     metrics: array<string, array{avg: float|int|null, min: float|int|null, max: float|int|null}>
     * }
     */
    private function normalizeBucket(?VmMetricBucketDTO $bucket): array
    {
        $normalizedMetrics = [];

        if ($bucket === null || ! $bucket->hasRows) {
            foreach (self::METRIC_KEYS as $key) {
                $normalizedMetrics[$key] = ['avg' => null, 'min' => null, 'max' => null];
            }

            return [
                'has_rows' => false,
                'avail_mask' => 0,
                'metrics' => $normalizedMetrics,
            ];
        }

        foreach (self::METRIC_KEYS as $key) {
            $stat = $bucket->metrics[$key] ?? ['avg' => null, 'min' => null, 'max' => null];
            if ($key === 'cpu') {
                $normalizedMetrics[$key] = [
                    'avg' => $stat['avg'] !== null ? round(((float) $stat['avg']) / 100.0, 2) : null,
                    'min' => $stat['min'] !== null ? round(((float) $stat['min']) / 100.0, 2) : null,
                    'max' => $stat['max'] !== null ? round(((float) $stat['max']) / 100.0, 2) : null,
                ];
            } else {
                $normalizedMetrics[$key] = [
                    'avg' => $stat['avg'] !== null ? (int) round((float) $stat['avg']) : null,
                    'min' => $stat['min'] !== null ? (int) round((float) $stat['min']) : null,
                    'max' => $stat['max'] !== null ? (int) round((float) $stat['max']) : null,
                ];
            }
        }

        return [
            'has_rows' => true,
            'avail_mask' => $bucket->availMask,
            'metrics' => $normalizedMetrics,
        ];
    }

    /**
     * Format requested series with availability metadata and explicit null/reason points.
     *
     * @param  list<string>  $metrics
     * @param  list<int>  $gridTimestamps
     * @param  array<int, array{
     *     has_rows: bool,
     *     avail_mask: int,
     *     metrics: array<string, array{avg: float|int|null, min: float|int|null, max: float|int|null}>
     * }>  $buckets
     * @return array<string, array<string, mixed>>
     */
    private function buildSeries(array $metrics, array $gridTimestamps, array $buckets): array
    {
        $series = [];

        foreach ($metrics as $metricGroup) {
            $bit = self::SERIES_AVAIL_BITS[$metricGroup] ?? 0;
            $available = $this->isSeriesAvailable($gridTimestamps, $buckets, $bit);
            $unavailableReason = $available ? null : 'guest_agent_not_running';

            if ($metricGroup === 'cpu') {
                $series['cpu'] = [
                    'unit' => 'percent',
                    'available' => $available,
                    'unavailable_reason' => $unavailableReason,
                    'points' => $this->formatMetricPoints($gridTimestamps, $buckets, 'cpu', $bit),
                ];
            } elseif ($metricGroup === 'memory') {
                $series['memory'] = [
                    'unit' => 'bytes',
                    'available' => $available,
                    'unavailable_reason' => $unavailableReason,
                    'points' => $this->formatMetricPoints($gridTimestamps, $buckets, 'ram', $bit),
                ];
            } elseif ($metricGroup === 'disk_space') {
                $series['disk_space'] = [
                    'unit' => 'bytes',
                    'available' => $available,
                    'unavailable_reason' => $unavailableReason,
                    'points' => $this->formatMetricPoints($gridTimestamps, $buckets, 'disk', $bit),
                ];
            } elseif ($metricGroup === 'disk_io') {
                $series['disk_io'] = [
                    'unit' => 'bytes_per_second',
                    'available' => $available,
                    'unavailable_reason' => $unavailableReason,
                    'read' => $this->formatMetricPoints($gridTimestamps, $buckets, 'disk_read', $bit),
                    'write' => $this->formatMetricPoints($gridTimestamps, $buckets, 'disk_write', $bit),
                ];
            } elseif ($metricGroup === 'network') {
                $series['network'] = [
                    'unit' => 'bytes_per_second',
                    'available' => $available,
                    'unavailable_reason' => $unavailableReason,
                    'rx' => $this->formatMetricPoints($gridTimestamps, $buckets, 'net_rx', $bit),
                    'tx' => $this->formatMetricPoints($gridTimestamps, $buckets, 'net_tx', $bit),
                ];
            }
        }

        return $series;
    }

    /**
     * Determine series-level availability across populated grid buckets.
     *
     * @param  list<int>  $gridTimestamps
     * @param  array<int, array{
     *     has_rows: bool,
     *     avail_mask: int,
     *     metrics: array<string, array{avg: float|int|null, min: float|int|null, max: float|int|null}>
     * }>  $buckets
     */
    private function isSeriesAvailable(array $gridTimestamps, array $buckets, int $bit): bool
    {
        $hasAnyRows = false;

        foreach ($gridTimestamps as $gridTs) {
            $bucket = $buckets[$gridTs];
            if (! $bucket['has_rows']) {
                continue;
            }

            $hasAnyRows = true;
            if (($bucket['avail_mask'] & $bit) !== 0) {
                return true;
            }
        }

        return ! $hasAnyRows;
    }

    /**
     * Build evenly spaced point entries for a single metric key.
     *
     * @param  list<int>  $gridTimestamps
     * @param  array<int, array{
     *     has_rows: bool,
     *     avail_mask: int,
     *     metrics: array<string, array{avg: float|int|null, min: float|int|null, max: float|int|null}>
     * }>  $buckets
     * @return list<array{
     *     ts: int,
     *     avg: float|int|null,
     *     min: float|int|null,
     *     max: float|int|null,
     *     reason: string|null
     * }>
     */
    private function formatMetricPoints(array $gridTimestamps, array $buckets, string $metricKey, int $bit): array
    {
        $points = [];

        foreach ($gridTimestamps as $gridTs) {
            $bucket = $buckets[$gridTs];

            if (! $bucket['has_rows']) {
                $points[] = ['ts' => $gridTs, 'avg' => null, 'min' => null, 'max' => null, 'reason' => 'gap'];

                continue;
            }

            if (($bucket['avail_mask'] & $bit) === 0) {
                $points[] = ['ts' => $gridTs, 'avg' => null, 'min' => null, 'max' => null, 'reason' => 'unavailable'];

                continue;
            }

            $stat = $bucket['metrics'][$metricKey];
            if ($stat['avg'] === null) {
                $points[] = ['ts' => $gridTs, 'avg' => null, 'min' => null, 'max' => null, 'reason' => 'gap'];

                continue;
            }

            $points[] = ['ts' => $gridTs, 'avg' => $stat['avg'], 'min' => $stat['min'], 'max' => $stat['max'], 'reason' => null];
        }

        return $points;
    }

    /**
     * Resolve latest capacity totals from Redis cache with fallback to VirtualMachine attributes.
     *
     * @return array{
     *     cpu_cores: int,
     *     memory_total_bytes: int,
     *     disk_total_bytes: int
     * }
     */
    private function resolveTotals(VirtualMachine $vm): array
    {
        $cached = Cast::arrayOrNull(Cache::get("metrics:totals_latest:{$vm->id}"));
        if ($cached !== null) {
            return [
                'cpu_cores' => max(1, Cast::int($cached['cpu_cores'] ?? $vm->cpu_cores)),
                'memory_total_bytes' => Cast::int($cached['ram_total_bytes'] ?? ($vm->ram_mb * 1024 * 1024)),
                'disk_total_bytes' => Cast::int($cached['disk_total_bytes'] ?? ($vm->disk_gb * 1024 * 1024 * 1024)),
            ];
        }

        return [
            'cpu_cores' => max(1, $vm->cpu_cores),
            'memory_total_bytes' => $vm->ram_mb * 1024 * 1024,
            'disk_total_bytes' => $vm->disk_gb * 1024 * 1024 * 1024,
        ];
    }
}
