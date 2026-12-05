<?php

declare(strict_types=1);

use App\Http\Middleware\IdempotencyMiddleware;
use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $this->executionCount = 0;

    Route::middleware(IdempotencyMiddleware::class)
        ->post('/_test/idempotent', function (Request $request) {
            $this->executionCount++;

            return response()->json([
                'count' => $this->executionCount,
                'name' => $request->input('name'),
            ], 201)->header('X-Custom-Header', 'original-value');
        });
});

it('passes through requests without an Idempotency-Key header normally', function (): void {
    $user = User::factory()->create();

    $first = $this->actingAs($user)->postJson('/_test/idempotent', ['name' => 'vm-alpha']);
    $second = $this->actingAs($user)->postJson('/_test/idempotent', ['name' => 'vm-alpha']);

    $first->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-alpha'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    $second->assertStatus(201)
        ->assertJson(['count' => 2, 'name' => 'vm-alpha'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    expect($this->executionCount)->toBe(2)
        ->and(IdempotencyKey::query()->count())->toBe(0);
});

it('passes through unauthenticated requests even with an Idempotency-Key and stores nothing', function (): void {
    $first = $this->withHeader('Idempotency-Key', 'unauth-key-001')
        ->postJson('/_test/idempotent', ['name' => 'vm-unauth']);
    $second = $this->withHeader('Idempotency-Key', 'unauth-key-001')
        ->postJson('/_test/idempotent', ['name' => 'vm-unauth']);

    $first->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-unauth'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    $second->assertStatus(201)
        ->assertJson(['count' => 2, 'name' => 'vm-unauth'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    expect($this->executionCount)->toBe(2)
        ->and(IdempotencyKey::query()->count())->toBe(0);
});

it('executes the first request with an Idempotency-Key and stores the response', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'idem-key-001')
        ->postJson('/_test/idempotent', ['name' => 'vm-one']);

    $response->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-one'])
        ->assertHeader('X-Custom-Header', 'original-value')
        ->assertHeaderMissing('X-Idempotent-Replay');

    $record = IdempotencyKey::query()
        ->where('user_id', $user->id)
        ->where('key', 'idem-key-001')
        ->first();

    expect($record)->not->toBeNull()
        ->and($record?->response_status)->toBe(201)
        ->and($record?->secrets_redacted)->toBeFalse()
        ->and($record?->locked_at)->toBeNull()
        ->and($record?->isCompleted())->toBeTrue()
        ->and($record?->response_body)->toContain('vm-one')
        ->and($this->executionCount)->toBe(1);
});

it('replays the exact cached response with X-Idempotent-Replay header on duplicate requests', function (): void {
    $user = User::factory()->create();

    $first = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'idem-key-002')
        ->postJson('/_test/idempotent', ['name' => 'vm-two']);

    $first->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-two']);

    $second = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'idem-key-002')
        ->postJson('/_test/idempotent', ['name' => 'vm-two']);

    $second->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-two'])
        ->assertHeader('X-Custom-Header', 'original-value')
        ->assertHeader('X-Idempotent-Replay', 'true');

    expect($this->executionCount)->toBe(1);
});

it('returns 422 Unprocessable Entity when the same Idempotency-Key is reused with a different payload', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'idem-key-003')
        ->postJson('/_test/idempotent', ['name' => 'vm-original'])
        ->assertStatus(201);

    $mismatch = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'idem-key-003')
        ->postJson('/_test/idempotent', ['name' => 'vm-modified']);

    $mismatch->assertStatus(422)
        ->assertJson([
            'message' => 'Idempotency key payload mismatch',
        ]);

    expect($this->executionCount)->toBe(1);
});

it('returns 409 Conflict when an in-flight request holds an active lock for the Idempotency-Key', function (): void {
    $user = User::factory()->create();
    $payload = json_encode(['name' => 'vm-concurrent'], JSON_THROW_ON_ERROR);
    $checksum = hash_hmac('sha256', 'POST|_test/idempotent|'.$payload, (string) config('app.key'));

    IdempotencyKey::query()->create([
        'user_id' => $user->id,
        'key' => 'idem-key-004',
        'request_hash' => $checksum,
        'locked_at' => now(),
        'expires_at' => now()->addHours(24),
    ]);

    $conflict = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'idem-key-004')
        ->postJson('/_test/idempotent', ['name' => 'vm-concurrent']);

    $conflict->assertStatus(409)
        ->assertJson([
            'message' => 'A request with this idempotency key is currently being processed.',
        ]);

    expect($this->executionCount)->toBe(0);
});

it('recovers and re-executes when a stale lock older than 30 seconds exists', function (): void {
    $user = User::factory()->create();
    $payload = json_encode(['name' => 'vm-stale'], JSON_THROW_ON_ERROR);
    $checksum = hash_hmac('sha256', 'POST|_test/idempotent|'.$payload, (string) config('app.key'));

    IdempotencyKey::query()->create([
        'user_id' => $user->id,
        'key' => 'idem-key-stale',
        'request_hash' => $checksum,
        'response_status' => null,
        'locked_at' => now()->subSeconds(31),
        'expires_at' => now()->addHours(24),
    ]);

    $response = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'idem-key-stale')
        ->postJson('/_test/idempotent', ['name' => 'vm-stale']);

    $response->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-stale'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    $record = IdempotencyKey::query()
        ->where('user_id', $user->id)
        ->where('key', 'idem-key-stale')
        ->first();

    expect($this->executionCount)->toBe(1)
        ->and($record?->isCompleted())->toBeTrue()
        ->and($record?->locked_at)->toBeNull();
});

it('isolates identical Idempotency-Key values across different authenticated users and replays per user', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $firstA = $this->actingAs($userA)
        ->withHeader('Idempotency-Key', 'shared-key-001')
        ->postJson('/_test/idempotent', ['name' => 'vm-user-a']);

    $firstA->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-user-a'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    $firstB = $this->actingAs($userB)
        ->withHeader('Idempotency-Key', 'shared-key-001')
        ->postJson('/_test/idempotent', ['name' => 'vm-user-b']);

    $firstB->assertStatus(201)
        ->assertJson(['count' => 2, 'name' => 'vm-user-b'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    $replayA = $this->actingAs($userA)
        ->withHeader('Idempotency-Key', 'shared-key-001')
        ->postJson('/_test/idempotent', ['name' => 'vm-user-a']);

    $replayA->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-user-a'])
        ->assertHeader('X-Idempotent-Replay', 'true');

    $replayB = $this->actingAs($userB)
        ->withHeader('Idempotency-Key', 'shared-key-001')
        ->postJson('/_test/idempotent', ['name' => 'vm-user-b']);

    $replayB->assertStatus(201)
        ->assertJson(['count' => 2, 'name' => 'vm-user-b'])
        ->assertHeader('X-Idempotent-Replay', 'true');

    expect($this->executionCount)->toBe(2)
        ->and(IdempotencyKey::query()->where('key', 'shared-key-001')->count())->toBe(2)
        ->and(IdempotencyKey::query()->where('key', 'shared-key-001')->where('user_id', $userA->id)->exists())->toBeTrue()
        ->and(IdempotencyKey::query()->where('key', 'shared-key-001')->where('user_id', $userB->id)->exists())->toBeTrue();
});

it('does not replay User A cached response to User B even with an identical payload', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $this->actingAs($userA)
        ->withHeader('Idempotency-Key', 'shared-key-002')
        ->postJson('/_test/idempotent', ['name' => 'identical-vm'])
        ->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'identical-vm'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    $userBResponse = $this->actingAs($userB)
        ->withHeader('Idempotency-Key', 'shared-key-002')
        ->postJson('/_test/idempotent', ['name' => 'identical-vm']);

    $userBResponse->assertStatus(201)
        ->assertJson(['count' => 2, 'name' => 'identical-vm'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    expect($this->executionCount)->toBe(2);
});

it('redacts configured secret fields from storage while returning live secret once and setting password_already_revealed on replay', function (): void {
    Route::middleware('idempotency:redact=generated_password,nested.api_secret')
        ->post('/_test/idempotent-secret', function () {
            $this->executionCount++;

            return response()->json([
                'count' => $this->executionCount,
                'generated_password' => 'sec_123',
                'nested' => [
                    'api_secret' => 'tok_456',
                ],
            ], 202);
        });

    $user = User::factory()->create();

    $first = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'secret-key-001')
        ->postJson('/_test/idempotent-secret', ['name' => 'vm-secret']);

    $first->assertStatus(202)
        ->assertJson([
            'count' => 1,
            'generated_password' => 'sec_123',
            'nested' => ['api_secret' => 'tok_456'],
        ])
        ->assertHeaderMissing('X-Idempotent-Replay');

    $record = IdempotencyKey::query()
        ->where('user_id', $user->id)
        ->where('key', 'secret-key-001')
        ->first();

    expect($record)->not->toBeNull()
        ->and($record?->secrets_redacted)->toBeTrue()
        ->and($record?->response_body)->not->toContain('sec_123')
        ->and($record?->response_body)->not->toContain('tok_456')
        ->and($record?->response_body)->toContain('"generated_password":null')
        ->and($record?->response_body)->toContain('"api_secret":null');

    $replay = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'secret-key-001')
        ->postJson('/_test/idempotent-secret', ['name' => 'vm-secret']);

    $replay->assertStatus(202)
        ->assertHeader('X-Idempotent-Replay', 'true')
        ->assertJson([
            'count' => 1,
            'generated_password' => null,
            'nested' => ['api_secret' => null],
            'password_already_revealed' => true,
        ]);

    expect($this->executionCount)->toBe(1);
});

it('does not store 500 or 503 responses and deletes the lock row so immediate retries execute the handler', function (): void {
    $statusToReturn = 500;

    Route::middleware(IdempotencyMiddleware::class)
        ->post('/_test/idempotent-5xx', function () use (&$statusToReturn) {
            $this->executionCount++;

            return response()->json(['attempt' => $this->executionCount], $statusToReturn);
        });

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'err-5xx-key')
        ->postJson('/_test/idempotent-5xx', ['name' => 'vm-err'])
        ->assertStatus(500)
        ->assertHeaderMissing('X-Idempotent-Replay');

    expect(IdempotencyKey::query()->count())->toBe(0);

    $statusToReturn = 503;

    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'err-5xx-key')
        ->postJson('/_test/idempotent-5xx', ['name' => 'vm-err'])
        ->assertStatus(503)
        ->assertHeaderMissing('X-Idempotent-Replay');

    expect(IdempotencyKey::query()->count())->toBe(0);

    $statusToReturn = 201;

    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'err-5xx-key')
        ->postJson('/_test/idempotent-5xx', ['name' => 'vm-err'])
        ->assertStatus(201)
        ->assertJson(['attempt' => 3])
        ->assertHeaderMissing('X-Idempotent-Replay');

    expect($this->executionCount)->toBe(3)
        ->and(IdempotencyKey::query()->count())->toBe(1);
});

it('purges expired idempotency records on read and re-executes the handler', function (): void {
    $user = User::factory()->create();
    $payload = json_encode(['name' => 'vm-expired'], JSON_THROW_ON_ERROR);
    $checksum = hash_hmac('sha256', 'POST|_test/idempotent|'.$payload, (string) config('app.key'));

    IdempotencyKey::query()->create([
        'user_id' => $user->id,
        'key' => 'expired-key-001',
        'request_hash' => $checksum,
        'response_status' => 201,
        'response_headers' => ['Content-Type' => ['application/json']],
        'response_body' => '{"count":99,"name":"vm-expired"}',
        'locked_at' => null,
        'expires_at' => now()->subMinute(),
    ]);

    $response = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'expired-key-001')
        ->postJson('/_test/idempotent', ['name' => 'vm-expired']);

    $response->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-expired'])
        ->assertHeaderMissing('X-Idempotent-Replay');

    $record = IdempotencyKey::query()
        ->where('user_id', $user->id)
        ->where('key', 'expired-key-001')
        ->first();

    expect($this->executionCount)->toBe(1)
        ->and($record)->not->toBeNull()
        ->and($record?->isExpired())->toBeFalse()
        ->and($record?->response_body)->toContain('"count":1');
});

it('strips Set-Cookie and credential headers before storing and replaying responses', function (): void {
    Route::middleware('idempotency')
        ->post('/_test/idempotent-headers', function () {
            $this->executionCount++;

            return response()->json(['ok' => true], 201)
                ->header('Set-Cookie', 'session=secret-token; Path=/; HttpOnly')
                ->header('Authorization', 'Bearer leaked-token')
                ->header('WWW-Authenticate', 'Bearer realm="api"')
                ->header('Proxy-Authenticate', 'Basic realm="proxy"')
                ->header('X-Safe-Header', 'keep-me');
        });

    $user = User::factory()->create();

    $first = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'headers-key-001')
        ->postJson('/_test/idempotent-headers', ['name' => 'vm-headers']);

    $first->assertStatus(201)
        ->assertHeader('Set-Cookie')
        ->assertHeader('X-Safe-Header', 'keep-me');

    $record = IdempotencyKey::query()
        ->where('user_id', $user->id)
        ->where('key', 'headers-key-001')
        ->first();

    expect($record)->not->toBeNull();
    $storedHeaderKeys = array_map('strtolower', array_keys($record?->response_headers ?? []));
    expect($storedHeaderKeys)->not->toContain('set-cookie')
        ->and($storedHeaderKeys)->not->toContain('authorization')
        ->and($storedHeaderKeys)->not->toContain('www-authenticate')
        ->and($storedHeaderKeys)->not->toContain('proxy-authenticate')
        ->and($storedHeaderKeys)->toContain('x-safe-header');

    $replay = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'headers-key-001')
        ->postJson('/_test/idempotent-headers', ['name' => 'vm-headers']);

    $replay->assertStatus(201)
        ->assertHeader('X-Idempotent-Replay', 'true')
        ->assertHeader('X-Safe-Header', 'keep-me')
        ->assertHeaderMissing('Set-Cookie')
        ->assertHeaderMissing('Authorization')
        ->assertHeaderMissing('WWW-Authenticate')
        ->assertHeaderMissing('Proxy-Authenticate');
});

it('uses HMAC request_hash excluding password fields while rejecting other payload changes with 422', function (): void {
    $user = User::factory()->create();

    $first = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'hmac-pw-key-001')
        ->postJson('/_test/idempotent', [
            'name' => 'vm-secure',
            'password' => 'first-secret',
            'password_confirmation' => 'first-secret',
            'generated_password' => 'gen-one',
        ]);

    $first->assertStatus(201)
        ->assertHeaderMissing('X-Idempotent-Replay');

    $record = IdempotencyKey::query()
        ->where('user_id', $user->id)
        ->where('key', 'hmac-pw-key-001')
        ->first();

    $expectedNormalized = json_encode(['name' => 'vm-secure', 'password' => 'first-secret'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $expectedHmac = hash_hmac('sha256', 'POST|_test/idempotent|'.$expectedNormalized, (string) config('app.key'));

    expect($record?->request_hash)->toBe($expectedHmac);

    $replay = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'hmac-pw-key-001')
        ->postJson('/_test/idempotent', [
            'password' => 'first-secret',
            'password_confirmation' => 'different-secret',
            'generated_password' => 'gen-two',
            'name' => 'vm-secure',
        ]);

    $replay->assertStatus(201)
        ->assertJson(['count' => 1, 'name' => 'vm-secure'])
        ->assertHeader('X-Idempotent-Replay', 'true');

    $mismatch = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'hmac-pw-key-001')
        ->postJson('/_test/idempotent', [
            'name' => 'vm-other',
            'password' => 'different-secret',
        ]);

    $mismatch->assertStatus(422)
        ->assertJson([
            'message' => 'Idempotency key payload mismatch',
        ]);

    expect($this->executionCount)->toBe(1);
});

it('prunes expired idempotency key records while preserving active ones via idempotency:prune', function (): void {
    $user = User::factory()->create();

    IdempotencyKey::query()->create([
        'user_id' => $user->id,
        'key' => 'prune-expired-1',
        'request_hash' => hash_hmac('sha256', 'expired-1', (string) config('app.key')),
        'expires_at' => now()->subHour(),
    ]);

    IdempotencyKey::query()->create([
        'user_id' => $user->id,
        'key' => 'prune-expired-2',
        'request_hash' => hash_hmac('sha256', 'expired-2', (string) config('app.key')),
        'expires_at' => now()->subSecond(),
    ]);

    IdempotencyKey::query()->create([
        'user_id' => $user->id,
        'key' => 'prune-active-1',
        'request_hash' => hash_hmac('sha256', 'active-1', (string) config('app.key')),
        'expires_at' => now()->addHour(),
    ]);

    $exitCode = Artisan::call('idempotency:prune');

    expect($exitCode)->toBe(0)
        ->and(IdempotencyKey::query()->where('key', 'prune-expired-1')->exists())->toBeFalse()
        ->and(IdempotencyKey::query()->where('key', 'prune-expired-2')->exists())->toBeFalse()
        ->and(IdempotencyKey::query()->where('key', 'prune-active-1')->exists())->toBeTrue();
});

it('registers the idempotency middleware alias and attaches redaction middleware to vms.store', function (): void {
    $user = User::factory()->create();

    Route::middleware('idempotency')
        ->post('/_test/idempotent-alias', fn (Request $request) => response()->json([
            'ok' => true,
            'name' => $request->input('name'),
        ], 201));

    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'alias-key-001')
        ->postJson('/_test/idempotent-alias', ['name' => 'via-alias'])
        ->assertStatus(201)
        ->assertHeaderMissing('X-Idempotent-Replay');

    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'alias-key-001')
        ->postJson('/_test/idempotent-alias', ['name' => 'via-alias'])
        ->assertStatus(201)
        ->assertHeader('X-Idempotent-Replay', 'true');

    $storeRoute = Route::getRoutes()->getByName('vms.store');

    expect($storeRoute)->not->toBeNull()
        ->and($storeRoute?->gatherMiddleware())->toContain('idempotency:redact=generated_password');
});

it('replays same idempotency key with same password and conflicts on different password', function (): void {
    $user = User::factory()->create();

    Route::middleware('idempotency')
        ->post('/_test/idempotent-password', fn (Request $request) => response()->json([
            'ok' => true,
            'mode' => $request->input('password_mode'),
        ], 201));

    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'pw-fp-key-001')
        ->postJson('/_test/idempotent-password', [
            'password_mode' => 'custom',
            'password' => 'FirstSecretPassword123',
            'password_confirmation' => 'FirstSecretPassword123',
        ])
        ->assertStatus(201)
        ->assertHeaderMissing('X-Idempotent-Replay');

    // Same key + same password (even if confirmation differs/omitted) replays
    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'pw-fp-key-001')
        ->postJson('/_test/idempotent-password', [
            'password_mode' => 'custom',
            'password' => 'FirstSecretPassword123',
        ])
        ->assertStatus(201)
        ->assertHeader('X-Idempotent-Replay', 'true');

    // Same key + different password conflicts (422)
    $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'pw-fp-key-001')
        ->postJson('/_test/idempotent-password', [
            'password_mode' => 'custom',
            'password' => 'DifferentSecretPassword456',
        ])
        ->assertStatus(422);
});
