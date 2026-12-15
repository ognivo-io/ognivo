<?php

declare(strict_types=1);

use App\Enums\Auth\TokenAbility;
use App\Models\Host;
use App\Models\ServiceToken;
use App\Models\User;
use App\Models\VirtualMachine;
use App\States\Vm\Deleted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Cache::flush();
    Role::firstOrCreate(['name' => 'admin']);
    Role::firstOrCreate(['name' => 'customer']);
    config([
        'metrics.enabled' => true,
        'metrics.interval_seconds' => 60,
        'metrics.retention_days' => 35,
        'metrics.rate_limit_per_minute' => 60,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function fakeEmptyVictoriaMetrics(): void
{
    Http::fake([
        '*/api/v1/query_range*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => []]], 200),
        '*/api/v1/query*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => []]], 200),
    ]);
}

it('isolates cached and uncached metrics behind 404 for other tenants and enforces tenant_id in MetricsQL', function (): void {
    $capturedQueries = [];
    Http::fake(function (Request $request) use (&$capturedQueries) {
        $capturedQueries[] = (string) ($request->data()['query'] ?? '');
        if (str_contains($request->url(), '/api/v1/query_range')) {
            return Http::response(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => []]], 200);
        }

        return Http::response(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => []]], 200);
    });

    $host = Host::factory()->create();
    $tenantA = User::factory()->create(['status' => 'active']);
    $tenantA->assignRole('customer');
    $tenantB = User::factory()->create(['status' => 'active']);
    $tenantB->assignRole('customer');

    $vmB = VirtualMachine::factory()->create(['user_id' => $tenantB->id, 'host_id' => $host->id]);

    Sanctum::actingAs($tenantB);
    $this->getJson("/api/v1/vms/{$vmB->id}/metrics?range=1h")->assertOk();

    foreach ($capturedQueries as $q) {
        expect($q)->toContain(sprintf('vm_id="%d",tenant_id="%d"', $vmB->id, $tenantB->id));
    }

    config(['app.debug' => false]);
    $this->app['auth']->forgetGuards();
    Sanctum::actingAs($tenantA);

    $otherResponse = $this->getJson("/api/v1/vms/{$vmB->id}/metrics?range=1h");
    $missingResponse = $this->getJson('/api/v1/vms/999999/metrics?range=1h');

    $otherResponse->assertNotFound();
    $missingResponse->assertNotFound();

    expect(array_keys($otherResponse->json()))->toBe(['message'])
        ->and(array_keys($missingResponse->json()))->toBe(['message']);

    $this->getJson("/api/v1/vms/{$vmB->id}/metrics?range=999d")->assertNotFound();
});

it('enforces vm_id and tenant_id selector on external service-token metrics endpoint', function (): void {
    $capturedQueries = [];
    Http::fake(function (Request $request) use (&$capturedQueries) {
        $capturedQueries[] = (string) ($request->data()['query'] ?? '');
        if (str_contains($request->url(), '/api/v1/query_range')) {
            return Http::response(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => []]], 200);
        }

        return Http::response(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => []]], 200);
    });

    $host = Host::factory()->create();
    $tenant = User::factory()->create(['status' => 'active']);
    $vm = VirtualMachine::factory()->create(['user_id' => $tenant->id, 'host_id' => $host->id]);

    $generated = ServiceToken::generate(
        name: 'VM Metrics Reader',
        abilities: [TokenAbility::MetricsRead->value],
    );

    $this->withToken($generated['plain_text_token'])
        ->getJson("/api/v1/external/vms/{$vm->id}/metrics?range=1h")
        ->assertOk()
        ->assertJsonPath('tier', 'victoriametrics');

    expect($capturedQueries)->not->toBeEmpty();
    foreach ($capturedQueries as $q) {
        expect($q)->toContain(sprintf('vm_id="%d",tenant_id="%d"', $vm->id, $tenant->id));
    }
});

it('caps points at 500 across all five ranges under VictoriaMetrics tier', function (): void {
    fakeEmptyVictoriaMetrics();

    $host = Host::factory()->create();
    $owner = User::factory()->create(['status' => 'active']);
    $owner->assignRole('customer');
    $vm = VirtualMachine::factory()->create(['user_id' => $owner->id, 'host_id' => $host->id]);

    Sanctum::actingAs($owner);

    foreach (['1h', '6h', '24h', '7d', '30d'] as $range) {
        $response = $this->getJson("/api/v1/vms/{$vm->id}/metrics?range={$range}")->assertOk();

        expect($response->json('tier'))->toBe('victoriametrics')
            ->and(count($response->json('series.cpu.points')))->toBeLessThanOrEqual(500);

        if ($range === '7d') {
            expect($response->json('bucket_width_seconds'))->toBe(1500)
                ->and(count($response->json('series.cpu.points')))->toBe(403);
        }

        if ($range === '30d') {
            expect($response->json('bucket_width_seconds'))->toBe(7200)
                ->and(count($response->json('series.cpu.points')))->toBe(360);
        }
    }
});

it('returns 503 metrics_disabled when disabled and 503 metrics_store_unavailable without caching when VictoriaMetrics is down', function (): void {
    $host = Host::factory()->create();
    $owner = User::factory()->create(['status' => 'active']);
    $owner->assignRole('customer');
    $vm = VirtualMachine::factory()->create(['user_id' => $owner->id, 'host_id' => $host->id]);

    Sanctum::actingAs($owner);

    config(['metrics.enabled' => false]);
    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")
        ->assertStatus(503)
        ->assertJsonPath('code', 'metrics_disabled');

    $vmDown = true;
    config(['metrics.enabled' => true]);
    Http::fake(function (Request $request) use (&$vmDown) {
        if ($vmDown) {
            throw new ConnectionException('Connection refused');
        }

        if (str_contains($request->url(), '/api/v1/query_range')) {
            return Http::response(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => []]], 200);
        }

        return Http::response(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => []]], 200);
    });

    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")
        ->assertStatus(503)
        ->assertJsonPath('code', 'metrics_store_unavailable');

    // Recovery on next call proves the 503 outage was not cached.
    $vmDown = false;
    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")->assertOk();
});

it('returns 404 for deleted instances even for owner or admin', function (): void {
    fakeEmptyVictoriaMetrics();

    $host = Host::factory()->create();
    $owner = User::factory()->create(['status' => 'active']);
    $owner->assignRole('customer');
    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('admin');

    $vm = VirtualMachine::factory()->create(['user_id' => $owner->id, 'host_id' => $host->id]);
    $vm->status->transitionTo(Deleted::class);
    $vm->save();

    Sanctum::actingAs($owner);
    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")->assertNotFound();

    $this->app['auth']->forgetGuards();
    Sanctum::actingAs($admin);
    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")->assertNotFound();
});

it('distinguishes gap nulls from unavailable guest-agent nulls', function (): void {
    $now = intdiv(time(), 60) * 60;

    $step = 60;
    $sampleTs = $now - 60;
    $evalSample = $sampleTs + $step - 1;

    Http::fake(function (Request $request) use ($evalSample, $now, $sampleTs) {
        $url = $request->url();
        if (str_contains($url, '/api/v1/query_range')) {
            $query = (string) ($request->data()['query'] ?? '');
            if (str_starts_with($query, 'rollup(')) {
                return Http::response([
                    'status' => 'success',
                    'data' => [
                        'resultType' => 'matrix',
                        'result' => [
                            ['metric' => ['__name__' => 'ognivo_vm_cpu_usage_bp', 'rollup' => 'avg'], 'values' => [[$evalSample, '2500']]],
                            ['metric' => ['__name__' => 'ognivo_vm_cpu_usage_bp', 'rollup' => 'min'], 'values' => [[$evalSample, '2500']]],
                            ['metric' => ['__name__' => 'ognivo_vm_cpu_usage_bp', 'rollup' => 'max'], 'values' => [[$evalSample, '2500']]],
                        ],
                    ],
                ], 200);
            }

            return Http::response([
                'status' => 'success',
                'data' => [
                    'resultType' => 'matrix',
                    'result' => [
                        ['metric' => ['group' => 'cpu'], 'values' => [[$evalSample, '1']]],
                        ['metric' => ['group' => 'memory'], 'values' => [[$evalSample, '0']]],
                        ['metric' => ['group' => 'disk_space'], 'values' => [[$evalSample, '0']]],
                        ['metric' => ['group' => 'disk_io'], 'values' => [[$evalSample, '1']]],
                        ['metric' => ['group' => 'network'], 'values' => [[$evalSample, '1']]],
                    ],
                ],
            ], 200);
        }

        return Http::response([
            'status' => 'success',
            'data' => ['resultType' => 'vector', 'result' => [['metric' => [], 'value' => [$now, (string) $sampleTs]]]],
        ], 200);
    });

    $host = Host::factory()->create();
    $owner = User::factory()->create(['status' => 'active']);
    $owner->assignRole('customer');
    $vm = VirtualMachine::factory()->create(['user_id' => $owner->id, 'host_id' => $host->id, 'instance_type' => 'virtual-machine']);

    Sanctum::actingAs($owner);
    $response = $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h&metrics=cpu,memory,network")->assertOk();

    $memPoints = collect($response->json('series.memory.points'));
    $netPoints = collect($response->json('series.network.rx'));
    $cpuPoints = collect($response->json('series.cpu.points'));

    expect($response->json('series.memory.available'))->toBeFalse()
        ->and($response->json('series.memory.unavailable_reason'))->toBe('guest_agent_not_running')
        ->and($memPoints->firstWhere('ts', $sampleTs)['reason'])->toBe('unavailable')
        ->and($netPoints->firstWhere('ts', $sampleTs)['reason'])->toBe('gap')
        ->and($cpuPoints->firstWhere('ts', $sampleTs)['avg'])->toBe(25)
        ->and($cpuPoints->firstWhere('ts', $sampleTs)['reason'])->toBeNull();
});

it('validates query parameters and enforces per-user rate limiting', function (): void {
    fakeEmptyVictoriaMetrics();
    config(['metrics.rate_limit_per_minute' => 2]);

    $host = Host::factory()->create();
    $owner = User::factory()->create(['status' => 'active']);
    $owner->assignRole('customer');
    $vm = VirtualMachine::factory()->create(['user_id' => $owner->id, 'host_id' => $host->id]);

    Sanctum::actingAs($owner);

    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=invalid")->assertUnprocessable();
    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")->assertOk();
    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")->assertStatus(429);
});

it('serves concurrent requests from shared cache and supports ETag 304 Not Modified', function (): void {
    $queryCalls = 0;
    Http::fake(function (Request $request) use (&$queryCalls) {
        if (str_contains($request->url(), '/api/v1/query_range')) {
            $queryCalls++;

            return Http::response(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => []]], 200);
        }

        return Http::response(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => []]], 200);
    });

    $host = Host::factory()->create();
    $owner = User::factory()->create(['status' => 'active']);
    $owner->assignRole('customer');
    $vm = VirtualMachine::factory()->create(['user_id' => $owner->id, 'host_id' => $host->id]);

    Sanctum::actingAs($owner);

    $first = $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")->assertOk();
    $etag = $first->headers->get('ETag');
    $callsAfterFirst = $queryCalls;

    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")->assertOk();
    expect($queryCalls)->toBe($callsAfterFirst);

    $this->withHeader('If-None-Match', (string) $etag)
        ->getJson("/api/v1/vms/{$vm->id}/metrics?range=1h")
        ->assertStatus(304);
});

it('exposes metrics_retention_days in admin settings and hides unavailable ranges when retention is reduced', function (): void {
    fakeEmptyVictoriaMetrics();

    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('admin');
    $vm = VirtualMachine::factory()->create(['user_id' => $admin->id]);

    Sanctum::actingAs($admin);

    config(['metrics.retention_days' => 20]);

    $this->getJson('/api/v1/admin/settings')
        ->assertOk()
        ->assertJsonPath('settings.metrics_retention_days', 20)
        ->assertJsonPath('settings.metrics_available_ranges', ['1h', '6h', '24h', '7d']);

    $this->getJson("/api/v1/vms/{$vm->id}/metrics?range=30d")
        ->assertUnprocessable();
});
