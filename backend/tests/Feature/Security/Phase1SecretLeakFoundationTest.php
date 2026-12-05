<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Jobs\ProvisionVmJob;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Failed;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class Phase1SecretLeakFoundationTest extends TestCase
{
    use RefreshDatabase;

    private const string CANARY_PASSWORD = 'CanaryPlainPass!9xQ#4mZ2_vR8';

    private const string CANARY_HASH = '$6$rounds=5000$canarysalt123456$CanaryDigestValue9876543210abcdefghij';

    private SecretLeakHarness $harness;

    private User $user;

    private Host $host;

    private Image $image;

    private VpsPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->harness = SecretLeakHarness::capture();

        config(['app.allow_fake_driver' => true]);
        HypervisorManager::fake(new FakeHypervisorDriver);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->user = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-phase1-leak-test',
        ]);
        $this->user->assignRole('customer');

        UserQuota::create([
            'user_id' => $this->user->id,
            'max_vms' => 5,
            'max_cpu_cores' => 8,
            'max_ram_mb' => 16384,
            'max_storage_gb' => 200,
            'max_ips' => 5,
        ]);

        $this->host = Host::create([
            'name' => 'phase1-fake-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
            'total_storage_gb' => 1000,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
            'auto_attach_images' => false,
        ]);

        $this->image = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ],
        );
        $this->image->hosts()->syncWithoutDetaching([$this->host->id]);

        IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'phase1-v4-pool',
            'ip_version' => 4,
            'cidr' => '203.0.113.0/28',
            'first_usable' => '203.0.113.2',
            'last_usable' => '203.0.113.14',
            'gateway' => '203.0.113.1',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
            'is_public' => true,
        ]);

        /** @var VpsPlan $plan */
        $plan = VpsPlan::factory()->published()->create();

        /** @var VpsPlanVersion $version */
        $version = VpsPlanVersion::factory()->published()->create([
            'vps_plan_id' => $plan->id,
            'version' => 1,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'instance_type' => 'virtual-machine',
            'net_download_mbps' => null,
            'net_upload_mbps' => null,
        ]);

        $plan->forceFill(['current_version_id' => $version->id])->save();
        $this->plan = $plan->fresh() ?? $plan;
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        $this->harness->cleanup();

        parent::tearDown();
    }

    public function test_vm_creation_idempotent_replay_and_provisioning_job_leak_no_secrets(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $otherPassword = 'AnotherSecret!123';

        $basePayload = [
            'name' => 'phase1-canary-vm',
            'vps_plan_id' => $this->plan->id,
            'os_image' => $this->image->name,
            'host_id' => $this->host->id,
        ];

        $firstResponse = $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', 'phase1-leak-create-001')
            ->postJson('/api/v1/vms', array_merge($basePayload, [
                'password' => self::CANARY_PASSWORD,
                'password_confirmation' => self::CANARY_PASSWORD,
            ]));

        $firstResponse->assertStatus(202);
        $firstResponse->assertHeaderMissing('X-Idempotent-Replay');

        $replayResponse = $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', 'phase1-leak-create-001')
            ->postJson('/api/v1/vms', array_merge($basePayload, [
                'password' => self::CANARY_PASSWORD,
                'password_confirmation' => self::CANARY_PASSWORD,
            ]));

        $replayResponse->assertStatus(202);
        $replayResponse->assertHeader('X-Idempotent-Replay', 'true');

        $conflictResponse = $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', 'phase1-leak-create-001')
            ->postJson('/api/v1/vms', array_merge($basePayload, [
                'password' => $otherPassword,
                'password_confirmation' => $otherPassword,
            ]));

        $conflictResponse->assertStatus(422);

        $vmId = (int) $firstResponse->json('virtual_machine.id');
        $this->assertGreaterThan(0, $vmId);

        Queue::assertPushed(ProvisionVmJob::class, static function (ProvisionVmJob $job) use ($vmId): bool {
            return $job->vmId === $vmId;
        });

        $job = new ProvisionVmJob($vmId);
        $job->handle(app(HypervisorManager::class));

        $vm = VirtualMachine::query()->findOrFail($vmId);
        $this->assertTrue($vm->status->equals(Running::class));

        $this->harness->assertNoSecretLeaks([
            self::CANARY_PASSWORD,
            $otherPassword,
            self::CANARY_HASH,
        ]);
    }

    public function test_redacted_generated_password_one_time_reveal_and_replay_leak_no_secrets(): void
    {
        Route::middleware(['auth:sanctum', 'idempotency:redact=generated_password'])
            ->post('/_test/phase1-one-time-reveal', static function () {
                return response()->json([
                    'virtual_machine' => ['id' => 1],
                    'generated_password' => self::CANARY_PASSWORD,
                ], 202)->header('Cache-Control', 'no-store');
            });

        $first = $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', 'phase1-reveal-001')
            ->postJson('/_test/phase1-one-time-reveal', ['name' => 'reveal-vm']);

        $first->assertStatus(202);
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));
        $this->assertSame(self::CANARY_PASSWORD, $first->json('generated_password'));

        $replay = $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', 'phase1-reveal-001')
            ->postJson('/_test/phase1-one-time-reveal', ['name' => 'reveal-vm']);

        $replay->assertStatus(202);
        $replay->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertNull($replay->json('generated_password'));
        $this->assertTrue((bool) $replay->json('password_already_revealed'));

        $this->harness->assertNoSecretLeaks([self::CANARY_PASSWORD]);
    }

    public function test_validation_failure_and_permanent_job_failure_leak_no_secrets(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $invalidResponse = $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', 'phase1-leak-422')
            ->postJson('/api/v1/vms', [
                'name' => '',
                'vps_plan_id' => $this->plan->id,
                'os_image' => $this->image->name,
                'password' => self::CANARY_PASSWORD,
                'password_confirmation' => self::CANARY_PASSWORD,
            ]);

        $invalidResponse->assertStatus(422);

        $validResponse = $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', 'phase1-leak-fail-vm')
            ->postJson('/api/v1/vms', [
                'name' => 'phase1-fail-vm',
                'vps_plan_id' => $this->plan->id,
                'os_image' => $this->image->name,
                'host_id' => $this->host->id,
                'password' => self::CANARY_PASSWORD,
                'password_confirmation' => self::CANARY_PASSWORD,
            ]);

        $validResponse->assertStatus(202);
        $vmId = (int) $validResponse->json('virtual_machine.id');

        $job = new ProvisionVmJob($vmId);
        $serializedJob = serialize($job);
        $this->assertStringNotContainsString(self::CANARY_PASSWORD, $serializedJob);
        $this->assertStringNotContainsString(self::CANARY_HASH, $serializedJob);

        $job->failed(new RuntimeException(sprintf(
            'Driver exploded with %s and %s',
            self::CANARY_PASSWORD,
            self::CANARY_HASH,
        )));

        $vm = VirtualMachine::query()->findOrFail($vmId);
        $this->assertTrue($vm->status->equals(Failed::class));
        $metadataJson = (string) json_encode($vm->metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::CANARY_PASSWORD, $metadataJson);
        $this->assertStringNotContainsString(self::CANARY_HASH, $metadataJson);

        $this->assertDatabaseCount('failed_jobs', 0);

        $this->harness->assertNoSecretLeaks([
            self::CANARY_PASSWORD,
            self::CANARY_HASH,
        ]);
    }
}
