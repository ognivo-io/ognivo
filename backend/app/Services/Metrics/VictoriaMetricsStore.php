<?php

declare(strict_types=1);

namespace App\Services\Metrics;

use App\Contracts\MetricsStoreInterface;
use App\DTO\Metrics\VmMetricBucketDTO;
use App\DTO\Metrics\VmMetricsStoreResultDTO;
use App\Exceptions\MetricsStoreUnavailableException;
use App\Support\Cast;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Override;
use Throwable;

/**
 * Single-node VictoriaMetrics time-series store using Prometheus text import and MetricsQL rollup queries.
 */
final class VictoriaMetricsStore implements MetricsStoreInterface
{
    /**
     * Mapping of internal metric keys to VictoriaMetrics series names.
     *
     * @var array<string, string>
     */
    private const array METRIC_SERIES = [
        'cpu' => 'ognivo_vm_cpu_usage_bp',
        'ram' => 'ognivo_vm_ram_used_bytes',
        'disk' => 'ognivo_vm_disk_used_bytes',
        'disk_read' => 'ognivo_vm_disk_read_bps',
        'disk_write' => 'ognivo_vm_disk_write_bps',
        'net_rx' => 'ognivo_vm_net_rx_bps',
        'net_tx' => 'ognivo_vm_net_tx_bps',
    ];

    /**
     * Reverse lookup from VictoriaMetrics series name to internal metric key.
     *
     * @var array<string, string>
     */
    private const array SERIES_TO_METRIC = [
        'ognivo_vm_cpu_usage_bp' => 'cpu',
        'ognivo_vm_ram_used_bytes' => 'ram',
        'ognivo_vm_disk_used_bytes' => 'disk',
        'ognivo_vm_disk_read_bps' => 'disk_read',
        'ognivo_vm_disk_write_bps' => 'disk_write',
        'ognivo_vm_net_rx_bps' => 'net_rx',
        'ognivo_vm_net_tx_bps' => 'net_tx',
    ];

    /**
     * Mapping of availability group label values to avail_mask bit flags.
     *
     * @var array<string, int>
     */
    private const array AVAIL_GROUPS = [
        'cpu' => 1,
        'memory' => 2,
        'disk_space' => 4,
        'disk_io' => 8,
        'network' => 16,
    ];

    public function __construct(
        private readonly ?string $baseUrl = null,
        private readonly ?string $httpUser = null,
        private readonly ?string $httpPassword = null,
        private readonly ?int $timeoutSeconds = null,
    ) {}

    #[Override]
    public function writeSamples(array $samples): void
    {
        if ($samples === []) {
            return;
        }

        $lines = [];
        foreach ($samples as $sample) {
            $type = preg_match('/^[a-z-]+$/', $sample->instanceType) === 1
                ? $sample->instanceType
                : 'unknown';

            $labels = sprintf(
                'vm_id="%d",tenant_id="%d",host_id="%d",type="%s"',
                $sample->virtualMachineId,
                $sample->tenantId,
                $sample->hostId,
                $type,
            );
            $tsMs = $sample->bucketTs * 1000;

            $values = [
                'cpu' => $sample->cpuUsageBp,
                'ram' => $sample->ramUsedBytes,
                'disk' => $sample->diskUsedBytes,
                'disk_read' => $sample->diskReadBps,
                'disk_write' => $sample->diskWriteBps,
                'net_rx' => $sample->netRxBps,
                'net_tx' => $sample->netTxBps,
            ];

            foreach ($values as $key => $val) {
                if ($val !== null) {
                    $lines[] = sprintf('%s{%s} %d %d', self::METRIC_SERIES[$key], $labels, $val, $tsMs);
                }
            }

            foreach (self::AVAIL_GROUPS as $group => $bit) {
                $present = ($sample->availMask & $bit) !== 0 ? 1 : 0;
                $lines[] = sprintf('ognivo_vm_avail{%s,group="%s"} %d %d', $labels, $group, $present, $tsMs);
            }
        }

        $body = implode("\n", $lines)."\n";

        try {
            $response = $this->client()
                ->withBody($body, 'text/plain; charset=utf-8')
                ->post('/api/v1/import/prometheus');
        } catch (ConnectionException $e) {
            throw new MetricsStoreUnavailableException('Failed to write metrics to VictoriaMetrics.', 0, $e);
        }

        $this->assertSuccessful($this->ensureResponse($response, 'writing metrics'), 'write metrics');
    }

    #[Override]
    public function queryBuckets(
        int $virtualMachineId,
        int $tenantId,
        int $startTs,
        int $endTs,
        int $stepSeconds,
        int $retentionDays,
    ): VmMetricsStoreResultDTO {
        $step = max(1, $stepSeconds);
        $retention = max(1, $retentionDays);
        $selector = sprintf('vm_id="%d",tenant_id="%d"', $virtualMachineId, $tenantId);
        $offset = $step - 1;
        $evalStart = $startTs + $offset;
        $evalEnd = $endTs + $offset;

        $rollupQuery = sprintf(
            'rollup({__name__=~"ognivo_vm_(cpu_usage_bp|ram_used_bytes|disk_used_bytes|disk_read_bps|disk_write_bps|net_rx_bps|net_tx_bps)",%s}[%ds])',
            $selector,
            $step,
        );
        $availQuery = sprintf('max_over_time(ognivo_vm_avail{%s}[%ds])', $selector, $step);
        $lastSampleQuery = sprintf('max(tlast_over_time(ognivo_vm_avail{%s}[%dd]))', $selector, $retention);

        try {
            $rollupResp = $this->client()->get('/api/v1/query_range', [
                'query' => $rollupQuery,
                'start' => $evalStart,
                'end' => $evalEnd,
                'step' => $step,
                'nocache' => 1,
            ]);
            $availResp = $this->client()->get('/api/v1/query_range', [
                'query' => $availQuery,
                'start' => $evalStart,
                'end' => $evalEnd,
                'step' => $step,
                'nocache' => 1,
            ]);
            $lastResp = $this->client()->get('/api/v1/query', [
                'query' => $lastSampleQuery,
                'time' => $evalEnd + 1,
            ]);
        } catch (ConnectionException $e) {
            throw new MetricsStoreUnavailableException('Failed to query metrics from VictoriaMetrics.', 0, $e);
        }

        $rollupResp = $this->ensureResponse($rollupResp, 'querying metrics');
        $availResp = $this->ensureResponse($availResp, 'querying metrics');
        $lastResp = $this->ensureResponse($lastResp, 'querying metrics');

        $this->assertSuccessful($rollupResp, 'query rollup series');
        $this->assertSuccessful($availResp, 'query availability series');
        $this->assertSuccessful($lastResp, 'query last sample timestamp');

        /** @var array<int, bool> $hasRowsByGrid */
        $hasRowsByGrid = [];
        /** @var array<int, int> $availMaskByGrid */
        $availMaskByGrid = [];
        /** @var array<int, array<string, array{avg: float|int|null, min: float|int|null, max: float|int|null}>> $metricsByGrid */
        $metricsByGrid = [];

        for ($gridTs = $startTs; $gridTs <= $endTs; $gridTs += $step) {
            $hasRowsByGrid[$gridTs] = false;
            $availMaskByGrid[$gridTs] = 0;
            $metricsByGrid[$gridTs] = $this->emptyMetricsMap();
        }

        foreach ($this->extractResultSeries($availResp) as $series) {
            $metricMeta = Cast::arrayOrNull($series['metric'] ?? null) ?? [];
            $group = Cast::string($metricMeta['group'] ?? '');
            $bit = self::AVAIL_GROUPS[$group] ?? 0;

            foreach ($this->extractValues($series) as [$evalTs, $rawVal]) {
                $gridTs = $evalTs - $offset;
                if (! array_key_exists($gridTs, $hasRowsByGrid)) {
                    continue;
                }

                $hasRowsByGrid[$gridTs] = true;
                if ($bit !== 0 && (int) round($rawVal) === 1) {
                    $availMaskByGrid[$gridTs] |= $bit;
                }
            }
        }

        foreach ($this->extractResultSeries($rollupResp) as $series) {
            $metricMeta = Cast::arrayOrNull($series['metric'] ?? null) ?? [];
            $seriesName = Cast::string($metricMeta['__name__'] ?? '');
            $rollupType = Cast::string($metricMeta['rollup'] ?? '');
            $metricKey = self::SERIES_TO_METRIC[$seriesName] ?? null;

            if ($metricKey === null || ! in_array($rollupType, ['avg', 'min', 'max'], true)) {
                continue;
            }

            foreach ($this->extractValues($series) as [$evalTs, $rawVal]) {
                $gridTs = $evalTs - $offset;
                if (! array_key_exists($gridTs, $metricsByGrid)) {
                    continue;
                }

                $current = $metricsByGrid[$gridTs][$metricKey];
                $metricsByGrid[$gridTs][$metricKey] = [
                    'avg' => $rollupType === 'avg' ? $rawVal : $current['avg'],
                    'min' => $rollupType === 'min' ? $rawVal : $current['min'],
                    'max' => $rollupType === 'max' ? $rawVal : $current['max'],
                ];
            }
        }

        $buckets = [];
        foreach ($metricsByGrid as $gridTs => $metrics) {
            $buckets[$gridTs] = new VmMetricBucketDTO(
                bucketTs: $gridTs,
                hasRows: $hasRowsByGrid[$gridTs],
                availMask: $availMaskByGrid[$gridTs],
                metrics: $metrics,
            );
        }

        return new VmMetricsStoreResultDTO(
            buckets: $buckets,
            lastSampleTs: $this->extractInstantScalarInt($lastResp),
        );
    }

    #[Override]
    public function deleteInstance(int $virtualMachineId): void
    {
        try {
            $response = $this->client()
                ->asForm()
                ->post('/api/v1/admin/tsdb/delete_series', [
                    'match[]' => sprintf('{vm_id="%d"}', $virtualMachineId),
                ]);
        } catch (ConnectionException $e) {
            throw new MetricsStoreUnavailableException('Failed to delete instance metrics from VictoriaMetrics.', 0, $e);
        }

        $this->assertSuccessful($this->ensureResponse($response, 'deleting instance metrics'), 'delete instance series');
    }

    #[Override]
    public function healthCheck(): bool
    {
        try {
            $response = $this->ensureResponse($this->client()->get('/health'), 'checking health');

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    private function ensureResponse(mixed $response, string $operation): Response
    {
        if (! $response instanceof Response) {
            throw new MetricsStoreUnavailableException(sprintf('Unexpected async response while %s.', $operation));
        }

        return $response;
    }

    private function client(): PendingRequest
    {
        $url = rtrim(
            $this->baseUrl ?? Cast::string(config('metrics.victoriametrics.url', 'http://victoriametrics:8428'), 'http://victoriametrics:8428'),
            '/',
        );
        $user = $this->httpUser ?? Cast::string(config('metrics.victoriametrics.http_user', ''), '');
        $password = $this->httpPassword ?? Cast::string(config('metrics.victoriametrics.http_password', ''), '');
        $timeout = max(1, $this->timeoutSeconds ?? Cast::int(config('metrics.victoriametrics.timeout_seconds', 5), 5));

        $request = Http::baseUrl($url)
            ->timeout($timeout)
            ->acceptJson();

        if ($user !== '') {
            $request = $request->withBasicAuth($user, $password);
        }

        return $request;
    }

    private function assertSuccessful(Response $response, string $operation): void
    {
        if (! $response->successful()) {
            throw new MetricsStoreUnavailableException(sprintf(
                'VictoriaMetrics returned HTTP %d during %s.',
                $response->status(),
                $operation,
            ));
        }
    }

    /**
     * @return array<string, array{avg: float|int|null, min: float|int|null, max: float|int|null}>
     */
    private function emptyMetricsMap(): array
    {
        $map = [];
        foreach (array_keys(self::METRIC_SERIES) as $key) {
            $map[$key] = ['avg' => null, 'min' => null, 'max' => null];
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractResultSeries(Response $response): array
    {
        $decoded = $response->json();
        if (! is_array($decoded)) {
            return [];
        }

        $data = $decoded['data'] ?? null;
        if (! is_array($data) || ! is_array($data['result'] ?? null)) {
            return [];
        }

        $seriesList = [];
        foreach ($data['result'] as $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $seriesList[] = $entry;
            }
        }

        return $seriesList;
    }

    /**
     * @param  array<string, mixed>  $series
     * @return list<array{0: int, 1: float}>
     */
    private function extractValues(array $series): array
    {
        $rawValues = $series['values'] ?? null;
        if (! is_array($rawValues)) {
            return [];
        }

        $parsed = [];
        foreach ($rawValues as $pair) {
            if (! is_array($pair) || count($pair) < 2) {
                continue;
            }
            $tsRaw = $pair[0] ?? null;
            $valRaw = $pair[1] ?? null;
            if (! is_numeric($tsRaw) || ! is_numeric($valRaw)) {
                continue;
            }
            $valFloat = (float) $valRaw;
            if (! is_finite($valFloat)) {
                continue;
            }
            $parsed[] = [(int) round((float) $tsRaw), $valFloat];
        }

        return $parsed;
    }

    private function extractInstantScalarInt(Response $response): ?int
    {
        $results = $this->extractResultSeries($response);
        if ($results === []) {
            return null;
        }

        $valuePair = $results[0]['value'] ?? null;
        if (! is_array($valuePair) || ! isset($valuePair[1]) || ! is_numeric($valuePair[1])) {
            return null;
        }

        $val = (float) $valuePair[1];
        if (! is_finite($val) || $val <= 0.0) {
            return null;
        }

        return (int) floor($val);
    }
}
