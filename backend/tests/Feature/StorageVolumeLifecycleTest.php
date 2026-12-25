<?php

declare(strict_types=1);

use App\Actions\Storage\AttachStorageVolumeAction;
use App\Actions\Storage\CreateStorageVolumeAction;
use App\Actions\Storage\DeleteStorageVolumeAction;
use App\Actions\Storage\DetachStorageVolumeAction;
use App\Actions\Storage\ResizeStorageVolumeAction;
use App\Audit\AuditLogger;
use App\DTO\Storage\AttachStorageVolumeDTO;
use App\DTO\Storage\CreateStorageVolumeDTO;
use App\DTO\Storage\ResizeStorageVolumeDTO;
use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Enums\Storage\VolumeContentType;
use App\Enums\Vm\InstanceType;
use App\Events\Storage\VolumeAttached;
use App\Events\Storage\VolumeCreated;
use App\Events\Storage\VolumeDeleted;
use App\Events\Storage\VolumeDetached;
use App\Events\Storage\VolumeResized;
use App\Jobs\Storage\AttachStorageVolumeJob;
use App\Jobs\Storage\CreateStorageVolumeJob;
use App\Jobs\Storage\DeleteStorageVolumeJob;
use App\Jobs\Storage\DetachStorageVolumeJob;
use App\Jobs\Storage\ResizeStorageVolumeJob;
use App\Models\Host;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\States\StorageVolume\Available;
use App\States\StorageVolume\Failed;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\Support\Storage\MountPathValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

test('MountPathValidator blocks traversal, control chars, OS denylist, and duplicates', function (): void {
    expect(MountPathValidator::validate('/mnt/data/'))->toBe('/mnt/data');
    expect(MountPathValidator::validate('/mnt//data'))->toBe('/mnt/data');

    foreach (['', 'relative', '/mnt/../etc', '/./etc', '/mnt/./data', "/mnt/bad\0path", '/', '//etc', '///var/run/x', '/etc', '/etc/cron.d', '/usr/local', '/var/run/app'] as $bad) {
        expect(fn () => MountPathValidator::validate($bad))->toThrow(ValidationException::class);
    }

    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create(['host_id' => $host->id]);
    $vol = StorageVolume::factory()->filesystem()->create(['user_id' => $vm->user_id, 'host_id' => $host->id]);
    StorageVolumeAttachment::create([
        'storage_volume_id' => $vol->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-'.$vol->id,
        'mount_path' => '/mnt/shared',
        'status' => StorageVolumeAttachmentStatus::Attached,
    ]);

    expect(fn () => MountPathValidator::validate('/mnt/shared', $vm->id))->toThrow(ValidationException::class);
});

test('Flow B standalone create reserves quota, runs job, and dispatches VolumeCreated', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    UserQuota::factory()->create(['user_id' => $user->id, 'max_volumes' => 2, 'max_volume_storage_gb' => 100]);
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);

    $volume = (new CreateStorageVolumeAction)->handle(new CreateStorageVolumeDTO(
        userId: $user->id,
        label: 'data-disk',
        contentType: VolumeContentType::Block,
        sizeGb: 20,
        hostId: $host->id,
    ));

    Queue::assertPushed(CreateStorageVolumeJob::class);

    Event::fake([VolumeCreated::class]);
    $job = new CreateStorageVolumeJob($volume->id);
    $job->handle(app(HypervisorManager::class), app(AuditLogger::class));

    $volume->refresh();
    expect($volume->status)->toBeInstanceOf(Available::class);
    Event::assertDispatched(VolumeCreated::class);
});

test('block attach is rejected on containers', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $container = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'instance_type' => InstanceType::Container,
        'status' => Running::$name,
    ]);
    $volume = StorageVolume::factory()->available()->block()->create(['user_id' => $user->id, 'host_id' => $host->id]);

    expect(fn () => (new AttachStorageVolumeAction)->handle($volume, new AttachStorageVolumeDTO($container->id)))
        ->toThrow(ValidationException::class);
});

test('attached block resize requires stopped VM (D11)', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    UserQuota::factory()->create(['user_id' => $user->id, 'max_volumes' => 5, 'max_volume_storage_gb' => 200]);
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'instance_type' => InstanceType::VirtualMachine,
        'status' => Running::$name,
    ]);
    $volume = StorageVolume::factory()->available()->block()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'size_gb' => 20,
    ]);
    StorageVolumeAttachment::create([
        'storage_volume_id' => $volume->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-'.$volume->id,
        'status' => StorageVolumeAttachmentStatus::Attached,
    ]);

    expect(fn () => (new ResizeStorageVolumeAction)->handle($volume, new ResizeStorageVolumeDTO(40)))
        ->toThrow(HttpException::class);

    $vm->forceFill(['status' => Stopped::$name])->save();
    $resized = (new ResizeStorageVolumeAction)->handle($volume->refresh(), new ResizeStorageVolumeDTO(40));
    Queue::assertPushed(ResizeStorageVolumeJob::class);

    Event::fake([VolumeResized::class]);
    (new ResizeStorageVolumeJob($resized->id, 40, 20))->handle(app(HypervisorManager::class), app(AuditLogger::class));
    expect($resized->refresh()->size_gb)->toBe(40);
    Event::assertDispatched(VolumeResized::class);
});

test('delete is rejected with 409 while attached and succeeds after detach', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create(['user_id' => $user->id, 'host_id' => $host->id, 'status' => Running::$name]);
    $volume = StorageVolume::factory()->available()->create(['user_id' => $user->id, 'host_id' => $host->id]);
    $attachment = StorageVolumeAttachment::create([
        'storage_volume_id' => $volume->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-'.$volume->id,
        'status' => StorageVolumeAttachmentStatus::Attached,
    ]);

    expect(fn () => (new DeleteStorageVolumeAction)->handle($volume))->toThrow(HttpException::class);

    (new DetachStorageVolumeAction)->handle($volume);
    Queue::assertPushed(DetachStorageVolumeJob::class);

    Event::fake([VolumeDetached::class, VolumeDeleted::class]);
    (new DetachStorageVolumeJob($attachment->id))->handle(app(HypervisorManager::class), app(AuditLogger::class));
    expect($volume->refresh()->attachment)->toBeNull();
    Event::assertDispatched(VolumeDetached::class);

    (new DeleteStorageVolumeAction)->handle($volume);
    Queue::assertPushed(DeleteStorageVolumeJob::class);
    (new DeleteStorageVolumeJob($volume->id))->handle(app(HypervisorManager::class), app(AuditLogger::class));
    expect(StorageVolume::find($volume->id))->toBeNull();
    Event::assertDispatched(VolumeDeleted::class);
});

test('filesystem hotplug failure translates virtiofs/9p error to actionable EN message', function (): void {
    $user = User::factory()->create();
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create(['user_id' => $user->id, 'host_id' => $host->id, 'status' => Running::$name]);
    $volume = StorageVolume::factory()->available()->filesystem()->create(['user_id' => $user->id, 'host_id' => $host->id]);
    $attachment = StorageVolumeAttachment::create([
        'storage_volume_id' => $volume->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-'.$volume->id,
        'mount_path' => '/mnt/data',
        'status' => StorageVolumeAttachmentStatus::Attaching,
    ]);

    $fake = new FakeHypervisorDriver;
    $fake->setActionCallback('attachCustomVolume', static function (): bool {
        throw new RuntimeException('Cannot hotplug 9p disk device without virtiofsd');
    });
    HypervisorManager::fake($fake);

    Event::fake([VolumeAttached::class]);
    (new AttachStorageVolumeJob($attachment->id))->handle(app(HypervisorManager::class), app(AuditLogger::class));
    HypervisorManager::resetFake();

    expect($volume->refresh()->error)->toContain('virtiofsd');
    expect(StorageVolumeAttachment::find($attachment->id))->toBeNull();
    Event::assertNotDispatched(VolumeAttached::class);
});

test('standalone Flow B calls ensureProjectName and persists canonical proj-uuid', function (): void {
    Queue::fake();
    $user = User::factory()->create(['project_name' => null]);
    UserQuota::factory()->create(['user_id' => $user->id, 'max_volumes' => 2, 'max_volume_storage_gb' => 100]);
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);

    $volume = (new CreateStorageVolumeAction)->handle(new CreateStorageVolumeDTO(
        userId: $user->id,
        label: 'standalone-vol',
        contentType: VolumeContentType::Block,
        sizeGb: 10,
        hostId: $host->id,
    ));

    $user->refresh();
    expect($user->project_name)->toStartWith('proj-');
    expect($volume->incus_project)->toBe($user->project_name);
    expect($volume->incus_project)->not->toBe('proj-'.$user->id);
});

test('failed hotplug unwedges volume so user can stop VM and retry attach or delete', function (): void {
    Queue::fake();
    Role::firstOrCreate(['name' => 'customer']);
    $user = User::factory()->create();
    $user->assignRole('customer');
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'instance_type' => InstanceType::VirtualMachine,
        'status' => Running::$name,
    ]);
    $volume = StorageVolume::factory()->available()->filesystem()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
    ]);
    $attachment = StorageVolumeAttachment::create([
        'storage_volume_id' => $volume->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-'.$volume->id,
        'mount_path' => '/mnt/data',
        'status' => StorageVolumeAttachmentStatus::Attaching,
    ]);

    $fake = new FakeHypervisorDriver;
    $fake->setActionCallback('attachCustomVolume', static function (): bool {
        throw new RuntimeException('Cannot hotplug 9p disk device without virtiofsd');
    });
    HypervisorManager::fake($fake);

    (new AttachStorageVolumeJob($attachment->id))->handle(app(HypervisorManager::class), app(AuditLogger::class));
    HypervisorManager::resetFake();

    expect(StorageVolumeAttachment::find($attachment->id))->toBeNull();
    expect($volume->refresh()->error)->toContain('virtiofsd');

    // User stops VM and retries attach via API -> succeeds.
    $vm->forceFill(['status' => Stopped::$name])->save();
    $this->actingAs($user)
        ->postJson('/api/v1/volumes/'.$volume->id.'/attach', [
            'virtual_machine_id' => $vm->id,
            'mount_path' => '/mnt/data',
        ])
        ->assertOk();

    // Detach and verify delete path also works cleanly after failed attach.
    StorageVolumeAttachment::query()->where('storage_volume_id', $volume->id)->delete();
    $this->actingAs($user)
        ->deleteJson('/api/v1/volumes/'.$volume->id)
        ->assertStatus(202);
});

test('resize reserves target size atomically and rolls back previous size on failure', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    UserQuota::factory()->create(['user_id' => $user->id, 'max_volumes' => 5, 'max_volume_storage_gb' => 100]);
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $volume = StorageVolume::factory()->available()->block()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'size_gb' => 20,
    ]);

    $resized = (new ResizeStorageVolumeAction)->handle($volume, new ResizeStorageVolumeDTO(60));
    expect($resized->size_gb)->toBe(60);

    Queue::assertPushed(ResizeStorageVolumeJob::class, static function (ResizeStorageVolumeJob $job) use ($volume): bool {
        return $job->volumeId === $volume->id && $job->targetSizeGb === 60 && $job->previousSizeGb === 20;
    });

    $fake = new FakeHypervisorDriver;
    $fake->shouldFail['resizeCustomVolume'] = true;
    HypervisorManager::fake($fake);

    (new ResizeStorageVolumeJob($resized->id, 60, 20))->handle(app(HypervisorManager::class), app(AuditLogger::class));
    HypervisorManager::resetFake();

    $volume->refresh();
    expect($volume->size_gb)->toBe(20);
    expect($volume->status)->toBeInstanceOf(Available::class);
});

test('confirmed create failure releases resources_held', function (): void {
    $volume = StorageVolume::factory()->creatingState()->create();
    $fake = new FakeHypervisorDriver;
    $fake->shouldFail['createCustomVolume'] = true;
    HypervisorManager::fake($fake);

    (new CreateStorageVolumeJob($volume->id))->handle(app(HypervisorManager::class), app(AuditLogger::class));
    HypervisorManager::resetFake();

    $volume->refresh();
    expect($volume->status)->toBeInstanceOf(Failed::class);
    expect($volume->resources_held)->toBeFalse();
});
