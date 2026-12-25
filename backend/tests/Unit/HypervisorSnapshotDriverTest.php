<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Contracts\BackupTargetInterface;
use App\Exceptions\FingerprintMismatchException;
use App\Jobs\DeleteSnapshotJob;
use App\Models\Host;
use App\Models\PanelCertificate;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\Drivers\IncusDriver;
use App\Services\Hypervisor\Drivers\LxdDriver;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\PanelCertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

final class HypervisorSnapshotDriverTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Host $incusHost;

    private Host $lxdHost;

    private VirtualMachine $vm;

    private PanelCertificate $cert;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'project_name' => 'tenant-snap-proj',
        ]);

        $this->cert = app(PanelCertificateService::class)->generate(365);

        $this->incusHost = Host::create([
            'name' => 'incus-snap-node',
            'endpoint_url' => 'https://incus-snap.local:8443',
            'driver' => 'incus',
            'server_public_key_pin' => 'sha256//'.base64_encode(str_repeat('p', 32)),
            'is_active' => true,
        ]);

        $this->lxdHost = Host::create([
            'name' => 'lxd-snap-node',
            'endpoint_url' => 'https://lxd-snap.local:8443',
            'driver' => 'lxd',
            'server_public_key_pin' => 'sha256//'.base64_encode(str_repeat('p', 32)),
            'is_active' => true,
        ]);

        $this->vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->incusHost->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->incusHost->id),
            'name' => 'vm-snap-01',
            'incus_project' => 'tenant-snap-proj',
            'instance_type' => 'virtual-machine',
            'status' => 'running',
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'images:ubuntu/24.04',
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    public function test_fake_driver_supports_create_list_restore_and_delete_snapshots(): void
    {
        $driver = new FakeHypervisorDriver;

        $this->assertSame([], $driver->listSnapshots($this->vm));

        // Set initial state and marker before taking first snapshot
        $driver->statuses[$this->vm->name] = 'Running';
        $driver->setStateMarker($this->vm, 'clean-v1');

        $this->assertTrue($driver->createSnapshot($this->vm, 'snap-1'));
        // Duplicate snapshot name must fail
        $this->assertFalse($driver->createSnapshot($this->vm, 'snap-1'));

        $driver->statuses[$this->vm->name] = 'Stopped';
        $driver->setStateMarker($this->vm, 'dirty-v2');
        $this->assertTrue($driver->createSnapshot($this->vm, 'snap-2'));

        $snapshots = $driver->listSnapshots($this->vm);
        $this->assertCount(2, $snapshots);

        $this->assertSame('snap-1', $snapshots[0]['name']);
        $this->assertNotEmpty($snapshots[0]['created_at']);
        $this->assertArrayHasKey('size', $snapshots[0]);
        $this->assertNull($snapshots[0]['size']);

        $this->assertSame('snap-2', $snapshots[1]['name']);
        $this->assertNotEmpty($snapshots[1]['created_at']);
        $this->assertArrayHasKey('size', $snapshots[1]);
        $this->assertNull($snapshots[1]['size']);

        // Restoring snap-1 should reset marker and status to snap-1's captured state and record restored snapshot
        $this->assertTrue($driver->restoreSnapshot($this->vm, 'snap-1'));
        $this->assertSame('snap-1', $driver->getRestoredSnapshot($this->vm));
        $this->assertSame('clean-v1', $driver->getStateMarker($this->vm));
        $this->assertSame('Running', $driver->getInstanceStatus($this->vm));
        $this->assertSame('snap-1', $driver->getInstanceState($this->vm)['restored_snapshot'] ?? null);

        // Restoring a non-existent snapshot must fail
        $this->assertFalse($driver->restoreSnapshot($this->vm, 'missing-snap'));

        // Deleting an existing snapshot succeeds and removes it from list
        $this->assertTrue($driver->deleteSnapshot($this->vm, 'snap-1'));
        $remaining = $driver->listSnapshots($this->vm);
        $this->assertCount(1, $remaining);
        $this->assertSame('snap-2', $remaining[0]['name']);

        // Deleting a missing or already-deleted snapshot must fail consistently with real driver
        $this->assertFalse($driver->deleteSnapshot($this->vm, 'snap-1'));
        $this->assertFalse($driver->deleteSnapshot($this->vm, 'never-existed'));
    }

    public function test_fake_driver_isolates_snapshots_between_tenants_with_identical_vm_names(): void
    {
        $driver = new FakeHypervisorDriver;

        $otherUser = User::factory()->create([
            'project_name' => 'tenant-other-proj',
        ]);

        $vmTenantA = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->incusHost->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->incusHost->id),
            'name' => 'shared-vm-name',
            'incus_project' => 'tenant-snap-proj',
            'instance_type' => 'virtual-machine',
            'status' => 'running',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'images:ubuntu/24.04',
        ]);

        $vmTenantB = VirtualMachine::create([
            'user_id' => $otherUser->id,
            'host_id' => $this->incusHost->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->incusHost->id),
            'name' => 'shared-vm-name',
            'incus_project' => 'tenant-other-proj',
            'instance_type' => 'virtual-machine',
            'status' => 'running',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'images:ubuntu/24.04',
        ]);

        $driver->setStateMarker($vmTenantA, 'marker-a-v1');
        $driver->setStateMarker($vmTenantB, 'marker-b-v1');

        $this->assertTrue($driver->createSnapshot($vmTenantA, 'same-snap'));
        $this->assertTrue($driver->createSnapshot($vmTenantB, 'same-snap'));

        $listA = $driver->listSnapshots($vmTenantA);
        $listB = $driver->listSnapshots($vmTenantB);

        $this->assertCount(1, $listA);
        $this->assertCount(1, $listB);

        $driver->setStateMarker($vmTenantA, 'marker-a-v2');
        $driver->setStateMarker($vmTenantB, 'marker-b-v2');

        $this->assertTrue($driver->restoreSnapshot($vmTenantA, 'same-snap'));
        $this->assertSame('marker-a-v1', $driver->getStateMarker($vmTenantA));
        $this->assertSame('marker-b-v2', $driver->getStateMarker($vmTenantB));

        $this->assertTrue($driver->deleteSnapshot($vmTenantA, 'same-snap'));
        $this->assertCount(0, $driver->listSnapshots($vmTenantA));
        $this->assertCount(1, $driver->listSnapshots($vmTenantB));
    }

    public function test_fake_driver_respects_set_fail_action_for_snapshot_operations(): void
    {
        $driver = new FakeHypervisorDriver;

        $driver->setFailAction('createSnapshot', true);
        $this->assertFalse($driver->createSnapshot($this->vm, 'snap-a'));

        $driver->setFailAction('createSnapshot', false);
        $this->assertTrue($driver->createSnapshot($this->vm, 'snap-a'));

        $driver->setFailAction('listSnapshots', true);
        $this->assertSame([], $driver->listSnapshots($this->vm));
        $driver->setFailAction('listSnapshots', false);
        $this->assertCount(1, $driver->listSnapshots($this->vm));

        $driver->setFailAction('restoreSnapshot', true);
        $this->assertFalse($driver->restoreSnapshot($this->vm, 'snap-a'));

        $driver->setFailAction('deleteSnapshot', true);
        $this->assertFalse($driver->deleteSnapshot($this->vm, 'snap-a'));
    }

    public function test_incus_driver_create_snapshot_sends_request_and_waits_for_async_operation(): void
    {
        Http::fake([
            'https://incus-snap.local:8443/1.0/instances/vm-snap-01?project=tenant-snap-proj' => Http::response([], 200),
            'https://incus-snap.local:8443/1.0/instances/vm-snap-01/snapshots?project=tenant-snap-proj' => Http::response([
                'type' => 'async',
                'status' => 'Operation created',
                'status_code' => 100,
                'operation' => '/1.0/operations/op-create-snap-123',
            ], 202),
            'https://incus-snap.local:8443/1.0/operations/op-create-snap-123/wait*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'status_code' => 200,
                'metadata' => [
                    'status' => 'Success',
                    'status_code' => 200,
                ],
            ], 200),
        ]);

        $driver = new IncusDriver($this->incusHost);
        $result = $driver->createSnapshot($this->vm, 'daily-backup');

        $this->assertTrue($result);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }

            /** @var array<string, mixed> $data */
            $data = $request->data();

            return $request->url() === 'https://incus-snap.local:8443/1.0/instances/vm-snap-01/snapshots?project=tenant-snap-proj'
                && ($data['name'] ?? null) === 'daily-backup';
        });

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && str_contains($request->url(), '/1.0/operations/op-create-snap-123/wait')
                && str_contains($request->url(), 'project=tenant-snap-proj');
        });
    }

    public function test_lxd_driver_list_snapshots_normalizes_response_items(): void
    {
        $this->vm->update(['host_id' => $this->lxdHost->id]);

        Http::fake([
            'https://lxd-snap.local:8443/1.0/instances/vm-snap-01/snapshots*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'status_code' => 200,
                'metadata' => [
                    [
                        'name' => 'vm-snap-01/snap-alpha',
                        'created_at' => '2026-11-02T10:00:00Z',
                        'size' => 10485760,
                    ],
                    [
                        'name' => 'snap-beta',
                        'created_at' => '2026-11-02T11:30:00Z',
                        'size' => -1,
                    ],
                    [
                        'name' => 'snap-gamma',
                        'created_at' => '2026-11-02T12:00:00Z',
                    ],
                ],
            ], 200),
        ]);

        $driver = new LxdDriver($this->lxdHost);
        $snapshots = $driver->listSnapshots($this->vm);

        $this->assertSame([
            [
                'name' => 'snap-alpha',
                'created_at' => '2026-11-02T10:00:00Z',
                'size' => 10485760,
            ],
            [
                'name' => 'snap-beta',
                'created_at' => '2026-11-02T11:30:00Z',
                'size' => null,
            ],
            [
                'name' => 'snap-gamma',
                'created_at' => '2026-11-02T12:00:00Z',
                'size' => null,
            ],
        ], $snapshots);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && str_contains($request->url(), '/1.0/instances/vm-snap-01/snapshots')
                && str_contains($request->url(), 'project=tenant-snap-proj')
                && str_contains($request->url(), 'recursion=1');
        });
    }

    public function test_incus_driver_restore_snapshot_sends_put_with_restore_payload_and_waits(): void
    {
        Http::fake([
            'https://incus-snap.local:8443/1.0/instances/vm-snap-01?project=tenant-snap-proj' => Http::response([
                'type' => 'async',
                'status' => 'Operation created',
                'status_code' => 100,
                'operation' => '/1.0/operations/op-restore-456',
            ], 202),
            'https://incus-snap.local:8443/1.0/operations/op-restore-456/wait*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'status_code' => 200,
                'metadata' => [
                    'status' => 'Success',
                ],
            ], 200),
        ]);

        $driver = new IncusDriver($this->incusHost);
        $result = $driver->restoreSnapshot($this->vm, 'snap-alpha');

        $this->assertTrue($result);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'PUT') {
                return false;
            }

            /** @var array<string, mixed> $data */
            $data = $request->data();

            return $request->url() === 'https://incus-snap.local:8443/1.0/instances/vm-snap-01?project=tenant-snap-proj'
                && ($data['restore'] ?? null) === 'snap-alpha';
        });
    }

    public function test_incus_driver_delete_snapshot_succeeds_and_fails_on_missing_snapshot(): void
    {
        Http::fake([
            'https://incus-snap.local:8443/1.0/instances/vm-snap-01/snapshots/snap-exists?project=tenant-snap-proj' => Http::response([
                'type' => 'async',
                'operation' => '/1.0/operations/op-del-789',
            ], 202),
            'https://incus-snap.local:8443/1.0/operations/op-del-789/wait*' => Http::response([
                'type' => 'sync',
                'metadata' => ['status' => 'Success'],
            ], 200),
            'https://incus-snap.local:8443/1.0/instances/vm-snap-01/snapshots/snap-missing?project=tenant-snap-proj' => Http::response([
                'type' => 'error',
                'error' => 'Instance snapshot not found',
                'error_code' => 404,
            ], 404),
            'https://incus-snap.local:8443/1.0/instances/vm-snap-01/snapshots/snap-error?project=tenant-snap-proj' => Http::response([
                'type' => 'error',
                'error' => 'Internal server error',
                'error_code' => 500,
            ], 500),
        ]);

        $driver = new IncusDriver($this->incusHost);

        $this->assertTrue($driver->deleteSnapshot($this->vm, 'snap-exists'));
        $this->assertTrue($driver->deleteSnapshot($this->vm, 'snap-missing'));
        $this->assertFalse($driver->deleteSnapshot($this->vm, 'snap-error'));
    }

    public function test_gateway_delegates_snapshot_methods_and_propagates_hypervisor_fingerprint_mismatch_exception(): void
    {
        $fakeDriver = new FakeHypervisorDriver;
        HypervisorManager::fake($fakeDriver);

        $gateway = app(HypervisorGateway::class);

        $this->assertTrue($gateway->createSnapshot($this->vm, 'gw-snap'));
        $list = $gateway->listSnapshots($this->vm);
        $this->assertCount(1, $list);
        $this->assertSame('gw-snap', $list[0]['name']);

        $this->assertTrue($gateway->restoreSnapshot($this->vm, 'gw-snap'));
        $this->assertSame('gw-snap', $fakeDriver->getRestoredSnapshot($this->vm));

        $this->assertTrue($gateway->deleteSnapshot($this->vm, 'gw-snap'));
        $this->assertFalse($gateway->deleteSnapshot($this->vm, 'gw-snap'));

        // Now test real driver with fingerprint mismatch mapped to App\Exceptions\FingerprintMismatchException
        HypervisorManager::resetFake();

        $this->incusHost->update([
            'server_fingerprint' => str_repeat('a', 64),
            'server_public_key_pin' => 'sha256//'.base64_encode(str_repeat('a', 32)),
        ]);

        $mockGateway = Mockery::mock(HypervisorGateway::class);
        $mockGateway->shouldReceive('client')
            ->once()
            ->andThrow(new FingerprintMismatchException('', '', 'Pin mismatch'));

        $driver = new IncusDriver($this->incusHost, gateway: $mockGateway);

        $this->expectException(FingerprintMismatchException::class);
        $driver->createSnapshot($this->vm, 'should-fail-pinning');
    }

    public function test_delete_snapshot_job_safely_removes_failed_snapshot_record_even_if_backup_target_fails(): void
    {
        $snapshot = VmSnapshot::create([
            'virtual_machine_id' => $this->vm->id,
            'user_id' => $this->user->id,
            'name' => 'failed-snap-target-failure',
            'source' => VmSnapshot::SOURCE_MANUAL,
            'status' => VmSnapshot::STATUS_FAILED,
            'error' => 'Creation failed earlier',
        ]);

        $mockTarget = Mockery::mock(BackupTargetInterface::class);
        $mockTarget->shouldReceive('delete')
            ->once()
            ->with(Mockery::type(VirtualMachine::class), 'failed-snap-target-failure')
            ->andReturn(false);

        (new DeleteSnapshotJob($snapshot))->handle($mockTarget);

        $this->assertDatabaseMissing('vm_snapshots', ['id' => $snapshot->id]);
    }

    public function test_delete_snapshot_job_safely_removes_failed_snapshot_record_even_if_backup_target_throws(): void
    {
        $snapshot = VmSnapshot::create([
            'virtual_machine_id' => $this->vm->id,
            'user_id' => $this->user->id,
            'name' => 'failed-snap-target-throw',
            'source' => VmSnapshot::SOURCE_MANUAL,
            'status' => VmSnapshot::STATUS_FAILED,
            'error' => 'Creation failed earlier',
        ]);

        $mockTarget = Mockery::mock(BackupTargetInterface::class);
        $mockTarget->shouldReceive('delete')
            ->once()
            ->with(Mockery::type(VirtualMachine::class), 'failed-snap-target-throw')
            ->andThrow(new \RuntimeException('Hypervisor unreachable'));

        (new DeleteSnapshotJob($snapshot))->handle($mockTarget);

        $this->assertDatabaseMissing('vm_snapshots', ['id' => $snapshot->id]);
    }
}
