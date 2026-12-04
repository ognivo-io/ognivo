<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\AuditAction;
use App\Models\SshKey;
use App\Models\User;
use App\Models\VirtualMachine;
use App\States\User\Suspended as UserSuspended;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class SshKeyApiTest extends TestCase
{
    use RefreshDatabase;

    private const string ED25519_BLOB = 'AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

    private const string ED25519_KEY = 'ssh-ed25519 '.self::ED25519_BLOB.' deploy@ognivo.test';

    private const string ED25519_FINGERPRINT = 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU';

    private SecretLeakHarness $harness;

    protected function setUp(): void
    {
        parent::setUp();

        $this->harness = SecretLeakHarness::capture();

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();

        parent::tearDown();
    }

    public function test_unauthenticated_and_inactive_requests_are_rejected(): void
    {
        $existingKey = SshKey::factory()->create();

        $this->getJson('/api/v1/ssh-keys')->assertStatus(401);
        $this->postJson('/api/v1/ssh-keys', [
            'name' => 'my-key',
            'public_key' => self::ED25519_KEY,
        ])->assertStatus(401);
        $this->deleteJson("/api/v1/ssh-keys/{$existingKey->id}")->assertStatus(401);

        $suspended = User::factory()->create([
            'status' => UserSuspended::class,
        ]);
        $suspended->assignRole('customer');

        $this->actingAs($suspended)->getJson('/api/v1/ssh-keys')->assertStatus(403);
        $this->actingAs($suspended)->postJson('/api/v1/ssh-keys', [
            'name' => 'suspended-key',
            'public_key' => self::ED25519_KEY,
        ])->assertStatus(403);
    }

    public function test_index_returns_only_authenticated_users_keys(): void
    {
        $userA = $this->makeActiveCustomer();
        $userB = $this->makeActiveCustomer();

        $olderKey = SshKey::factory()->create([
            'user_id' => $userA->id,
            'name' => 'older-key',
        ]);
        $newerKey = SshKey::factory()->create([
            'user_id' => $userA->id,
            'name' => 'newer-key',
        ]);
        SshKey::factory()->create([
            'user_id' => $userB->id,
            'name' => 'other-user-key',
        ]);

        $response = $this->actingAs($userA)->getJson('/api/v1/ssh-keys');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newerKey->id)
            ->assertJsonPath('data.0.name', 'newer-key')
            ->assertJsonPath('data.0.fingerprint', $newerKey->fingerprint)
            ->assertJsonPath('data.0.public_key', $newerKey->public_key)
            ->assertJsonPath('data.1.id', $olderKey->id)
            ->assertJsonPath('data.1.name', 'older-key');

        $this->assertNotNull($response->json('data.0.created_at'));
        $this->assertNotNull($response->json('data.0.updated_at'));
    }

    public function test_store_creates_valid_ed25519_and_rsa_3072_keys_and_enforces_per_user_uniqueness(): void
    {
        $userA = $this->makeActiveCustomer();
        $userB = $this->makeActiveCustomer();

        $edResponse = $this->actingAs($userA)->postJson('/api/v1/ssh-keys', [
            'name' => '  laptop-ed25519  ',
            'public_key' => '  ssh-ed25519   '.self::ED25519_BLOB.'   deploy@ognivo.test  ',
        ]);

        $edResponse->assertStatus(201)
            ->assertJsonPath('ssh_key.name', 'laptop-ed25519')
            ->assertJsonPath('ssh_key.fingerprint', self::ED25519_FINGERPRINT)
            ->assertJsonPath('ssh_key.public_key', self::ED25519_KEY);

        $this->assertDatabaseHas('ssh_keys', [
            'user_id' => $userA->id,
            'name' => 'laptop-ed25519',
            'fingerprint' => self::ED25519_FINGERPRINT,
        ]);

        // Same key / fingerprint for same user (even with different comment and name) -> 422
        $duplicateResponse = $this->actingAs($userA)->postJson('/api/v1/ssh-keys', [
            'name' => 'duplicate-ed25519',
            'public_key' => 'ssh-ed25519 '.self::ED25519_BLOB.' another-comment',
        ]);

        $duplicateResponse->assertStatus(422)
            ->assertJsonValidationErrors(['public_key']);

        // Same fingerprint for a different user -> 201
        $otherUserResponse = $this->actingAs($userB)->postJson('/api/v1/ssh-keys', [
            'name' => 'shared-team-key',
            'public_key' => self::ED25519_KEY,
        ]);

        $otherUserResponse->assertStatus(201)
            ->assertJsonPath('ssh_key.fingerprint', self::ED25519_FINGERPRINT);

        // RSA-3072 key -> 201
        $rsa3072 = $this->generateRsaOpenSshKey(3072, 'rsa-3072@ognivo');
        $rsaResponse = $this->actingAs($userA)->postJson('/api/v1/ssh-keys', [
            'name' => 'workstation-rsa',
            'public_key' => $rsa3072['public_key'],
        ]);

        $rsaResponse->assertStatus(201)
            ->assertJsonPath('ssh_key.name', 'workstation-rsa')
            ->assertJsonPath('ssh_key.fingerprint', $rsa3072['fingerprint']);
    }

    public function test_store_rejects_weak_rsa_private_keys_options_and_embedded_newlines(): void
    {
        $user = $this->makeActiveCustomer();
        $weakRsa = $this->generateRsaOpenSshKey(2048, 'weak@ognivo');
        $privateKeyCanary = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAACmNhbmFyeS1wcml2YXRlLWtleQ==\n-----END OPENSSH PRIVATE KEY-----";

        $invalidKeys = [
            $weakRsa['public_key'],
            $privateKeyCanary,
            'command="id" '.self::ED25519_KEY,
            'no-pty '.self::ED25519_KEY,
            self::ED25519_KEY."\n".self::ED25519_KEY,
            'ssh-ed25519 not-valid-base64!!!',
        ];

        foreach ($invalidKeys as $invalidKey) {
            $this->actingAs($user)
                ->postJson('/api/v1/ssh-keys', [
                    'name' => 'invalid-key',
                    'public_key' => $invalidKey,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['public_key']);
        }

        $this->assertDatabaseCount('ssh_keys', 0);

        $this->harness->assertNoSecretLeaks([
            $privateKeyCanary,
            'b3BlbnNzaC1rZXktdjEAAAAACmNhbmFyeS1wcml2YXRlLWtleQ==',
        ]);
    }

    public function test_destroy_deletes_own_key_cascades_pivot_and_forbids_other_users_even_admins(): void
    {
        $owner = $this->makeActiveCustomer();
        $otherCustomer = $this->makeActiveCustomer();
        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');

        $sshKey = SshKey::factory()->create([
            'user_id' => $owner->id,
            'name' => 'owner-key',
        ]);
        $vm = VirtualMachine::factory()->create([
            'user_id' => $owner->id,
        ]);
        $sshKey->virtualMachines()->attach($vm->id);

        $this->assertSame(1, DB::table('ssh_key_vm')->where('ssh_key_id', $sshKey->id)->count());

        // Another customer cannot delete -> 403
        $this->actingAs($otherCustomer)
            ->deleteJson("/api/v1/ssh-keys/{$sshKey->id}")
            ->assertStatus(403);

        // Even an admin cannot delete another tenant's key -> 403
        $this->actingAs($admin)
            ->deleteJson("/api/v1/ssh-keys/{$sshKey->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('ssh_keys', ['id' => $sshKey->id]);

        // Owner can delete -> 200 and cascades ssh_key_vm
        $this->actingAs($owner)
            ->deleteJson("/api/v1/ssh-keys/{$sshKey->id}")
            ->assertOk();

        $this->assertDatabaseMissing('ssh_keys', ['id' => $sshKey->id]);
        $this->assertSame(0, DB::table('ssh_key_vm')->where('ssh_key_id', $sshKey->id)->count());
    }

    public function test_audit_logs_and_secret_leak_harness_never_contain_public_key_bodies(): void
    {
        $user = $this->makeActiveCustomer();
        $dynamicKey = $this->generateEd25519OpenSshKey('canary-comment@ognivo.local');

        $createResponse = $this->actingAs($user)->postJson('/api/v1/ssh-keys', [
            'name' => 'audited-ed25519',
            'public_key' => $dynamicKey['public_key'],
        ]);

        $createResponse->assertStatus(201);
        $sshKeyId = (int) $createResponse->json('ssh_key.id');

        $this->actingAs($user)
            ->deleteJson("/api/v1/ssh-keys/{$sshKeyId}")
            ->assertOk();

        $createdAudit = DB::table('audit_logs')
            ->where('action', AuditAction::SshKeyCreated->value)
            ->first();
        $deletedAudit = DB::table('audit_logs')
            ->where('action', AuditAction::SshKeyDeleted->value)
            ->first();

        $this->assertNotNull($createdAudit);
        $this->assertNotNull($deletedAudit);

        foreach ([$createdAudit, $deletedAudit] as $row) {
            $this->assertSame('tenant', $row->visibility);
            $this->assertSame($user->id, (int) $row->tenant_user_id);
            $this->assertSame('success', $row->outcome);
            $this->assertSame((string) $sshKeyId, (string) $row->subject_id);

            /** @var array<string, mixed> $context */
            $context = json_decode((string) $row->context, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($sshKeyId, $context['ssh_key_id']);
            $this->assertSame('audited-ed25519', $context['name']);
            $this->assertSame($dynamicKey['fingerprint'], $context['fingerprint']);
            $this->assertArrayNotHasKey('public_key', $context);
        }

        $this->harness->assertNoSecretLeaks([
            $dynamicKey['public_key'],
            $dynamicKey['blob'],
        ]);
    }

    private function makeActiveCustomer(): User
    {
        $user = User::factory()->create([
            'status' => 'active',
        ]);
        $user->assignRole('customer');

        return $user;
    }

    /**
     * @return array{public_key: string, blob: string, fingerprint: string}
     */
    private function generateEd25519OpenSshKey(string $comment): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $publicKeyBytes = sodium_crypto_sign_publickey($keypair);
        $wire = $this->packWireString('ssh-ed25519').$this->packWireString($publicKeyBytes);
        $blob = base64_encode($wire);

        return [
            'public_key' => "ssh-ed25519 {$blob} {$comment}",
            'blob' => $blob,
            'fingerprint' => 'SHA256:'.rtrim(base64_encode(hash('sha256', $wire, true)), '='),
        ];
    }

    /**
     * @return array{public_key: string, fingerprint: string}
     */
    private function generateRsaOpenSshKey(int $bits, string $comment): array
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => $bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($resource);

        $details = openssl_pkey_get_details($resource);
        $this->assertIsArray($details);
        $this->assertArrayHasKey('rsa', $details);

        $exponent = $this->encodeMpint($details['rsa']['e']);
        $modulus = $this->encodeMpint($details['rsa']['n']);

        $wire = $this->packWireString('ssh-rsa')
            .$this->packWireString($exponent)
            .$this->packWireString($modulus);
        $blob = base64_encode($wire);

        return [
            'public_key' => "ssh-rsa {$blob} {$comment}",
            'fingerprint' => 'SHA256:'.rtrim(base64_encode(hash('sha256', $wire, true)), '='),
        ];
    }

    private function encodeMpint(string $unsignedBytes): string
    {
        $trimmed = ltrim($unsignedBytes, "\x00");
        if ($trimmed === '') {
            return '';
        }

        if (ord($trimmed[0]) >= 0x80) {
            return "\x00".$trimmed;
        }

        return $trimmed;
    }

    private function packWireString(string $data): string
    {
        return pack('N', strlen($data)).$data;
    }
}
