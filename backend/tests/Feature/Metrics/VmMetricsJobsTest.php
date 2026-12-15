<?php

declare(strict_types=1);

use App\Jobs\CollectHostMetricsJob;
use App\Models\Host;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\IncusEventSyncService;
use App\States\Vm\Deleted;
use App\States\Vm\Running;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

afterEach(function (): void {
    HypervisorManager::resetFake();
});

test('disabled feature flag stops hypervisor collection without touching VictoriaMetrics', function (): void {
    $fakeDriver = new FakeHypervisorDriver;
    HypervisorManager::fake($fakeDriver);
    Http::fake();

    config(['metrics.enabled' => false]);

    $host = Host::factory()->create([
        'driver' => 'fake',
        'is_active' => true,
        'status' => 'ok',
    ]);

    VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'status' => Running::class,
    ]);

    $this->artisan('metrics:collect', ['--sync' => true, '--now' => 1795557600])->assertSuccessful();

    expect($fakeDriver->metricsRequestCount)->toBe(0);
    Http::assertNothingSent();
});

test('VictoriaMetrics write outage drops sample batch without triggering hypervisor backoff', function (): void {
    $fakeDriver = new FakeHypervisorDriver;
    HypervisorManager::fake($fakeDriver);

    Http::fake([
        '*/api/v1/import/prometheus' => Http::response('service unavailable', 503),
    ]);

    config(['metrics.enabled' => true, 'metrics.interval_seconds' => 60]);

    $host = Host::factory()->create([
        'driver' => 'fake',
        'is_active' => true,
        'status' => 'ok',
    ]);

    $vm = VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'status' => Running::class,
    ]);

    CollectHostMetricsJob::dispatchSync($host->id, 1795560000);

    $host->refresh();

    expect($host->metrics_consecutive_failures)->toBe(0)
        ->and($host->metrics_backoff_until)->toBeNull()
        ->and($host->metrics_last_success_at)->not->toBeNull()
        ->and(Cache::get("metrics:counters:{$vm->id}"))->not->toBeNull()
        ->and((int) Cache::get('metrics:store:dropped_batches'))->toBe(1);
});

test('transitioning VM to Deleted clears caches and calls VictoriaMetrics delete_series when purge_on_delete is true', function (): void {
    Http::fake([
        '*/api/v1/admin/tsdb/delete_series' => Http::response('', 204),
    ]);

    config(['metrics.purge_on_delete' => true]);

    $vm = VirtualMachine::factory()->create(['status' => Running::class]);
    $otherVm = VirtualMachine::factory()->create(['status' => Running::class]);

    Cache::put("metrics:counters:{$vm->id}", ['ts' => 123], 600);
    Cache::put("metrics:totals_latest:{$vm->id}", ['cpu_cores' => 2], 600);
    Cache::put("metrics:counters:{$otherVm->id}", ['ts' => 123], 600);

    $vm->status->transitionTo(Deleted::class);
    $vm->save();

    Http::assertSent(function (Request $request) use ($vm): bool {
        return str_contains($request->url(), '/api/v1/admin/tsdb/delete_series')
            && $request->data() === ['match[]' => sprintf('{vm_id="%d"}', $vm->id)];
    });

    expect(Cache::get("metrics:counters:{$vm->id}"))->toBeNull()
        ->and(Cache::get("metrics:totals_latest:{$vm->id}"))->toBeNull()
        ->and(Cache::get("metrics:counters:{$otherVm->id}"))->toBe(['ts' => 123]);
});

test('transitioning VM to Deleted skips delete_series when purge_on_delete is false', function (): void {
    Http::fake();
    config(['metrics.purge_on_delete' => false]);

    $vm = VirtualMachine::factory()->create(['status' => Running::class]);
    Cache::put("metrics:counters:{$vm->id}", ['ts' => 123], 600);
    Cache::put("metrics:totals_latest:{$vm->id}", ['cpu_cores' => 2], 600);

    $vm->status->transitionTo(Deleted::class);
    $vm->save();

    Http::assertNothingSent();
    expect(Cache::get("metrics:counters:{$vm->id}"))->toBeNull()
        ->and(Cache::get("metrics:totals_latest:{$vm->id}"))->toBeNull();
});

test('Incus lifecycle instance-stopped event clears counter cache for the VM', function (): void {
    $host = Host::factory()->create([
        'driver' => 'fake',
        'is_active' => true,
        'status' => 'ok',
    ]);

    $vm = VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'incus_project' => 'default',
        'name' => 'stop-event-vm',
        'status' => Running::class,
    ]);

    Cache::put("metrics:counters:{$vm->id}", ['ts' => 123], 600);

    app(IncusEventSyncService::class)->handleLifecycleEvent($host, [
        'type' => 'lifecycle',
        'metadata' => [
            'action' => 'instance-stopped',
            'source' => "/1.0/instances/{$vm->name}",
            'project' => $vm->incus_project,
        ],
    ]);

    expect(Cache::get("metrics:counters:{$vm->id}"))->toBeNull()
        ->and($vm->fresh()->status->getValue())->toBe('stopped');
});
