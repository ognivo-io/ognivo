<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Actions\Ipam\AllocateIpAction;
use App\Actions\Ipam\CreatePoolAction;
use App\Actions\Ipam\UpdatePoolAction;
use App\DTO\Network\CreateIpPoolDTO;
use App\DTO\Network\UpdateIpPoolDTO;
use App\Enums\Network\NetworkMode;
use App\Enums\NetworkStatus;
use App\Exceptions\PoolAllocationConflictException;
use App\Models\Host;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Queries\Ipam\CheckPoolOverlapQuery;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\NetworkConstants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class IpManagementPoolCrudTest extends TestCase
{
    use RefreshDatabase;

    private Host $host;

    private Host $otherHost;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->host = Host::create([
            'name' => 'crud-host-1',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
            'total_storage_gb' => 1000,
        ]);

        $this->otherHost = Host::create([
            'name' => 'crud-host-2',
            'endpoint_url' => 'https://127.0.0.2:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
            'total_storage_gb' => 500,
        ]);

        $this->user = User::factory()->create();
    }

    public function test_create_ipv6_pool_canonicalizes_addresses_persists_version_and_applies_v6_dns_defaults(): void
    {
        $pool = app(CreatePoolAction::class)->handle(new CreateIpPoolDTO(
            name: 'Canonical IPv6 Pool',
            cidr: '2001:0db8:0000:0000:0000:0000:0000:0042/64',
            hostId: $this->host->id,
            ipVersion: 6,
            firstUsable: '2001:0db8:0000:0000:0000:0000:0000:0001',
            lastUsable: '2001:0db8:0000:0000:0000:0000:0000:ffff',
            networkMode: NetworkMode::Routed,
            parentInterface: 'eth0',
            gateway: '2001:0DB8::0001',
            dnsServers: null,
            excludedIps: ['2001:0db8::0010', '2001:db8::10', '2001:0db8:0:0:0:0:0:20'],
        ));

        $this->assertSame(6, $pool->ip_version);
        $this->assertSame('2001:db8::/64', $pool->cidr);
        $this->assertSame('2001:db8::/64', $pool->subnet);
        $this->assertSame('2001:db8::1', $pool->first_usable);
        $this->assertSame('2001:db8::ffff', $pool->last_usable);
        $this->assertSame('2001:db8::1', $pool->gateway);
        $this->assertSame(['2001:db8::10', '2001:db8::20'], $pool->excluded_ips);
        $this->assertSame(NetworkConstants::DEFAULT_DNS_SERVERS_V6, $pool->dns_servers);

        // Empty DNS array also defaults per family
        $v4Pool = app(CreatePoolAction::class)->handle(new CreateIpPoolDTO(
            name: 'Default V4 DNS Pool',
            cidr: '198.51.100.0/24',
            hostId: $this->host->id,
            ipVersion: 4,
            networkMode: NetworkMode::Routed,
            parentInterface: 'eth0',
            dnsServers: [],
        ));
        $this->assertSame(4, $v4Pool->ip_version);
        $this->assertSame(NetworkConstants::DEFAULT_DNS_SERVERS_V4, $v4Pool->dns_servers);
    }

    public function test_update_pool_rejects_ip_version_change_even_with_zero_allocations(): void
    {
        $pool = app(CreatePoolAction::class)->handle(new CreateIpPoolDTO(
            name: 'Immutable Version Pool',
            cidr: '2001:db8:100::/64',
            hostId: $this->host->id,
            ipVersion: 6,
            networkMode: NetworkMode::Routed,
            parentInterface: 'eth0',
        ));

        $this->assertSame(0, $pool->allocations()->count());

        try {
            app(UpdatePoolAction::class)->handle($pool, UpdateIpPoolDTO::fromArray(['ip_version' => 4]));
            $this->fail('Expected ValidationException when changing ip_version.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ip_version', $e->errors());
            $this->assertSame([__('messages.ip.ip_version_immutable')], $e->errors()['ip_version']);
        }

        // Same ip_version is allowed
        $updated = app(UpdatePoolAction::class)->handle($pool, UpdateIpPoolDTO::fromArray([
            'ip_version' => 6,
            'name' => 'Still V6 Pool',
        ]));
        $this->assertSame(6, $updated->ip_version);
        $this->assertSame('Still V6 Pool', $updated->name);
    }

    public function test_check_pool_overlap_is_fail_closed_and_family_scoped(): void
    {
        // Invalid CIDR must throw InvalidCidrException (I8 - no fail-open)
        try {
            app(CheckPoolOverlapQuery::class)->findConflict('not-a-cidr', $this->host->id, true);
            $this->fail('Expected InvalidCidrException on invalid CIDR.');
        } catch (InvalidCidrException) {
            $this->addToAssertionCount(1);
        }

        $v4Pool = app(CreatePoolAction::class)->handle(new CreateIpPoolDTO(
            name: 'Host1 V4 Public',
            cidr: '192.0.2.0/24',
            hostId: $this->host->id,
            ipVersion: 4,
            networkMode: NetworkMode::Routed,
            parentInterface: 'eth0',
            isPublic: true,
        ));

        $v6PublicPool = app(CreatePoolAction::class)->handle(new CreateIpPoolDTO(
            name: 'Host1 V6 Public',
            cidr: '2001:db8:200::/48',
            hostId: $this->host->id,
            ipVersion: 6,
            networkMode: NetworkMode::Routed,
            parentInterface: 'eth0',
            isPublic: true,
        ));

        $v6PrivatePool = app(CreatePoolAction::class)->handle(new CreateIpPoolDTO(
            name: 'Host1 V6 Private',
            cidr: 'fd00:1::/48',
            hostId: $this->host->id,
            ipVersion: 6,
            networkMode: NetworkMode::Routed,
            parentInterface: 'eth0',
            isPublic: false,
        ));

        // Overlapping IPv6 subnet on same host detected
        $overlapSameHost = app(CheckPoolOverlapQuery::class)->findConflict('2001:db8:200:1::/64', $this->host->id, false);
        $this->assertNotNull($overlapSameHost);
        $this->assertSame($v6PublicPool->id, $overlapSameHost->id);

        // Public IPv6 pool overlapping another host's public IPv6 pool detected
        $overlapPublicAcrossHosts = app(CheckPoolOverlapQuery::class)->findConflict('2001:db8:200:2::/64', $this->otherHost->id, true);
        $this->assertNotNull($overlapPublicAcrossHosts);
        $this->assertSame($v6PublicPool->id, $overlapPublicAcrossHosts->id);

        // Private IPv6 pool on another host may reuse overlapping ULA space with private pool on host1
        $this->assertNull(app(CheckPoolOverlapQuery::class)->findConflict('fd00:1::/64', $this->otherHost->id, false));

        // IPv4 + IPv6 on the same host never overlap
        $this->assertNull(app(CheckPoolOverlapQuery::class)->findConflict('2001:db8:201::/64', $this->host->id, true));
        $this->assertNull(app(CheckPoolOverlapQuery::class)->findConflict('198.51.100.0/24', $this->host->id, true));
        $this->assertNotNull(app(CheckPoolOverlapQuery::class)->findConflict('192.0.2.0/25', $this->host->id, true));
        $this->assertSame($v4Pool->id, app(CheckPoolOverlapQuery::class)->findConflict('192.0.2.0/25', $this->host->id, true)?->id);
        $this->assertNotNull($v6PrivatePool->id);
    }

    public function test_update_pool_detects_conflicts_with_allocated_ipv6_using_normalized_forms(): void
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Conflict V6 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:300::/64',
            'first_usable' => '2001:db8:300::1',
            'last_usable' => '2001:db8:300::10',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'name' => 'vm-v6-conflict',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'network_status' => NetworkStatus::Unassigned,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);

        $alloc = app(AllocateIpAction::class)->handle($pool, $vm, $this->user);
        $this->assertSame('2001:db8:300::1', $alloc->ip_string);

        // Non-canonical expanded IPv6 in excluded_ips must conflict with canonical 2001:db8:300::1
        try {
            app(UpdatePoolAction::class)->handle($pool, UpdateIpPoolDTO::fromArray([
                'excluded_ips' => ['2001:0db8:0300:0000:0000:0000:0000:0001'],
            ]));
            $this->fail('Expected PoolAllocationConflictException when excluding allocated IPv6 in expanded form.');
        } catch (PoolAllocationConflictException $e) {
            $this->assertSame($alloc->id, $e->allocationId);
            $this->assertSame('2001:db8:300::1', $e->ipAddress);
            $this->assertSame('excluded_ips', $e->field);
        }

        // Non-canonical expanded IPv6 in gateway must also conflict
        try {
            app(UpdatePoolAction::class)->handle($pool, UpdateIpPoolDTO::fromArray([
                'gateway' => '2001:0db8:0300:0000:0000:0000:0000:0001',
            ]));
            $this->fail('Expected PoolAllocationConflictException when setting gateway to allocated IPv6 in expanded form.');
        } catch (PoolAllocationConflictException $e) {
            $this->assertSame($alloc->id, $e->allocationId);
            $this->assertSame('2001:db8:300::1', $e->ipAddress);
            $this->assertSame('gateway', $e->field);
        }
    }
}
