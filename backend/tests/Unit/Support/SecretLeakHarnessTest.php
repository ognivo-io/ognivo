<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\FakeRedis;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class SecretLeakHarnessTest extends TestCase
{
    use RefreshDatabase;

    private SecretLeakHarness $harness;

    protected function setUp(): void
    {
        parent::setUp();

        $this->harness = SecretLeakHarness::capture();
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();

        parent::tearDown();
    }

    public function test_passes_when_no_secrets_are_leaked(): void
    {
        $secret = 'CleanCanarySecret!9876';
        $hash = '$6$rounds=5000$cleansalt123456$CleanCanaryDigestValue123456';

        Log::info('Routine operation without credentials', ['vm_id' => 10, 'status' => 'running']);

        $this->harness->assertNoSecretLeaks([$secret, $hash]);
    }

    public function test_rejects_empty_or_too_short_secrets(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->harness->assertNoSecretLeaks(['abc']);
    }

    public function test_passes_when_sensitive_context_tap_redacts_structured_log_keys(): void
    {
        $secret = 'TappedCanarySecret!1234';
        $hash = '$6$rounds=5000$tappedsalt12345$TappedCanaryDigestValue12345';

        Log::info('safe structured context', [
            'password' => $secret,
            'generated_password' => $secret,
            'hashed_passwd' => $hash,
        ]);

        $this->harness->assertNoSecretLeaks([$secret, $hash]);
    }

    public function test_catches_raw_message_leak_in_captured_monolog_stream(): void
    {
        $secret = 'MonologRawLeakSecret!4321';

        Log::error("Unhandled error with {$secret}");

        $this->expectException(ExpectationFailedException::class);
        $this->harness->assertNoSecretLeaks([$secret]);
    }

    public function test_catches_direct_file_leak_in_storage_logs_directory(): void
    {
        $secret = 'StorageFileLeakSecret!5678';
        $logDir = storage_path('logs');
        if (! is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }

        $leakFile = $logDir.'/test-leak-'.bin2hex(random_bytes(6)).'.log';
        file_put_contents($leakFile, "[2026-12-04 00:00:00] testing.ERROR: Leaked {$secret}\n");

        try {
            $this->expectException(ExpectationFailedException::class);
            $this->harness->assertNoSecretLeaks([$secret]);
        } finally {
            if (is_file($leakFile)) {
                @unlink($leakFile);
            }
        }
    }

    public function test_catches_leak_planted_directly_in_audit_logs_table(): void
    {
        $secret = 'AuditTableLeakSecret!2468';

        DB::table('audit_logs')->insert([
            'occurred_at' => now()->format('Y-m-d H:i:s.u'),
            'actor_type' => 'user',
            'actor_id' => 1,
            'action' => 'vm.create',
            'outcome' => 'success',
            'visibility' => 'admin',
            'context' => json_encode(['metadata' => ['leaked' => $secret]], JSON_THROW_ON_ERROR),
        ]);

        $this->expectException(ExpectationFailedException::class);
        $this->harness->assertNoSecretLeaks([$secret]);
    }

    public function test_catches_base64_encoded_leak_in_failed_jobs_table(): void
    {
        $secret = 'FailedJobLeakSecret!1357';

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'redis',
            'queue' => 'heavy',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ProvisionVmJob'], JSON_THROW_ON_ERROR),
            'exception' => 'RuntimeException: payload='.base64_encode($secret),
            'failed_at' => now(),
        ]);

        $this->expectException(ExpectationFailedException::class);
        $this->harness->assertNoSecretLeaks([$secret]);
    }

    public function test_catches_leak_in_idempotency_keys_response_body(): void
    {
        $secret = 'IdempotencyBodyLeakSecret!9753';

        DB::table('idempotency_keys')->insert([
            'key' => 'unit-leak-key-1',
            'request_hash' => hash('sha256', 'unit-leak'),
            'response_status' => 202,
            'response_headers' => json_encode(['content-type' => ['application/json']], JSON_THROW_ON_ERROR),
            'response_body' => json_encode(['generated_password' => $secret], JSON_THROW_ON_ERROR),
            'secrets_redacted' => false,
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(ExpectationFailedException::class);
        $this->harness->assertNoSecretLeaks([$secret]);
    }

    public function test_catches_leak_in_jobs_table_payload(): void
    {
        $secret = 'QueueJobsTableLeakSecret!8642';

        DB::table('jobs')->insert([
            'queue' => 'heavy',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\ProvisionVmJob',
                'data' => ['password' => $secret],
            ], JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);

        $this->expectException(ExpectationFailedException::class);
        $this->harness->assertNoSecretLeaks([$secret]);
    }

    public function test_catches_leak_in_fake_redis_storage(): void
    {
        $secret = 'FakeRedisLeakSecret!3141';
        $originalRoot = Redis::getFacadeRoot();
        $fakeRedis = new FakeRedis;
        $fakeRedis->setex('queues:heavy:payload', 60, json_encode(['password' => $secret], JSON_THROW_ON_ERROR));
        Redis::swap($fakeRedis);

        try {
            $this->expectException(ExpectationFailedException::class);
            $this->harness->assertNoSecretLeaks([$secret]);
        } finally {
            if ($originalRoot !== null) {
                Redis::swap($originalRoot);
            } else {
                Redis::clearResolvedInstances();
            }
        }
    }
}
