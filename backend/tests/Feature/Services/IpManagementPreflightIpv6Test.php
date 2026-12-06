<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Actions\Ipam\PreflightPoolAction;
use App\Models\Host;
use App\Models\IpPool;
use App\Services\PanelCertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class IpManagementPreflightIpv6Test extends TestCase
{
    use RefreshDatabase;

    private Host $host;

    protected function setUp(): void
    {
        parent::setUp();

        app(PanelCertificateService::class)->generate(365);

        $this->host = Host::create([
            'name' => 'ipv6-preflight-node',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
            'total_storage_gb' => 2000,
        ]);
    }

    public function test_ipv6_routed_pool_returns_ok_true_with_advisory_sysctl_check_naming_parent_interface(): void
    {
        Http::fake([
            '*/1.0/networks*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'metadata' => [
                    ['name' => 'bond0', 'type' => 'bond', 'managed' => false],
                ],
            ], 200),
        ]);

        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Routed Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:100::/64',
            'first_usable' => '2001:db8:100::10',
            'last_usable' => '2001:db8:100::ffff',
            'network_mode' => 'routed',
            'parent_interface' => 'bond0',
        ]);

        $result = app(PreflightPoolAction::class)->handle($pool)->toArray();

        $this->assertTrue($result['ok']);

        $advisory = collect($result['checks'])->firstWhere('advisory', true);
        $this->assertNotNull($advisory);
        $this->assertTrue($advisory['advisory']);
        $this->assertFalse($advisory['ok']);
        $this->assertStringContainsString('net.ipv6.conf.all.forwarding=1', $advisory['hint']);
        $this->assertStringContainsString('net.ipv6.conf.bond0.forwarding=1', $advisory['hint']);
        $this->assertStringContainsString('net.ipv6.conf.all.proxy_ndp=1', $advisory['hint']);
        $this->assertStringContainsString('net.ipv6.conf.bond0.proxy_ndp=1', $advisory['hint']);
        $this->assertStringContainsString('cannot read host sysctls via the Incus API', $advisory['hint']);
    }

    public function test_ipv6_bridged_and_macvlan_pools_return_advisory_upstream_nd_and_isolation_checks_without_failing_ok(): void
    {
        Http::fake([
            '*/1.0/networks*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'metadata' => [
                    ['name' => 'br0', 'type' => 'bridge', 'managed' => false],
                    ['name' => 'eno1', 'type' => 'physical', 'managed' => false],
                ],
            ], 200),
        ]);

        $bridgedPool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Bridged Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:200::/64',
            'first_usable' => '2001:db8:200::10',
            'last_usable' => '2001:db8:200::ffff',
            'gateway' => 'fe80::1',
            'network_mode' => 'bridged',
            'parent_interface' => 'br0',
        ]);

        $bridgedResult = app(PreflightPoolAction::class)->handle($bridgedPool)->toArray();
        $this->assertTrue($bridgedResult['ok']);

        $bridgedChecks = collect($bridgedResult['checks']);
        $this->assertTrue($bridgedChecks->firstWhere('name', 'Gateway configured')['ok']);
        $this->assertStringContainsString('Link-local gateway', $bridgedChecks->firstWhere('name', 'Gateway configured')['hint']);

        $bridgedAdvisory = $bridgedChecks->firstWhere('advisory', true);
        $this->assertNotNull($bridgedAdvisory);
        $this->assertFalse($bridgedAdvisory['ok']);
        $this->assertStringContainsString('Neighbor Discovery', $bridgedAdvisory['hint']);
        $this->assertStringContainsString('Anti-spoofing', $bridgedAdvisory['hint']);

        $macvlanPool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Macvlan Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:300::/64',
            'first_usable' => '2001:db8:300::10',
            'last_usable' => '2001:db8:300::ffff',
            'gateway' => '2001:db8:300::1',
            'network_mode' => 'macvlan',
            'parent_interface' => 'eno1',
        ]);

        $macvlanResult = app(PreflightPoolAction::class)->handle($macvlanPool)->toArray();
        $this->assertTrue($macvlanResult['ok']);

        $macvlanAdvisory = collect($macvlanResult['checks'])->firstWhere('advisory', true);
        $this->assertNotNull($macvlanAdvisory);
        $this->assertFalse($macvlanAdvisory['ok']);
        $this->assertStringContainsString('Neighbor Discovery', $macvlanAdvisory['hint']);
        $this->assertStringContainsString('L2 tenant isolation', $macvlanAdvisory['hint']);
    }

    public function test_blocking_ipv6_failures_still_flip_ok_to_false_and_ipv4_preflight_is_unchanged(): void
    {
        Http::fake([
            '*/1.0/networks*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'metadata' => [
                    ['name' => 'eth0', 'type' => 'physical', 'managed' => false],
                ],
            ], 200),
        ]);

        $badIpv6Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Missing Parent',
            'ip_version' => 6,
            'cidr' => '2001:db8:400::/64',
            'first_usable' => '2001:db8:400::10',
            'last_usable' => '2001:db8:400::ffff',
            'network_mode' => 'routed',
            'parent_interface' => 'missing0',
        ]);

        $badResult = app(PreflightPoolAction::class)->handle($badIpv6Pool)->toArray();
        $this->assertFalse($badResult['ok']);

        $ipv4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv4 Routed Unchanged',
            'ip_version' => 4,
            'cidr' => '203.0.113.0/24',
            'first_usable' => '203.0.113.10',
            'last_usable' => '203.0.113.50',
            'gateway' => '203.0.113.1',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $v4Result = app(PreflightPoolAction::class)->handle($ipv4Pool)->toArray();
        $this->assertTrue($v4Result['ok']);
        foreach ($v4Result['checks'] as $check) {
            $this->assertFalse($check['advisory']);
        }
        $this->assertNotNull(collect($v4Result['checks'])->firstWhere('name', 'Host sysctl & proxy ARP'));
    }
}
