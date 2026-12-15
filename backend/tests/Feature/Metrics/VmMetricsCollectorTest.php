<?php

declare(strict_types=1);

use App\DTO\Hypervisor\RawInstanceMetricsDTO;
use App\Exceptions\FingerprintMismatchException;
use App\Models\Host;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Metrics\VmMetricsCollectorService;
use App\States\Vm\Running;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Parse Prometheus text exposition lines captured from /api/v1/import/prometheus.
 *
 * @return list<array{name: string, labels: array<string, string>, value: int, ts_ms: int}>
 */
function parsePrometheusLines(string $body): array
{
    $rows = [];
    foreach (explode("\n", trim($body)) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (preg_match('/^([a-zA-Z0-9_]+)\{([^}]*)\}\s+(-?\d+)\s+(\d+)$/', $line, $m) !== 1) {
            continue;
        }
        $labels = [];
        foreach (explode(',', $m[2]) as $pair) {
            if (preg_match('/^([a-zA-Z0-9_]+)="([^"]*)"$/', trim($pair), $lm) === 1) {
                $labels[$lm[1]] = $lm[2];
            }
        }
        $rows[] = [
            'name' => $m[1],
            'labels' => $labels,
            'value' => (int) $m[3],
            'ts_ms' => (int) $m[4],
        ];
    }

    return $rows;
}

beforeEach(function (): void {
    $this->fakeDriver = new FakeHypervisorDriver;
    HypervisorManager::fake($this->fakeDriver);

    config([
        'metrics.enabled' => true,
        'metrics.interval_seconds' => 60,
    ]);
});

afterEach(function (): void {
    HypervisorManager::resetFake();
});

test('AC-1: collects gauges on first cycle and positive rates on subsequent cycles', function (): void {
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('', 204);
    });

    $host = Host::factory()->create([
        'driver' => 'fake',
        'is_active' => true,
        'status' => 'ok',
    ]);

    $vm = VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'status' => Running::class,
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
    ]);

    $t0 = 1795560000;

    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0])->assertSuccessful();
    $cycle1 = parsePrometheusLines($bodies[0] ?? '');
    $cycle1Names = array_column($cycle1, 'name');

    expect($cycle1Names)->toContain('ognivo_vm_ram_used_bytes')
        ->and($cycle1Names)->toContain('ognivo_vm_disk_used_bytes')
        ->and($cycle1Names)->not->toContain('ognivo_vm_cpu_usage_bp')
        ->and($cycle1Names)->not->toContain('ognivo_vm_disk_read_bps')
        ->and($cycle1Names)->not->toContain('ognivo_vm_net_rx_bps');

    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0 + 60])->assertSuccessful();
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0 + 120])->assertSuccessful();

    $cycle3 = parsePrometheusLines($bodies[2] ?? '');
    $byName = [];
    foreach ($cycle3 as $entry) {
        if (($entry['labels']['vm_id'] ?? '') === (string) $vm->id) {
            $byName[$entry['name']] = $entry['value'];
        }
    }

    expect($byName['ognivo_vm_cpu_usage_bp'] ?? 0)->toBeGreaterThan(0)
        ->and($byName['ognivo_vm_disk_read_bps'] ?? 0)->toBeGreaterThan(0)
        ->and($byName['ognivo_vm_disk_write_bps'] ?? 0)->toBeGreaterThan(0)
        ->and($byName['ognivo_vm_net_rx_bps'] ?? 0)->toBeGreaterThan(0)
        ->and($byName['ognivo_vm_net_tx_bps'] ?? 0)->toBeGreaterThan(0);
});

test('AC-2: counter reset on VM reboot omits rate series instead of negative spikes and resumes on next cycle', function (): void {
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('', 204);
    });

    $host = Host::factory()->create([
        'driver' => 'fake',
        'is_active' => true,
        'status' => 'ok',
    ]);

    $vm = VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'incus_project' => 'default',
        'name' => 'reboot-vm',
        'status' => Running::class,
        'cpu_cores' => 2,
    ]);

    $key = "default/{$vm->name}";
    $t0 = 1795560000;

    $makeDto = static fn (float $cpu, int $diskR, int $diskW, int $netRx, int $netTx): RawInstanceMetricsDTO => new RawInstanceMetricsDTO(
        project: 'default',
        name: $vm->name,
        instanceType: 'virtual-machine',
        cpuBusySecondsTotal: $cpu,
        effectiveCpus: 2,
        memoryTotalBytes: 2147483648,
        memoryAvailableBytes: 1073741824,
        filesystemTotalBytes: 21474836480,
        filesystemAvailBytes: 16106127360,
        diskReadBytesTotal: $diskR,
        diskWriteBytesTotal: $diskW,
        netRxBytesTotal: $netRx,
        netTxBytesTotal: $netTx,
        procsTotal: 40,
    );

    $this->fakeDriver->hostMetricsOverrides[$host->id] = [$key => $makeDto(100.0, 500000, 300000, 900000, 400000)];
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0])->assertSuccessful();

    $this->fakeDriver->hostMetricsOverrides[$host->id] = [$key => $makeDto(112.0, 560000, 360000, 960000, 460000)];
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0 + 60])->assertSuccessful();

    // Reboot: counters drop below prior baseline.
    $this->fakeDriver->hostMetricsOverrides[$host->id] = [$key => $makeDto(2.0, 1000, 500, 2000, 1000)];
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0 + 120])->assertSuccessful();

    $resetLines = parsePrometheusLines($bodies[2] ?? '');
    $resetNames = array_column($resetLines, 'name');
    expect($resetNames)->not->toContain('ognivo_vm_cpu_usage_bp')
        ->and($resetNames)->not->toContain('ognivo_vm_net_rx_bps')
        ->and($resetNames)->toContain('ognivo_vm_ram_used_bytes');

    // Resume on next cycle.
    $this->fakeDriver->hostMetricsOverrides[$host->id] = [$key => $makeDto(8.0, 7000, 3500, 8000, 4000)];
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0 + 180])->assertSuccessful();

    $resumedLines = parsePrometheusLines($bodies[3] ?? '');
    $resumedMap = array_column($resumedLines, 'value', 'name');
    expect($resumedMap['ognivo_vm_cpu_usage_bp'])->toBe(500)
        ->and($resumedMap['ognivo_vm_net_rx_bps'])->toBe(100);
});

test('AC-3 & FR-13: isolates node failure, applies backoff, and recovers automatically after backoff', function (): void {
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('', 204);
    });

    $hostA = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $hostB = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);

    $vmA = VirtualMachine::factory()->create(['host_id' => $hostA->id, 'status' => Running::class]);
    $vmB = VirtualMachine::factory()->create(['host_id' => $hostB->id, 'status' => Running::class]);

    $shouldFailHostA = true;
    $this->fakeDriver->actionCallbacks['getHostInstanceMetrics'] = function (Host $target) use ($hostA, &$shouldFailHostA): array {
        if ($target->id === $hostA->id && $shouldFailHostA) {
            throw new RuntimeException('Connection timed out');
        }

        unset($this->fakeDriver->actionCallbacks['getHostInstanceMetrics']);
        $res = $this->fakeDriver->getHostInstanceMetrics($target);
        $this->fakeDriver->actionCallbacks['getHostInstanceMetrics'] = function (Host $t) use ($hostA, &$shouldFailHostA): array {
            if ($t->id === $hostA->id && $shouldFailHostA) {
                throw new RuntimeException('Connection timed out');
            }
            unset($this->fakeDriver->actionCallbacks['getHostInstanceMetrics']);

            return $this->fakeDriver->getHostInstanceMetrics($t);
        };

        return $res;
    };

    $t0 = 1795560000;
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0])->assertSuccessful();
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $t0 + 60])->assertSuccessful();

    $hostA->refresh();
    $hostB->refresh();

    expect($hostA->metrics_consecutive_failures)->toBe(2)
        ->and($hostA->metrics_backoff_until)->not->toBeNull()
        ->and($hostB->metrics_consecutive_failures)->toBe(0);

    $vmIdsWritten = [];
    foreach ($bodies as $body) {
        foreach (parsePrometheusLines($body) as $row) {
            $vmIdsWritten[$row['labels']['vm_id'] ?? ''] = true;
        }
    }
    expect(isset($vmIdsWritten[(string) $vmA->id]))->toBeFalse()
        ->and(isset($vmIdsWritten[(string) $vmB->id]))->toBeTrue();

    // Clear failure and advance past backoff.
    $shouldFailHostA = false;
    $afterBackoff = $hostA->metrics_backoff_until->timestamp + 5;
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => $afterBackoff])->assertSuccessful();

    $hostA->refresh();
    expect($hostA->metrics_consecutive_failures)->toBe(0)
        ->and($hostA->metrics_backoff_until)->toBeNull();
});

test('Section 10: certificate pin mismatch marks host and skips subsequent polls without retry storm', function (): void {
    Http::fake();
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    VirtualMachine::factory()->create(['host_id' => $host->id, 'status' => Running::class]);

    $this->fakeDriver->actionCallbacks['getHostInstanceMetrics'] = static function (): array {
        throw new FingerprintMismatchException('sha256:bad', 'sha256:good');
    };

    $this->artisan('metrics:collect', ['--sync' => true, '--now' => 1795560000])->assertSuccessful();
    expect($this->fakeDriver->metricsRequestCount)->toBe(1);

    $host->refresh();
    expect($host->status->getValue())->toBe('fingerprint_mismatch');

    $this->artisan('metrics:collect', ['--sync' => true, '--now' => 1795560060])->assertSuccessful();
    expect($this->fakeDriver->metricsRequestCount)->toBe(1);
});

test('AC-8 & D3: instance rename preserves metrics history under the same vm_id label', function (): void {
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('', 204);
    });

    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'name' => 'alpha-name',
        'status' => Running::class,
    ]);

    $this->artisan('metrics:collect', ['--sync' => true, '--now' => 1795560000])->assertSuccessful();
    $vm->update(['name' => 'beta-name']);
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => 1795560060])->assertSuccessful();

    expect($bodies)->toHaveCount(2);
    foreach ($bodies as $body) {
        $rows = parsePrometheusLines($body);
        expect($rows)->not->toBeEmpty()
            ->and($rows[0]['labels']['vm_id'])->toBe((string) $vm->id);
    }
});

test('AC-12 & FR-4: ignores unmanaged instances in same and unknown projects', function (): void {
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('', 204);
    });

    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'incus_project' => 'default',
        'name' => 'managed-vm',
        'status' => Running::class,
    ]);

    $this->fakeDriver->hostMetricsOverrides[$host->id] = [
        'default/managed-vm' => new RawInstanceMetricsDTO('default', 'managed-vm', 'container', 10.0, 1, 1024, 512, 2048, 1024, 100, 100, 100, 100, 10),
        'default/stray-unmanaged' => new RawInstanceMetricsDTO('default', 'stray-unmanaged', 'container', 20.0, 1, 1024, 512, 2048, 1024, 100, 100, 100, 100, 10),
        'other-project/foreign-vm' => new RawInstanceMetricsDTO('other-project', 'foreign-vm', 'virtual-machine', 30.0, 1, 1024, 512, 2048, 1024, 100, 100, 100, 100, 10),
    ];

    $this->artisan('metrics:collect', ['--sync' => true, '--now' => 1795560000])->assertSuccessful();

    $rows = parsePrometheusLines($bodies[0] ?? '');
    $vmIds = array_values(array_unique(array_column(array_column($rows, 'labels'), 'vm_id')));
    expect($vmIds)->toBe([(string) $vm->id]);
});

test('AC-13 & FR-5: VM without guest agent emits unavailable memory/disk_space flags and preserves host rates', function (): void {
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return Http::response('', 204);
    });

    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'incus_project' => 'default',
        'name' => 'vm-no-agent',
        'instance_type' => 'virtual-machine',
        'status' => Running::class,
        'cpu_cores' => 2,
    ]);

    $this->fakeDriver->hostMetricsOverrides[$host->id] = [
        "default/{$vm->name}" => new RawInstanceMetricsDTO('default', $vm->name, 'virtual-machine', 100.0, 2, null, null, null, null, 100000, 50000, 200000, 100000, 0),
    ];
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => 1795560000])->assertSuccessful();

    $this->fakeDriver->hostMetricsOverrides[$host->id] = [
        "default/{$vm->name}" => new RawInstanceMetricsDTO('default', $vm->name, 'virtual-machine', 130.0, 2, null, null, null, null, 160000, 80000, 320000, 160000, 0),
    ];
    $this->artisan('metrics:collect', ['--sync' => true, '--now' => 1795560060])->assertSuccessful();

    $rows = parsePrometheusLines($bodies[1] ?? '');
    $avail = [];
    foreach ($rows as $row) {
        if ($row['name'] === 'ognivo_vm_avail') {
            $avail[$row['labels']['group']] = $row['value'];
        }
    }

    expect($avail)->toBe([
        'cpu' => 1,
        'memory' => 0,
        'disk_space' => 0,
        'disk_io' => 1,
        'network' => 1,
    ]);
});

test('AC-15 & NFR-2: concurrent collector runs for same timestamp are idempotent', function (): void {
    Http::fake(['*/api/v1/import/prometheus' => Http::response('', 204)]);

    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'incus_project' => 'default',
        'name' => 'idempotent-vm',
        'status' => Running::class,
        'cpu_cores' => 2,
    ]);

    $collector = app(VmMetricsCollectorService::class);
    $t0 = 1795560000;

    $this->fakeDriver->hostMetricsOverrides[$host->id] = [
        'default/idempotent-vm' => new RawInstanceMetricsDTO('default', 'idempotent-vm', 'container', 100.0, 2, 2147483648, 1073741824, 21474836480, 16106127360, 100000, 50000, 200000, 100000, 10),
    ];
    $collector->collectForHost($host, $t0);

    $this->fakeDriver->hostMetricsOverrides[$host->id] = [
        'default/idempotent-vm' => new RawInstanceMetricsDTO('default', 'idempotent-vm', 'container', 112.0, 2, 2147483648, 1073741824, 21474836480, 16106127360, 160000, 110000, 260000, 160000, 10),
    ];

    expect($collector->collectForHost($host, $t0 + 60))->toBe(1)
        ->and($collector->collectForHost($host, $t0 + 60))->toBe(1);
});

test('AC-19 & NFR-9: performs exactly one bulk HTTP write per host node instead of one per VM', function (): void {
    $writeCount = 0;
    Http::fake(function () use (&$writeCount) {
        $writeCount++;

        return Http::response('', 204);
    });

    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    VirtualMachine::factory()->count(15)->create(['host_id' => $host->id, 'status' => Running::class]);

    $written = app(VmMetricsCollectorService::class)->collectForHost($host, 1795560000);

    expect($written)->toBe(15)
        ->and($writeCount)->toBe(1);
});
