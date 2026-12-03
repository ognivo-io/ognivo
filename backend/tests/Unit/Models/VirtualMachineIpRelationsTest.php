<?php

declare(strict_types=1);

use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Events\AdminVirtualMachineStatusUpdated;
use App\Events\VirtualMachineStatusUpdated;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function createVmRelationFixtures(): array
{
    $user = User::factory()->create();
    $host = Host::factory()->create();

    $ipv4Pool = IpPool::factory()->create([
        'host_id' => $host->id,
        'ip_version' => 4,
        'cidr' => '198.51.100.0/24',
        'first_usable' => '198.51.100.2',
        'last_usable' => '198.51.100.254',
        'gateway' => '198.51.100.1',
    ]);

    $ipv6Pool = IpPool::factory()->create([
        'host_id' => $host->id,
        'ip_version' => 6,
        'cidr' => '2001:db8:100::/64',
        'first_usable' => '2001:db8:100::2',
        'last_usable' => '2001:db8:100::ff',
        'gateway' => '2001:db8:100::1',
        'dns_servers' => ['2606:4700:4700::1111'],
        'excluded_ips' => [],
    ]);

    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
    ]);

    return compact('user', 'host', 'ipv4Pool', 'ipv6Pool', 'vm');
}

it('resolves ipv4Allocation, ipv6Allocation, and deterministic primaryAllocation even when ipv6 has lower id', function (): void {
    $fixtures = createVmRelationFixtures();
    /** @var VirtualMachine $vm */
    $vm = $fixtures['vm'];
    $mac = '02:54:aa:bb:cc:01';

    // Insert IPv6 allocation FIRST so it has a lower id than the IPv4 allocation.
    $ipv6Alloc = IpAllocation::create([
        'pool_id' => $fixtures['ipv6Pool']->id,
        'address' => inet_pton('2001:db8:100::10'),
        'ip_string' => '2001:db8:100::10',
        'ip_version' => 6,
        'virtual_machine_id' => $vm->id,
        'user_id' => $fixtures['user']->id,
        'mac_address' => $mac,
        'status' => IpAllocationStatus::Allocated,
        'allocated_at' => now(),
    ]);

    $ipv4Alloc = IpAllocation::create([
        'pool_id' => $fixtures['ipv4Pool']->id,
        'address' => inet_pton('198.51.100.10'),
        'ip_string' => '198.51.100.10',
        'ip_version' => 4,
        'virtual_machine_id' => $vm->id,
        'user_id' => $fixtures['user']->id,
        'mac_address' => $mac,
        'status' => IpAllocationStatus::Allocated,
        'allocated_at' => now(),
    ]);

    expect($ipv6Alloc->id)->toBeLessThan($ipv4Alloc->id)
        ->and($ipv6Alloc->ip_version)->toBe(6)
        ->and($ipv4Alloc->ip_version)->toBe(4)
        ->and($vm->ipv4Allocation?->is($ipv4Alloc))->toBeTrue()
        ->and($vm->ipv6Allocation?->is($ipv6Alloc))->toBeTrue()
        ->and($vm->primaryAllocation?->is($ipv4Alloc))->toBeTrue();

    $eagerVm = VirtualMachine::with(['ipv4Allocation', 'ipv6Allocation', 'primaryAllocation'])->findOrFail($vm->id);

    expect($eagerVm->ipv4Allocation?->is($ipv4Alloc))->toBeTrue()
        ->and($eagerVm->ipv6Allocation?->is($ipv6Alloc))->toBeTrue()
        ->and($eagerVm->primaryAllocation?->is($ipv4Alloc))->toBeTrue();
});

it('derives mac_address from any allocated row when one or both families are present', function (): void {
    $fixtures = createVmRelationFixtures();
    /** @var VirtualMachine $vmNoAlloc */
    $vmNoAlloc = $fixtures['vm'];
    expect($vmNoAlloc->mac_address)->toBeNull();

    // IPv4 only
    $vmV4Only = VirtualMachine::factory()->create([
        'user_id' => $fixtures['user']->id,
        'host_id' => $fixtures['host']->id,
    ]);
    IpAllocation::create([
        'pool_id' => $fixtures['ipv4Pool']->id,
        'address' => inet_pton('198.51.100.20'),
        'ip_string' => '198.51.100.20',
        'ip_version' => 4,
        'virtual_machine_id' => $vmV4Only->id,
        'user_id' => $fixtures['user']->id,
        'mac_address' => '02:54:00:00:00:04',
        'status' => IpAllocationStatus::Allocated,
        'allocated_at' => now(),
    ]);
    expect($vmV4Only->mac_address)->toBe('02:54:00:00:00:04');

    // IPv6 only
    $vmV6Only = VirtualMachine::factory()->create([
        'user_id' => $fixtures['user']->id,
        'host_id' => $fixtures['host']->id,
    ]);
    IpAllocation::create([
        'pool_id' => $fixtures['ipv6Pool']->id,
        'address' => inet_pton('2001:db8:100::20'),
        'ip_string' => '2001:db8:100::20',
        'ip_version' => 6,
        'virtual_machine_id' => $vmV6Only->id,
        'user_id' => $fixtures['user']->id,
        'mac_address' => '02:54:00:00:00:06',
        'status' => IpAllocationStatus::Allocated,
        'allocated_at' => now(),
    ]);
    expect($vmV6Only->mac_address)->toBe('02:54:00:00:00:06')
        ->and($vmV6Only->fresh('primaryAllocation')?->mac_address)->toBe('02:54:00:00:00:06');

    // Dual-stack (both families)
    $vmDual = VirtualMachine::factory()->create([
        'user_id' => $fixtures['user']->id,
        'host_id' => $fixtures['host']->id,
    ]);
    $sharedMac = '02:54:00:00:00:46';
    IpAllocation::create([
        'pool_id' => $fixtures['ipv6Pool']->id,
        'address' => inet_pton('2001:db8:100::30'),
        'ip_string' => '2001:db8:100::30',
        'ip_version' => 6,
        'virtual_machine_id' => $vmDual->id,
        'user_id' => $fixtures['user']->id,
        'mac_address' => $sharedMac,
        'status' => IpAllocationStatus::Allocated,
        'allocated_at' => now(),
    ]);
    IpAllocation::create([
        'pool_id' => $fixtures['ipv4Pool']->id,
        'address' => inet_pton('198.51.100.30'),
        'ip_string' => '198.51.100.30',
        'ip_version' => 4,
        'virtual_machine_id' => $vmDual->id,
        'user_id' => $fixtures['user']->id,
        'mac_address' => $sharedMac,
        'status' => IpAllocationStatus::Allocated,
        'allocated_at' => now(),
    ]);

    expect($vmDual->mac_address)->toBe($sharedMac)
        ->and($vmDual->fresh(['ipv4Allocation', 'ipv6Allocation'])?->mac_address)->toBe($sharedMac)
        ->and($vmDual->fresh(['allocations'])?->mac_address)->toBe($sharedMac);
});

it('classifies ipv6_address and ipv6_network_status updates as runtime changes rather than structural', function (): void {
    Event::fake([
        VirtualMachineStatusUpdated::class,
        AdminVirtualMachineStatusUpdated::class,
    ]);

    $vm = VirtualMachine::factory()->create();

    $vm->ipv6_address = '2001:db8:100::55';
    $vm->save();

    Event::assertDispatched(
        VirtualMachineStatusUpdated::class,
        static fn (VirtualMachineStatusUpdated $event): bool => $event->vm['id'] === $vm->id && $event->isDelta === true
    );

    Event::fake([
        VirtualMachineStatusUpdated::class,
        AdminVirtualMachineStatusUpdated::class,
    ]);

    $vm->ipv6_network_status = NetworkStatus::Observed;
    $vm->save();

    expect($vm->fresh()?->ipv6_network_status)->toBe(NetworkStatus::Observed);

    Event::assertDispatched(
        VirtualMachineStatusUpdated::class,
        static fn (VirtualMachineStatusUpdated $event): bool => $event->vm['id'] === $vm->id && $event->isDelta === true
    );

    Event::fake([
        VirtualMachineStatusUpdated::class,
        AdminVirtualMachineStatusUpdated::class,
    ]);

    $vm->name = 'renamed-structural-vm';
    $vm->save();

    Event::assertDispatched(
        VirtualMachineStatusUpdated::class,
        static fn (VirtualMachineStatusUpdated $event): bool => $event->vm['id'] === $vm->id && $event->isDelta === false
    );
});
