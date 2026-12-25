<?php

declare(strict_types=1);

namespace Tests\Feature\Networking;

use App\Actions\Vm\ProvisionInstanceAction;
use App\DTO\Vm\CreateVmDTO;
use App\Enums\IpAllocationStatus;
use App\Enums\Network\NetworkMode;
use App\Enums\NetworkStatus;
use App\Http\Resources\VirtualMachineResource;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\HostSelector;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\NicDeviceBuilder;
use App\Services\Vps\VpsPlanChangeValidator;
use App\Services\Vps\VpsPlanVersionService;
use App\States\Vm\Running as VmRunning;
use App\States\VpsPlan\Draft as PlanDraft;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MacvlanBandwidthLimitsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private Image $image;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allow_fake_driver' => true,
            'provisioning.host_cpu_reserve_cores' => 0,
            'provisioning.host_ram_reserve_mb' => 0,
            'provisioning.host_disk_reserve_gb' => 0,
        ]);

        HypervisorManager::fake(new FakeHypervisorDriver);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->user = User::factory()->create(['status' => 'active']);
        $this->user->assignRole('customer');

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('admin');

        UserQuota::create([
            'user_id' => $this->user->id,
            'max_vms' => 5,
            'max_cpu_cores' => 16,
            'max_ram_mb' => 32768,
            'max_storage_gb' => 500,
            'max_ips' => 5,
        ]);

        $this->image = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    private function createActiveHost(string $name = 'macvlan-node-01'): Host
    {
        $host = Host::create([
            'name' => $name,
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 64,
            'total_ram_mb' => 131072,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
        ]);
        ensureDefaultPoolId($host);

        $host->images()->syncWithoutDetaching([$this->image->id]);

        return $host;
    }

    private function createIpPool(Host $host, string $mode, string $cidr = '198.51.100.0/24', string $first = '198.51.100.10', string $last = '198.51.100.50'): IpPool
    {
        return IpPool::create([
            'host_id' => $host->id,
            'name' => "{$mode}-pool-{$host->id}",
            'cidr' => $cidr,
            'first_usable' => $first,
            'last_usable' => $last,
            'gateway' => $mode === 'manual' ? null : '198.51.100.1',
            'network_mode' => $mode,
            'parent_interface' => $mode === 'manual' ? '' : 'eno1',
            'active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $versionOverrides
     * @return array{plan: VpsPlan, version: VpsPlanVersion}
     */
    private function createPublishedPlan(array $versionOverrides = []): array
    {
        /** @var VpsPlan $plan */
        $plan = VpsPlan::factory()->published()->create();

        /** @var VpsPlanVersion $version */
        $version = VpsPlanVersion::factory()->published()->create(array_merge([
            'vps_plan_id' => $plan->id,
            'version' => 1,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'instance_type' => 'virtual-machine',
            'net_download_mbps' => null,
            'net_upload_mbps' => null,
        ], $versionOverrides));

        $plan->forceFill(['current_version_id' => $version->id])->save();

        return ['plan' => $plan->fresh(), 'version' => $version->fresh()];
    }

    public function test_nic_device_builder_rejects_macvlan_with_limits_and_allows_without_limits(): void
    {
        $builder = new NicDeviceBuilder;

        $withoutLimits = $builder->build(
            networkMode: NetworkMode::Macvlan,
            parentInterface: 'eno1',
            ipv4: '198.51.100.15',
            macAddress: '02:54:c6:33:64:0f',
        );

        $this->assertSame([
            'type' => 'nic',
            'nictype' => 'macvlan',
            'parent' => 'eno1',
            'hwaddr' => '02:54:c6:33:64:0f',
        ], $withoutLimits);
        $this->assertArrayNotHasKey('limits.ingress', $withoutLimits);
        $this->assertArrayNotHasKey('limits.egress', $withoutLimits);

        foreach ([
            ['download' => 250, 'upload' => null],
            ['download' => null, 'upload' => 100],
            ['download' => 250, 'upload' => 100],
        ] as $limits) {
            try {
                $builder->build(
                    networkMode: NetworkMode::Macvlan,
                    parentInterface: 'eno1',
                    ipv4: '198.51.100.15',
                    macAddress: '02:54:c6:33:64:0f',
                    downloadMbps: $limits['download'],
                    uploadMbps: $limits['upload'],
                );
                $this->fail('Expected DomainException when bandwidth limits are passed for macvlan NIC.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('NETWORK_LIMIT_NOT_SUPPORTED_MODE', $e->getMessage());
            }
        }
    }

    public function test_host_selector_skips_macvlan_only_hosts_when_network_limits_are_required(): void
    {
        $macvlanHost = $this->createActiveHost('macvlan-only');
        $this->createIpPool($macvlanHost, 'macvlan');

        $selector = app(HostSelector::class);

        $this->assertNull($selector->select([
            'os_image' => $this->image->name,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'requires_network_limits' => true,
        ]));

        $selectedUnlimited = $selector->select([
            'os_image' => $this->image->name,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'requires_network_limits' => false,
        ]);
        $this->assertNotNull($selectedUnlimited);
        $this->assertSame($macvlanHost->id, $selectedUnlimited->id);

        try {
            $selector->validateHost($macvlanHost, [
                'os_image' => $this->image->name,
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'requires_network_limits' => true,
            ]);
            $this->fail('Expected ValidationException when validating macvlan-only host with network limits.');
        } catch (ValidationException $e) {
            $this->assertNotNull($e->response);
            $payload = json_decode((string) $e->response->getContent(), true);
            $this->assertSame('NETWORK_LIMIT_NOT_SUPPORTED_MODE', $payload['code'] ?? null);
        }
    }

    public function test_vm_provisioning_service_rejects_limited_plan_on_macvlan_only_host_with_422(): void
    {
        Queue::fake();

        $macvlanHost = $this->createActiveHost('macvlan-only-prov');
        $this->createIpPool($macvlanHost, 'macvlan');

        ['plan' => $limitedPlan] = $this->createPublishedPlan([
            'net_download_mbps' => 250,
            'net_upload_mbps' => 100,
        ]);

        $service = app(ProvisionInstanceAction::class);

        // Auto host selection
        try {
            $service->handle($this->user, CreateVmDTO::fromArray([
                'name' => 'macvlan-limited-auto',
                'vps_plan_id' => $limitedPlan->id,
                'os_image' => $this->image->name,
            ]))->instance;
            $this->fail('Expected NETWORK_LIMIT_NOT_SUPPORTED_MODE during auto host selection.');
        } catch (ValidationException $e) {
            $this->assertNotNull($e->response);
            $payload = json_decode((string) $e->response->getContent(), true);
            $this->assertSame(422, $e->response->getStatusCode());
            $this->assertSame('NETWORK_LIMIT_NOT_SUPPORTED_MODE', $payload['code'] ?? null);
        }

        // Explicit host_id selection
        try {
            $service->handle($this->user, CreateVmDTO::fromArray([
                'name' => 'macvlan-limited-explicit',
                'host_id' => $macvlanHost->id,
                'vps_plan_id' => $limitedPlan->id,
                'os_image' => $this->image->name,
            ]))->instance;
            $this->fail('Expected NETWORK_LIMIT_NOT_SUPPORTED_MODE during explicit host selection.');
        } catch (ValidationException $e) {
            $this->assertNotNull($e->response);
            $payload = json_decode((string) $e->response->getContent(), true);
            $this->assertSame(422, $e->response->getStatusCode());
            $this->assertSame('NETWORK_LIMIT_NOT_SUPPORTED_MODE', $payload['code'] ?? null);
        }

        // Unlimited plan succeeds on macvlan-only host
        ['plan' => $unlimitedPlan] = $this->createPublishedPlan([
            'net_download_mbps' => null,
            'net_upload_mbps' => null,
        ]);

        $vm = $service->handle($this->user, CreateVmDTO::fromArray([
            'name' => 'macvlan-unlimited-ok',
            'host_id' => $macvlanHost->id,
            'vps_plan_id' => $unlimitedPlan->id,
            'os_image' => $this->image->name,
        ]))->instance;

        $this->assertSame($macvlanHost->id, $vm->host_id);
        $this->assertNull($vm->net_download_mbps);
        $this->assertNull($vm->net_upload_mbps);
    }

    public function test_virtual_machine_resource_marks_network_limits_applicable_false_for_macvlan_and_true_for_routed_and_bridged(): void
    {
        $host = $this->createActiveHost('resource-node');

        $modes = [
            'macvlan' => ['expected' => false, 'cidr' => '198.51.100.0/24', 'ip' => '198.51.100.15'],
            'manual' => ['expected' => false, 'cidr' => '10.10.0.0/24', 'ip' => '10.10.0.15'],
            'routed' => ['expected' => true, 'cidr' => '203.0.113.0/24', 'ip' => '203.0.113.15'],
            'bridged' => ['expected' => true, 'cidr' => '192.0.2.0/24', 'ip' => '192.0.2.15'],
        ];

        $request = Request::create('/api/v1/vms', 'GET');
        $request->setUserResolver(fn (): User => $this->user);

        foreach ($modes as $mode => $cfg) {
            $pool = IpPool::create([
                'host_id' => $host->id,
                'name' => "{$mode}-res-pool",
                'cidr' => $cfg['cidr'],
                'gateway' => $mode === 'manual' ? null : str_replace('.15', '.1', $cfg['ip']),
                'network_mode' => $mode,
                'parent_interface' => $mode === 'manual' ? '' : 'eno1',
                'active' => true,
            ]);

            $vm = VirtualMachine::create([
                'user_id' => $this->user->id,
                'host_id' => $host->id,
                'host_storage_pool_id' => ensureDefaultPoolId($host->id),
                'name' => "vm-{$mode}-res",
                'incus_project' => 'user-'.$this->user->id,
                'instance_type' => 'virtual-machine',
                'status' => VmRunning::class,
                'cpu_cores' => 2,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => $this->image->name,
                'ipv4_address' => $cfg['ip'],
                'network_status' => NetworkStatus::Observed,
            ]);

            IpAllocation::create([
                'pool_id' => $pool->id,
                'user_id' => $this->user->id,
                'virtual_machine_id' => $vm->id,
                'address' => inet_pton($cfg['ip']),
                'ip_string' => $cfg['ip'],
                'mac_address' => '02:54:00:00:00:15',
                'status' => IpAllocationStatus::Allocated,
            ]);

            $vm->load('primaryAllocation.pool');
            $data = (new VirtualMachineResource($vm))->toArray($request);

            $this->assertSame(
                $cfg['expected'],
                $data['network_limits']['applicable'],
                sprintf('Expected network_limits.applicable to be %s for %s mode.', $cfg['expected'] ? 'true' : 'false', $mode),
            );
        }
    }

    public function test_vps_plan_change_validator_rejects_bandwidth_limited_change_on_macvlan_vm(): void
    {
        $host = $this->createActiveHost('plan-change-node');
        $macvlanPool = $this->createIpPool($host, 'macvlan');

        $vm = VirtualMachine::factory()->create([
            'user_id' => $this->user->id,
            'host_id' => $host->id,
            'instance_type' => 'container',
            'status' => VmRunning::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'net_download_mbps' => null,
            'net_upload_mbps' => null,
        ]);

        IpAllocation::factory()->create([
            'pool_id' => $macvlanPool->id,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->user->id,
            'status' => IpAllocationStatus::Allocated,
        ]);

        ['version' => $targetVersion] = $this->createPublishedPlan([
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'instance_type' => 'container',
            'net_download_mbps' => 500,
            'net_upload_mbps' => 250,
        ]);

        $result = app(VpsPlanChangeValidator::class)->validate($vm, $targetVersion);

        $this->assertFalse($result['can_submit']);
        $codes = collect($result['blocking_reasons'])->pluck('code')->all();
        $this->assertContains('NETWORK_LIMIT_NOT_SUPPORTED_MODE', $codes);
    }

    public function test_vps_plan_publish_guard_rejects_limited_plan_when_only_macvlan_pool_exists(): void
    {
        $host = $this->createActiveHost('publish-guard-node');
        $this->createIpPool($host, 'macvlan');

        $versionService = app(VpsPlanVersionService::class);
        $plan = VpsPlan::factory()->create(['status' => PlanDraft::class]);
        $versionService->upsertDraft($plan, [
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'instance_type' => 'virtual-machine',
            'net_download_mbps' => 500,
            'net_upload_mbps' => 250,
        ], $this->admin);

        try {
            $versionService->publishDraft($plan, $this->admin);
            $this->fail('Expected ValidationException when publishing bandwidth-limited plan with only macvlan pool.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('net_download_mbps', $e->errors());
        }
    }
}
