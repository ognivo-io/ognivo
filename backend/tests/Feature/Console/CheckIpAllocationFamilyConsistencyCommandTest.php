<?php

declare(strict_types=1);

use App\Models\Host;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\IpManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

test('ipam:check-family-consistency exits with success when all allocations match their parent pools', function (): void {
    $host = Host::factory()->create();
    $user = User::factory()->create();

    $v4Pool = IpPool::factory()->create([
        'host_id' => $host->id,
        'ip_version' => 4,
        'cidr' => '192.0.2.0/24',
        'first_usable' => '192.0.2.10',
        'last_usable' => '192.0.2.50',
        'gateway' => '192.0.2.1',
        'excluded_ips' => ['192.0.2.1'],
    ]);

    $v6Pool = IpPool::factory()->create([
        'host_id' => $host->id,
        'ip_version' => 6,
        'cidr' => '2001:db8:10::/64',
        'first_usable' => '2001:db8:10::10',
        'last_usable' => '2001:db8:10::ff',
        'gateway' => null,
        'excluded_ips' => [],
    ]);

    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
    ]);

    /** @var IpManagementService $ipService */
    $ipService = app(IpManagementService::class);
    $ipService->allocateIp($v4Pool, $vm, $user);
    $ipService->allocateIp($v6Pool, $vm, $user);

    $this->artisan('ipam:check-family-consistency')
        ->expectsOutputToContain('All IP allocation family values match their parent pools.')
        ->assertExitCode(Command::SUCCESS);
});

test('ipam:check-family-consistency exits with failure and outputs offending allocation id when corrupted', function (): void {
    $host = Host::factory()->create();
    $user = User::factory()->create();

    $v6Pool = IpPool::factory()->create([
        'host_id' => $host->id,
        'ip_version' => 6,
        'cidr' => '2001:db8:20::/64',
        'first_usable' => '2001:db8:20::10',
        'last_usable' => '2001:db8:20::ff',
        'gateway' => null,
        'excluded_ips' => [],
    ]);

    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
    ]);

    /** @var IpManagementService $ipService */
    $ipService = app(IpManagementService::class);
    $v6Allocation = $ipService->allocateIp($v6Pool, $vm, $user);

    DB::table('ip_allocations')
        ->where('id', $v6Allocation->id)
        ->update(['ip_version' => 4]);

    $this->artisan('ipam:check-family-consistency')
        ->expectsOutputToContain('Found 1 IP allocation family mismatch(es).')
        ->expectsOutputToContain((string) $v6Allocation->id)
        ->assertExitCode(Command::FAILURE);

    $exitCode = Artisan::call('ipam:check-family-consistency');
    $output = Artisan::output();

    expect($exitCode)->toBe(Command::FAILURE);
    expect($output)->toContain((string) $v6Allocation->id);
    expect($output)->toContain((string) $v6Pool->id);
    expect($output)->toContain('| 4');
    expect($output)->toContain('| 6');
});
