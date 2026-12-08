<?php

declare(strict_types=1);

use App\Actions\Vm\ProvisionInstanceAction;
use App\DTO\Vm\CreateVmDTO;
use App\Enums\Image\SshServerMode;
use App\Enums\Network\NetworkMode;
use App\Events\Vps\VpsPlanVersionCreated;
use App\Events\Vps\VpsPlanVersionPublished;
use App\Http\Resources\AdminVpsPlanVersionResource;
use App\Http\Resources\HostNodeResource;
use App\Http\Resources\ImageResource;
use App\Http\Resources\ImageTypeProfileResource;
use App\Http\Resources\IpPoolResource;
use App\Http\Resources\VirtualMachineResource;
use App\Http\Resources\VpsPlanCatalogResource;
use App\Http\Resources\VpsPlanChangePreviewResource;
use App\Http\Resources\VpsPlanChangeTargetResource;
use App\Models\AuditLog;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Vps\VpsPlanVersionService;
use App\States\VpsPlan\Published as PlanPublished;
use App\States\VpsPlanVersion\Published as VersionPublished;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function makeCharacterizationAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

function makeCharacterizationAdminRequest(): Request
{
    $admin = makeCharacterizationAdmin();
    $request = Request::create('/');
    $request->setUserResolver(static fn () => $admin);

    return $request;
}

test('characterization: IpPoolResource emits scalar string network_mode in toArray and JSON', function (string $mode): void {
    $host = Host::factory()->create();
    $pool = IpPool::factory()->create([
        'host_id' => $host->id,
        'network_mode' => $mode,
        'parent_interface' => $mode === 'manual' ? '' : 'eth0',
        'gateway' => in_array($mode, ['bridged', 'macvlan'], true) ? '192.0.2.1' : null,
    ]);

    $request = makeCharacterizationAdminRequest();
    $resource = new IpPoolResource($pool);
    $array = $resource->toArray($request);
    $json = $resource->response($request)->getData(true);

    expect($array['network_mode'])->toBe($mode)
        ->and($json['data']['network_mode'])->toBe($mode);
})->with(['routed', 'bridged', 'macvlan', 'manual']);

test('characterization: VirtualMachineResource emits scalar strings for instance_type and network mode', function (): void {
    $host = Host::factory()->create(['capacity_source' => 'discovered']);
    $pool = IpPool::factory()->create(['host_id' => $host->id, 'network_mode' => 'routed']);
    $user = User::factory()->create();
    $image = Image::factory()->create(['os_type' => 'linux']);
    ImageTypeProfile::factory()->create([
        'image_id' => $image->id,
        'instance_type' => 'virtual-machine',
    ]);

    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'os_image' => $image->name,
        'instance_type' => 'virtual-machine',
        'ipv4_address' => '192.0.2.10',
    ]);

    IpAllocation::factory()->create([
        'pool_id' => $pool->id,
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'ip_string' => '192.0.2.10',
    ]);

    $vm->load(['ipv4Allocation.pool', 'primaryAllocation.pool', 'image.profiles', 'host', 'user']);

    $request = makeCharacterizationAdminRequest();
    $array = (new VirtualMachineResource($vm))->toArray($request);

    expect($array['instance_type'])->toBe('virtual-machine')
        ->and($array['network_limits']['applicable'])->toBeTrue()
        ->and($array['network']['settings']['mode'])->toBe('routed')
        ->and($array['network']['settings_by_family']->{'4'}['mode'])->toBe('routed');
});

test('characterization: HostNodeResource emits scalar string capacity_source', function (string $source): void {
    $host = Host::factory()->create(['capacity_source' => $source]);
    $request = makeCharacterizationAdminRequest();
    $array = (new HostNodeResource($host))->toArray($request);

    expect($array['capacity_source'])->toBe($source)
        ->and($array['capacity']['source'])->toBe($source);
})->with(['manual', 'discovered', 'unknown']);

test('characterization: ImageResource and ImageTypeProfileResource emit scalar strings for os_type and instance_type', function (): void {
    $image = Image::factory()->create(['os_type' => 'linux']);
    $profile = ImageTypeProfile::factory()->create([
        'image_id' => $image->id,
        'instance_type' => 'container',
    ]);
    $image->load('profiles');

    $request = makeCharacterizationAdminRequest();
    $imageArray = (new ImageResource($image))->toArray($request);
    $profileArray = (new ImageTypeProfileResource($profile))->toArray($request);

    expect($imageArray['os_type'])->toBe('linux')
        ->and($imageArray['usable_types'])->toBe(['container'])
        ->and($profileArray['instance_type'])->toBe('container');
});

test('characterization: VPS plan resources emit scalar string instance_type', function (): void {
    $plan = VpsPlan::factory()->create(['status' => PlanPublished::class]);
    $version = VpsPlanVersion::factory()->create([
        'vps_plan_id' => $plan->id,
        'version' => 1,
        'status' => VersionPublished::class,
        'instance_type' => 'container',
    ]);
    $plan->forceFill(['current_version_id' => $version->id])->save();
    $plan->load('currentVersion');

    $vm = VirtualMachine::factory()->create(['instance_type' => 'container', 'vps_plan_version_id' => $version->id]);
    $request = makeCharacterizationAdminRequest();

    $catalogArray = (new VpsPlanCatalogResource($plan))->toArray($request);
    $adminVersionArray = (new AdminVpsPlanVersionResource($version))->toArray($request);
    $targetArray = (new VpsPlanChangeTargetResource($plan))->toArray($request);
    $vm->setAttribute('plan_change_target_version', $version);
    $vm->setAttribute('plan_change_validation', ['can_submit' => true, 'requires_shutdown' => false, 'changes' => [], 'warnings' => [], 'blocking_reasons' => []]);
    $previewArray = (new VpsPlanChangePreviewResource($vm))->toArray($request);

    expect($catalogArray['current_version']['instance_type'])->toBe('container')
        ->and($adminVersionArray['instance_type'])->toBe('container')
        ->and($targetArray['current_version']['instance_type'])->toBe('container')
        ->and($previewArray['from']['instance_type'])->toBe('container')
        ->and($previewArray['to']['instance_type'])->toBe('container');
});

test('characterization: Auditable diff and VmCreateRequested audit log record scalar strings', function (): void {
    Queue::fake();

    $host = Host::factory()->create([
        'capacity_source' => 'unknown',
        'is_active' => true,
        'total_cpu_cores' => 16,
        'total_ram_mb' => 32768,
        'total_storage_gb' => 500,
    ]);
    $host->update(['capacity_source' => 'manual']);

    $pool = IpPool::factory()->create(['host_id' => $host->id, 'network_mode' => 'routed']);
    $pool->update(['network_mode' => 'manual']);

    $hostAudit = AuditLog::where('action', 'host.updated')->latest('id')->first();
    $poolAudit = AuditLog::where('action', 'ip_pool.updated')->latest('id')->first();

    expect($hostAudit?->context['diff']['capacity_source'] ?? null)->toBe(['old' => 'unknown', 'new' => 'manual'])
        ->and($poolAudit?->context['diff']['network_mode'] ?? null)->toBe(['old' => 'routed', 'new' => 'manual']);

    $routedPool = IpPool::factory()->create(['host_id' => $host->id, 'network_mode' => 'routed', 'active' => true]);
    $image = Image::factory()->create(['os_type' => 'linux', 'enabled' => true]);
    ImageTypeProfile::factory()->create([
        'image_id' => $image->id,
        'instance_type' => 'container',
        'has_cloud_init' => true,
        'ssh_server' => SshServerMode::Present,
    ]);
    $host->images()->syncWithoutDetaching([$image->id]);

    $user = User::factory()->create();
    app(ProvisionInstanceAction::class)->handle($user, CreateVmDTO::fromArray([
        'name' => 'char-vm-01',
        'cpu_cores' => 1,
        'ram_mb' => 512,
        'disk_gb' => 10,
        'os_image' => $image->name,
        'instance_type' => 'container',
        'host_id' => $host->id,
    ]))->instance;

    $vmAudit = AuditLog::where('action', 'vm.create.requested')->latest('id')->first();
    expect($vmAudit?->context['spec']['instance_type'] ?? null)->toBe('container');
    expect($routedPool->network_mode)->toBe(NetworkMode::Routed);
});

test('characterization: VpsPlanVersionCreated and VpsPlanVersionPublished payloads emit scalar string instance_type', function (): void {
    Event::fake([VpsPlanVersionCreated::class, VpsPlanVersionPublished::class]);

    $actor = makeCharacterizationAdmin();
    $host = Host::factory()->create(['capacity_source' => 'discovered', 'is_active' => true]);
    IpPool::factory()->create(['host_id' => $host->id, 'active' => true, 'network_mode' => 'routed']);
    $plan = VpsPlan::factory()->create();

    $versionService = app(VpsPlanVersionService::class);
    $versionService->upsertDraft($plan, [
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'instance_type' => 'virtual-machine',
        'net_download_mbps' => null,
        'net_upload_mbps' => null,
    ], $actor);

    $versionService->publishDraft($plan, $actor);

    Event::assertDispatched(VpsPlanVersionCreated::class, static fn (VpsPlanVersionCreated $event): bool => $event->getPayload()['instance_type'] === 'virtual-machine');
    Event::assertDispatched(VpsPlanVersionPublished::class, static fn (VpsPlanVersionPublished $event): bool => $event->getPayload()['instance_type'] === 'virtual-machine');
});
