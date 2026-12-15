<?php

declare(strict_types=1);

use App\DTO\Metrics\VmMetricSampleDTO;
use App\Services\Metrics\VictoriaMetricsStore;
use Illuminate\Support\Facades\Http;

test('VictoriaMetricsStore writes, flushes, queries rollup min/avg/max, and deletes series against live container', function (): void {
    $vmUrl = rtrim((string) env('TEST_VICTORIAMETRICS_URL', 'http://127.0.0.1:8428'), '/');

    $store = new VictoriaMetricsStore(
        baseUrl: $vmUrl,
        httpUser: '',
        httpPassword: '',
        timeoutSeconds: 5,
    );

    if (! $store->healthCheck()) {
        test()->markTestSkipped("Integration test skipped: VictoriaMetrics is not reachable at {$vmUrl}.");
    }

    $vmId = 990001;
    $tenantId = 880001;
    $now = intdiv(time(), 300) * 300;
    $startTs = $now - 600;
    $endTs = $now;

    $store->writeSamples([
        new VmMetricSampleDTO($vmId, $tenantId, 1, 'container', $startTs + 60, 31, 1000, 1000000, 2000000, 100, 200, 300, 400),
        new VmMetricSampleDTO($vmId, $tenantId, 1, 'container', $startTs + 120, 31, 3000, 2000000, 2000000, 200, 400, 600, 800),
    ]);

    Http::get("{$vmUrl}/internal/force_flush");

    $result = $store->queryBuckets($vmId, $tenantId, $startTs, $endTs, 300, 35);
    $bucket = $result->buckets[$startTs];

    expect($bucket->hasRows)->toBeTrue()
        ->and($bucket->availMask)->toBe(31)
        ->and($bucket->metrics['cpu']['min'])->toBe(1000.0)
        ->and($bucket->metrics['cpu']['max'])->toBe(3000.0)
        ->and($bucket->metrics['cpu']['avg'])->toBe(2000.0)
        ->and($result->buckets[$endTs]->hasRows)->toBeFalse();

    $store->deleteInstance($vmId);
    Http::get("{$vmUrl}/internal/force_flush");

    $afterDelete = $store->queryBuckets($vmId, $tenantId, $startTs, $endTs, 300, 35);
    expect($afterDelete->buckets[$startTs]->hasRows)->toBeFalse();
})->group('integration');
