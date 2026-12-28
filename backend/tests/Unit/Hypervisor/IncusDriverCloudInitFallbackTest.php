<?php

declare(strict_types=1);

namespace Tests\Unit\Hypervisor;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\NetworkStatus;
use App\Enums\Vm\InstanceType;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\IncusDriver;
use App\Services\PanelCertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class IncusDriverCloudInitFallbackTest extends TestCase
{
    use RefreshDatabase;

    private Host $host;

    private User $user;

    private Image $image;

    protected function setUp(): void
    {
        parent::setUp();

        app(PanelCertificateService::class)->generate(365);

        $this->host = Host::create([
            'name' => 'incus-l2-fallback-node',
            'endpoint_url' => 'https://incus.test:8443',
            'driver' => 'incus',
            'server_public_key_pin' => 'sha256//'.base64_encode(str_repeat('i', 32)),
            'is_active' => true,
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
        ]);

        $this->user = User::factory()->create();

        $this->image = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
        $this->image->hosts()->syncWithoutDetaching([$this->host->id]);

        ImageTypeProfile::updateOrCreate(
            ['image_id' => $this->image->id, 'instance_type' => 'container'],
            [
                'has_cloud_init' => true,
                'cloud_init_alias_override' => 'ubuntu/24.04/cloud',
                'has_agent' => false,
                'agent_requires_cdrom' => false,
                'ssh_server' => SshServerMode::Install,
                'default_user' => 'root',
                'capabilities_source' => CapabilitiesSource::Declared,
            ]
        );

        ImageTypeProfile::updateOrCreate(
            ['image_id' => $this->image->id, 'instance_type' => 'virtual-machine'],
            [
                'has_cloud_init' => true,
                'cloud_init_alias_override' => 'ubuntu/24.04/cloud',
                'has_agent' => true,
                'agent_requires_cdrom' => false,
                'ssh_server' => SshServerMode::Install,
                'default_user' => 'ubuntu',
                'capabilities_source' => CapabilitiesSource::Declared,
            ]
        );
    }

    private function makeDriver(): IncusDriver
    {
        return new IncusDriver($this->host);
    }

    private function createWorkload(InstanceType $instanceType, string $networkMode, string $parentInterface, string $ip): VirtualMachine
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => sprintf('Pool-%s-%s-%s', $networkMode, $instanceType->value, uniqid()),
            'cidr' => '10.241.79.0/24',
            'first_usable' => '10.241.79.10',
            'last_usable' => '10.241.79.100',
            'gateway' => '10.241.79.1',
            'network_mode' => $networkMode,
            'parent_interface' => $parentInterface,
            'active' => true,
        ]);

        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'l2-fb-'.uniqid(),
            'incus_project' => 'default',
            'instance_type' => $instanceType,
            'status' => 'provisioning',
            'network_status' => NetworkStatus::Assigned,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
            'ipv4_address' => $ip,
        ]);

        IpAllocation::create([
            'pool_id' => $pool->id,
            'address' => inet_pton($ip),
            'ip_string' => $ip,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->user->id,
            'mac_address' => '02:54:0a:f1:4f:32',
            'status' => 'allocated',
            'allocated_at' => now(),
        ]);

        return $vm;
    }

    public function test_bridged_and_macvlan_do_not_fallback_from_cloud_alias_to_base_alias(): void
    {
        $driver = $this->makeDriver();

        $cases = [
            ['mode' => 'bridged', 'parent' => 'incusbr0', 'type' => InstanceType::VirtualMachine, 'ip' => '10.241.79.50'],
            ['mode' => 'bridged', 'parent' => 'incusbr0', 'type' => InstanceType::Container, 'ip' => '10.241.79.51'],
            ['mode' => 'macvlan', 'parent' => 'eno1', 'type' => InstanceType::VirtualMachine, 'ip' => '10.241.79.52'],
            ['mode' => 'macvlan', 'parent' => 'eno1', 'type' => InstanceType::Container, 'ip' => '10.241.79.53'],
        ];

        $postRequests = [];
        Http::fake(function (Request $request) use (&$postRequests) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/1.0/networks')) {
                return Http::response(['status' => 'Success', 'metadata' => ['/1.0/networks/incusbr0', '/1.0/networks/eno1']], 200);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), '/1.0/storage-pools/')) {
                return Http::response(['status' => 'Success', 'metadata' => ['name' => 'default', 'status' => 'Created']], 200);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), '/1.0/instances')) {
                $postRequests[] = $request->data();

                return Http::response(['error' => 'Image not found'], 404);
            }

            return Http::response(['status' => 'Success', 'metadata' => []], 200);
        });

        foreach ($cases as $case) {
            $postRequests = [];
            $vm = $this->createWorkload($case['type'], $case['mode'], $case['parent'], $case['ip']);

            $result = $driver->createInstance($vm);

            $this->assertFalse($result, "Expected createInstance to fail without fallback for {$case['mode']} {$case['type']->value}");
            $this->assertCount(1, $postRequests, "Expected exactly 1 POST /1.0/instances without base alias fallback for {$case['mode']} {$case['type']->value}");
            $this->assertSame('ubuntu/24.04/cloud', $postRequests[0]['source']['alias'] ?? null);
        }
    }

    public function test_routed_vm_retains_existing_cloud_alias_fallback_behavior(): void
    {
        $driver = $this->makeDriver();
        $postAliases = [];

        Http::fake(function (Request $request) use (&$postAliases) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/1.0/storage-pools/')) {
                return Http::response(['status' => 'Success', 'metadata' => ['name' => 'default', 'status' => 'Created']], 200);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), '/1.0/instances')) {
                $data = $request->data();
                $alias = (string) ($data['source']['alias'] ?? '');
                $postAliases[] = $alias;

                if (str_ends_with($alias, '/cloud')) {
                    return Http::response(['error' => 'Image not found'], 404);
                }

                return Http::response(['type' => 'sync', 'status' => 'Success', 'metadata' => []], 200);
            }

            return Http::response(['status' => 'Success', 'metadata' => []], 200);
        });

        $vm = $this->createWorkload(InstanceType::VirtualMachine, 'routed', 'eno1', '10.241.79.60');

        $result = $driver->createInstance($vm);

        $this->assertTrue($result);
        $this->assertSame(['ubuntu/24.04/cloud', 'ubuntu/24.04'], $postAliases);
    }
}
