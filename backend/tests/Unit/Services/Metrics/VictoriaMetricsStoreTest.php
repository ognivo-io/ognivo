<?php

declare(strict_types=1);

use App\DTO\Metrics\VmMetricSampleDTO;
use App\Exceptions\MetricsStoreUnavailableException;
use App\Services\Metrics\VictoriaMetricsStore;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

test('writeSamples formats prometheus text exposition lines with millisecond timestamps and basic auth', function (): void {
    $capturedBody = '';
    $capturedAuth = '';
    $capturedUrl = '';

    Http::fake(function (Request $request) use (&$capturedBody, &$capturedAuth, &$capturedUrl) {
        $capturedBody = $request->body();
        $capturedAuth = $request->header('Authorization')[0] ?? '';
        $capturedUrl = $request->url();

        return Http::response('', 204);
    });

    $store = new VictoriaMetricsStore(
        baseUrl: 'http://victoriametrics:8428/',
        httpUser: 'ognivo_metrics',
        httpPassword: 'secret-password',
        timeoutSeconds: 5,
    );

    $store->writeSamples([
        new VmMetricSampleDTO(
            virtualMachineId: 42,
            tenantId: 7,
            hostId: 3,
            instanceType: 'virtual-machine',
            bucketTs: 1700000040,
            availMask: 1 | 8 | 16, // cpu, disk_io, network (no ram or disk_space: no agent)
            cpuUsageBp: 2550,
            ramUsedBytes: null,
            diskUsedBytes: null,
            diskReadBps: 1024,
            diskWriteBps: 2048,
            netRxBps: null, // counter reset gap
            netTxBps: 4096,
        ),
    ]);

    expect($capturedUrl)->toBe('http://victoriametrics:8428/api/v1/import/prometheus')
        ->and($capturedAuth)->toBe('Basic '.base64_encode('ognivo_metrics:secret-password'))
        ->and($capturedBody)->toContain('ognivo_vm_cpu_usage_bp{vm_id="42",tenant_id="7",host_id="3",type="virtual-machine"} 2550 1700000040000')
        ->and($capturedBody)->toContain('ognivo_vm_disk_read_bps{vm_id="42",tenant_id="7",host_id="3",type="virtual-machine"} 1024 1700000040000')
        ->and($capturedBody)->toContain('ognivo_vm_net_tx_bps{vm_id="42",tenant_id="7",host_id="3",type="virtual-machine"} 4096 1700000040000')
        ->and($capturedBody)->not->toContain('ognivo_vm_ram_used_bytes')
        ->and($capturedBody)->not->toContain('ognivo_vm_disk_used_bytes')
        ->and($capturedBody)->not->toContain('ognivo_vm_net_rx_bps')
        ->and($capturedBody)->toContain('ognivo_vm_avail{vm_id="42",tenant_id="7",host_id="3",type="virtual-machine",group="cpu"} 1 1700000040000')
        ->and($capturedBody)->toContain('ognivo_vm_avail{vm_id="42",tenant_id="7",host_id="3",type="virtual-machine",group="memory"} 0 1700000040000')
        ->and($capturedBody)->toContain('ognivo_vm_avail{vm_id="42",tenant_id="7",host_id="3",type="virtual-machine",group="disk_space"} 0 1700000040000')
        ->and($capturedBody)->toContain('ognivo_vm_avail{vm_id="42",tenant_id="7",host_id="3",type="virtual-machine",group="disk_io"} 1 1700000040000')
        ->and($capturedBody)->toContain('ognivo_vm_avail{vm_id="42",tenant_id="7",host_id="3",type="virtual-machine",group="network"} 1 1700000040000');
});

test('writeSamples is a no-op for an empty batch and throws MetricsStoreUnavailableException on HTTP failure', function (): void {
    Http::fake([
        '*/api/v1/import/prometheus' => Http::response('server error', 500),
    ]);

    $store = new VictoriaMetricsStore('http://victoriametrics:8428', 'user', 'pass', 5);
    $store->writeSamples([]);
    Http::assertNothingSent();

    $sample = new VmMetricSampleDTO(1, 2, 3, 'container', 1700000040, 31, 100, 200, 300, 400, 500, 600, 700);
    expect(fn () => $store->writeSamples([$sample]))->toThrow(MetricsStoreUnavailableException::class);
});

test('queryBuckets enforces vm_id and tenant_id selectors and maps rollup min/avg/max and availability', function (): void {
    $capturedQueries = [];

    $startTs = 1700000000;
    $step = 300;
    $endTs = 1700000300;
    $eval0 = $startTs + $step - 1;
    $eval1 = $endTs + $step - 1;

    Http::fake(function (Request $request) use (&$capturedQueries, $eval0, $eval1) {
        $url = $request->url();
        $capturedQueries[] = $request->data();

        if (str_contains($url, '/api/v1/query_range')) {
            $query = (string) ($request->data()['query'] ?? '');
            if (str_starts_with($query, 'rollup(')) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'resultType' => 'matrix',
                        'result' => [
                            [
                                'metric' => ['__name__' => 'ognivo_vm_cpu_usage_bp', 'rollup' => 'avg'],
                                'values' => [[$eval0, '2500.5']],
                            ],
                            [
                                'metric' => ['__name__' => 'ognivo_vm_cpu_usage_bp', 'rollup' => 'min'],
                                'values' => [[$eval0, '2000']],
                            ],
                            [
                                'metric' => ['__name__' => 'ognivo_vm_cpu_usage_bp', 'rollup' => 'max'],
                                'values' => [[$eval0, '3000']],
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response([
                'status' => 'success',
                'data' => [
                    'resultType' => 'matrix',
                    'result' => [
                        [
                            'metric' => ['group' => 'cpu'],
                            'values' => [[$eval0, '1']],
                        ],
                        [
                            'metric' => ['group' => 'memory'],
                            'values' => [[$eval0, '0']],
                        ],
                    ],
                ],
            ], 200);
        }

        return Http::response([
            'status' => 'success',
            'data' => [
                'resultType' => 'vector',
                'result' => [
                    ['metric' => [], 'value' => [$eval1 + 1, '1700000180']],
                ],
            ],
        ], 200);
    });

    $store = new VictoriaMetricsStore('http://victoriametrics:8428', 'user', 'pass', 5);
    $result = $store->queryBuckets(42, 7, $startTs, $endTs, $step, 35);

    expect($capturedQueries)->toHaveCount(3)
        ->and((string) $capturedQueries[0]['query'])->toContain('vm_id="42",tenant_id="7"')
        ->and((string) $capturedQueries[1]['query'])->toContain('vm_id="42",tenant_id="7"')
        ->and((string) $capturedQueries[2]['query'])->toContain('vm_id="42",tenant_id="7"')
        ->and($result->lastSampleTs)->toBe(1700000180)
        ->and($result->buckets[$startTs]->hasRows)->toBeTrue()
        ->and($result->buckets[$startTs]->availMask)->toBe(1)
        ->and($result->buckets[$startTs]->metrics['cpu'])->toBe(['avg' => 2500.5, 'min' => 2000.0, 'max' => 3000.0])
        ->and($result->buckets[$endTs]->hasRows)->toBeFalse()
        ->and($result->buckets[$endTs]->availMask)->toBe(0);
});

test('deleteInstance posts match selector and healthCheck handles connection failures', function (): void {
    Http::fake([
        '*/api/v1/admin/tsdb/delete_series' => Http::response('', 204),
        '*/health' => fn () => throw new ConnectionException('Connection refused'),
    ]);

    $store = new VictoriaMetricsStore('http://victoriametrics:8428', '', '', 5);
    $store->deleteInstance(99);

    Http::assertSent(function (Request $request): bool {
        return str_contains($request->url(), '/api/v1/admin/tsdb/delete_series')
            && $request->data() === ['match[]' => '{vm_id="99"}'];
    });

    expect($store->healthCheck())->toBeFalse();
});
