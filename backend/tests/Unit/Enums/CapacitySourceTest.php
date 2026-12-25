<?php

declare(strict_types=1);

use App\Enums\Hypervisor\CapacitySource;
use App\Models\Host;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('CapacitySource exposes expected cases and tolerant mapping', function (): void {
    expect(CapacitySource::values())->toBe(['manual', 'discovered', 'unknown'])
        ->and(CapacitySource::Manual->isManual())->toBeTrue()
        ->and(CapacitySource::Manual->isKnown())->toBeTrue()
        ->and(CapacitySource::Discovered->isDiscovered())->toBeTrue()
        ->and(CapacitySource::Discovered->isKnown())->toBeTrue()
        ->and(CapacitySource::Unknown->isUnknown())->toBeTrue()
        ->and(CapacitySource::Unknown->isKnown())->toBeFalse()
        ->and(CapacitySource::fromTolerant('manual'))->toBe(CapacitySource::Manual)
        ->and(CapacitySource::fromTolerant('discovered'))->toBe(CapacitySource::Discovered)
        ->and(CapacitySource::fromTolerant('unknown'))->toBe(CapacitySource::Unknown)
        ->and(CapacitySource::fromTolerant('unexpected-value'))->toBe(CapacitySource::Unknown)
        ->and(CapacitySource::fromTolerant(''))->toBe(CapacitySource::Unknown)
        ->and(CapacitySource::fromTolerant(null))->toBe(CapacitySource::Unknown);
});

test('TolerantCapacitySourceCast maps unknown DB values to Unknown and Host creating defaults', function (): void {
    $host = Host::factory()->create(['capacity_source' => 'legacy-source']);

    expect($host->capacity_source)->toBe(CapacitySource::Unknown)
        ->and(DB::table('hosts')->where('id', $host->id)->value('capacity_source'))->toBe('legacy-source');

    $nullSourceHost = Host::create([
        'name' => 'null-source-host',
        'endpoint_url' => 'https://10.99.99.99:8443',
        'driver' => 'fake',
        'total_cpu_cores' => 32,
        'total_ram_mb' => 65536,
        'capacity_source' => null,
    ]);
    ensureDefaultPoolId($nullSourceHost);

    expect($nullSourceHost->capacity_source)->toBe(CapacitySource::Unknown)
        ->and(DB::table('hosts')->where('id', $nullSourceHost->id)->value('capacity_source'))->toBe('unknown');
});
