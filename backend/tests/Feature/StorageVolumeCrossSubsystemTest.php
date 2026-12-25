<?php

declare(strict_types=1);

use App\Contracts\BackupTargetInterface;
use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Jobs\DeleteUserWorkloadsJob;
use App\Jobs\RestoreSnapshotJob;
use App\Models\Host;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\HostNodeService;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\VmLifecycleService;
use App\States\Snapshot\Restoring;
use App\States\Vm\Deleted;
use App\States\Vm\Running;
use App\ValueObjects\Hypervisor\AttachedDeviceInfo;
use App\ValueObjects\Hypervisor\InstanceStorageLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

test('deleting a VM detaches custom volumes without deleting volume data', function (): void {
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create(['host_id' => $host->id, 'status' => Running::$name]);
    $volume = StorageVolume::factory()->available()->create(['user_id' => $vm->user_id, 'host_id' => $host->id]);
    StorageVolumeAttachment::create([
        'storage_volume_id' => $volume->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-'.$volume->id,
        'status' => StorageVolumeAttachmentStatus::Attached,
    ]);

    HypervisorManager::fake(new FakeHypervisorDriver);
    app(VmLifecycleService::class)->delete($vm, force: true);
    HypervisorManager::resetFake();

    expect($vm->refresh()->status)->toBeInstanceOf(Deleted::class);
    expect(StorageVolume::find($volume->id))->not->toBeNull();
    expect($volume->refresh()->attachment)->toBeNull();
});

test('host deletion rejects 409 while custom storage volumes exist', function (): void {
    $host = Host::factory()->create();
    StorageVolume::factory()->available()->create(['host_id' => $host->id]);

    expect(fn () => app(HostNodeService::class)->delete($host))->toThrow(HttpException::class);
});

test('DeleteUserWorkloadsJob deletes custom volumes before deleting project', function (): void {
    $user = User::factory()->create(['project_name' => 'proj-test-vol']);
    UserQuota::factory()->create(['user_id' => $user->id]);
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $volume = StorageVolume::factory()->available()->create(['user_id' => $user->id, 'host_id' => $host->id, 'incus_project' => 'proj-test-vol']);

    $fake = new FakeHypervisorDriver;
    HypervisorManager::fake($fake);

    (new DeleteUserWorkloadsJob($user))->handle(
        app(VmLifecycleService::class),
        app(HypervisorManager::class),
    );
    HypervisorManager::resetFake();

    expect($fake->deletedVolumes)->toContain($volume->incus_name);
    expect(StorageVolume::find($volume->id))->toBeNull();
});

test('RestoreSnapshotJob reconciles attached storage devices post-restore', function (): void {
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create(['host_id' => $host->id, 'status' => Running::$name]);
    $volume = StorageVolume::factory()->available()->create(['user_id' => $vm->user_id, 'host_id' => $host->id]);
    StorageVolumeAttachment::create([
        'storage_volume_id' => $volume->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-'.$volume->id,
        'status' => StorageVolumeAttachmentStatus::Attached,
    ]);

    $snapshot = VmSnapshot::create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $vm->user_id,
        'name' => 'snap-restore-test',
        'status' => Restoring::$name,
    ]);

    $fake = new FakeHypervisorDriver;
    $reconciled = false;
    $fake->setActionCallback('reconcileInstanceStorageDevices', static function () use (&$reconciled): bool {
        $reconciled = true;

        return true;
    });
    HypervisorManager::fake($fake);

    $backupTarget = new class implements BackupTargetInterface
    {
        public function create(VirtualMachine $vm, string $name): bool
        {
            return true;
        }

        public function restore(VirtualMachine $vm, string $name): bool
        {
            return true;
        }

        public function delete(VirtualMachine $vm, string $name): bool
        {
            return true;
        }

        public function list(VirtualMachine $vm): array
        {
            return [];
        }
    };

    (new RestoreSnapshotJob($snapshot))->handle($backupTarget);
    HypervisorManager::resetFake();

    expect($reconciled)->toBeTrue();
});

test('RestoreSnapshotJob aborts before restore when live volume was deleted or reassigned', function (): void {
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create(['host_id' => $host->id, 'status' => Running::$name]);
    $otherVm = VirtualMachine::factory()->create(['user_id' => $vm->user_id, 'host_id' => $host->id, 'status' => Running::$name]);
    $reassigned = StorageVolume::factory()->available()->create([
        'user_id' => $vm->user_id,
        'host_id' => $host->id,
        'incus_project' => $vm->incus_project,
    ]);
    StorageVolumeAttachment::create([
        'storage_volume_id' => $reassigned->id,
        'virtual_machine_id' => $otherVm->id,
        'device_name' => 'vol-'.$reassigned->id,
        'status' => StorageVolumeAttachmentStatus::Attached,
    ]);

    $snapshot = VmSnapshot::create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $vm->user_id,
        'name' => 'snap-conflict-test',
        'status' => Restoring::$name,
    ]);

    $fake = new FakeHypervisorDriver;
    $fake->setActionCallback('getInstanceStorageLayout', static fn (): InstanceStorageLayout => new InstanceStorageLayout(
        rootPool: 'default',
        rootSizeGb: $vm->disk_gb,
        attachedVolumes: [
            new AttachedDeviceInfo(
                deviceName: 'vol-'.$reassigned->id,
                pool: 'default',
                source: $reassigned->incus_name,
            ),
        ],
    ));
    HypervisorManager::fake($fake);

    $restoreCalled = false;
    $backupTarget = new class($restoreCalled) implements BackupTargetInterface
    {
        public function __construct(private bool &$restoreCalled) {}

        public function create(VirtualMachine $vm, string $name): bool
        {
            return true;
        }

        public function restore(VirtualMachine $vm, string $name): bool
        {
            $this->restoreCalled = true;

            return true;
        }

        public function delete(VirtualMachine $vm, string $name): bool
        {
            return true;
        }

        public function list(VirtualMachine $vm): array
        {
            return [];
        }
    };

    try {
        expect(fn () => (new RestoreSnapshotJob($snapshot))->handle($backupTarget))
            ->toThrow(RuntimeException::class);
    } finally {
        HypervisorManager::resetFake();
    }

    expect($restoreCalled)->toBeFalse();
});
