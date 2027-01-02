<?php

declare(strict_types=1);

use App\Events\Instance\InstanceCreated;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\States\Webhook\Failed;
use App\States\Webhook\Pending;
use App\States\Webhook\Retrying;
use App\States\Webhook\Success;
use App\Support\Security\WebhookUrlGuard;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    WebhookUrlGuard::resolveUsing(static fn (string $host): array => match ($host) {
        'hooks.example.test' => ['93.184.216.34'],
        default => [],
    });
});

afterEach(function (): void {
    WebhookUrlGuard::resolveUsing(null);
});

it('dispatches DeliverWebhookJob for matching active endpoints when a domain event fires', function (): void {
    Queue::fake();

    $exactEndpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/exact',
        'secret' => 'whsec_exact_1234567890',
        'subscribed_events' => ['instance.created'],
        'is_active' => true,
    ]);

    $wildcardEndpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/wildcard',
        'secret' => 'whsec_wildcard_1234567890',
        'subscribed_events' => ['*'],
        'is_active' => true,
    ]);

    $prefixEndpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/prefix',
        'secret' => 'whsec_prefix_1234567890',
        'subscribed_events' => ['instance.*'],
        'is_active' => true,
    ]);

    $otherEventEndpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/other',
        'secret' => 'whsec_other_1234567890',
        'subscribed_events' => ['host.registered'],
        'is_active' => true,
    ]);

    $inactiveEndpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/inactive',
        'secret' => 'whsec_inactive_1234567890',
        'subscribed_events' => ['*'],
        'is_active' => false,
    ]);

    $event = new InstanceCreated(
        instanceId: 42,
        name: 'web-01',
        hostname: 'web-01.example.test',
        cpu: 2,
        memoryMb: 2048,
        diskGb: 20,
        image: 'ubuntu/24.04',
    );

    event($event);

    expect(WebhookDelivery::query()->count())->toBe(3);

    foreach ([$exactEndpoint, $wildcardEndpoint, $prefixEndpoint] as $matchingEndpoint) {
        $delivery = WebhookDelivery::query()
            ->where('webhook_endpoint_id', $matchingEndpoint->id)
            ->first();

        expect($delivery)->not->toBeNull()
            ->and($delivery?->status)->toBeInstanceOf(Pending::class)
            ->and($delivery?->event_name)->toBe('instance.created')
            ->and($delivery?->payload)->toBe($event->getPayload())
            ->and($delivery?->attempt)->toBe(1);
    }

    expect(WebhookDelivery::query()->where('webhook_endpoint_id', $otherEventEndpoint->id)->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $inactiveEndpoint->id)->exists())->toBeFalse();

    Queue::assertPushed(DeliverWebhookJob::class, 3);
    Queue::assertPushed(DeliverWebhookJob::class, static function (DeliverWebhookJob $job) use ($exactEndpoint): bool {
        return $job->delivery->webhook_endpoint_id === $exactEndpoint->id;
    });
});

it('encrypts webhook secrets at rest and blocks private SSRF URLs', function (): void {
    config(['webhooks.allow_private_endpoints' => false]);

    $rawSecret = 'whsec_super_secret_value_123456';
    $endpoint = WebhookEndpoint::query()->create([
        'name' => 'FOSSBilling Hook',
        'url' => 'https://hooks.example.test/encrypted',
        'secret' => $rawSecret,
        'subscribed_events' => ['instance.created'],
    ]);

    $dbSecret = DB::table('webhook_endpoints')
        ->where('id', $endpoint->id)
        ->value('secret');

    expect($dbSecret)->not->toBe($rawSecret)
        ->and($endpoint->fresh()?->secret)->toBe($rawSecret)
        ->and(WebhookUrlGuard::isAllowed('http://169.254.169.254/latest/meta-data'))->toBeFalse()
        ->and(WebhookUrlGuard::isAllowed('https://127.0.0.1/hook'))->toBeFalse();
});

it('configures exponential backoff and retry count on DeliverWebhookJob', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/config',
        'secret' => 'whsec_config_1234567890',
        'subscribed_events' => ['*'],
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.created',
        'payload' => ['instance_id' => 1],
    ]);

    $job = new DeliverWebhookJob($delivery);

    expect($job->tries)->toBe(4)
        ->and($job->backoff)->toBe([60, 300, 900, 3600]);
});

it('delivers signed JSON payload with expected headers and updates delivery on HTTP 2xx', function (): void {
    $secret = 'whsec_signing_secret_987654321';

    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/receive',
        'secret' => $secret,
        'subscribed_events' => ['instance.created'],
        'failure_count' => 3,
    ]);

    $payload = [
        'instance_id' => 99,
        'name' => 'api-01',
        'hostname' => 'api-01.example.test',
    ];

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.created',
        'payload' => $payload,
        'status' => WebhookDelivery::STATUS_PENDING,
        'attempt' => 1,
    ]);

    Http::fake([
        'https://hooks.example.test/receive' => Http::response('{"accepted":true}', 200),
    ]);

    (new DeliverWebhookJob($delivery))->handle();

    $expectedJson = json_encode($payload, JSON_THROW_ON_ERROR);
    $expectedSignature = 'sha256='.hash_hmac('sha256', $expectedJson, $secret);

    Http::assertSent(static function (Request $request) use ($endpoint, $delivery, $expectedJson, $expectedSignature): bool {
        return $request->method() === 'POST'
            && $request->url() === $endpoint->url
            && $request->body() === $expectedJson
            && $request->hasHeader('Content-Type', 'application/json')
            && $request->hasHeader('X-Ognivo-Event', 'instance.created')
            && $request->hasHeader('X-Ognivo-Signature', $expectedSignature)
            && $request->hasHeader('X-Ognivo-Delivery', (string) $delivery->id);
    });

    $delivery->refresh();
    $endpoint->refresh();

    expect($delivery->status)->toBeInstanceOf(Success::class)
        ->and($delivery->response_status)->toBe(200)
        ->and($delivery->response_body)->toBe('{"accepted":true}')
        ->and($delivery->duration_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($delivery->attempt)->toBe(1)
        ->and($endpoint->failure_count)->toBe(0);
});

it('truncates response body to 1000 characters on long responses', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/long',
        'secret' => 'whsec_long_1234567890',
        'subscribed_events' => ['*'],
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.started',
        'payload' => ['instance_id' => 7],
    ]);

    Http::fake([
        'https://hooks.example.test/long' => Http::response(str_repeat('a', 1500), 202),
    ]);

    (new DeliverWebhookJob($delivery))->handle();

    $delivery->refresh();

    expect($delivery->status)->toBeInstanceOf(Success::class)
        ->and($delivery->response_status)->toBe(202)
        ->and(mb_strlen((string) $delivery->response_body))->toBe(1000);
});

it('marks delivery retrying, increments endpoint failure count, and throws on HTTP 4xx/5xx when retries remain', function (int $statusCode): void {
    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/error',
        'secret' => 'whsec_error_1234567890',
        'subscribed_events' => ['*'],
        'failure_count' => 1,
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.stopped',
        'payload' => ['instance_id' => 15],
        'status' => Pending::class,
    ]);

    Http::fake([
        'https://hooks.example.test/error' => Http::response('Delivery rejected', $statusCode),
    ]);

    expect(fn () => (new DeliverWebhookJob($delivery))->handle())
        ->toThrow(RequestException::class);

    $delivery->refresh();
    $endpoint->refresh();

    expect($delivery->status)->toBeInstanceOf(Retrying::class)
        ->and($delivery->response_status)->toBe($statusCode)
        ->and($delivery->response_body)->toBe('Delivery rejected')
        ->and($delivery->duration_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($endpoint->failure_count)->toBe(2);
})->with([400, 422, 500, 503]);

it('marks delivery retrying, increments endpoint failure count, and rethrows ConnectionException when retries remain', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/timeout',
        'secret' => 'whsec_timeout_1234567890',
        'subscribed_events' => ['*'],
        'failure_count' => 0,
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.terminated',
        'payload' => ['instance_id' => 25],
        'status' => Pending::class,
    ]);

    Http::fake([
        'https://hooks.example.test/timeout' => static function (): never {
            throw new ConnectionException('Connection timed out after 10000 milliseconds');
        },
    ]);

    expect(fn () => (new DeliverWebhookJob($delivery))->handle())
        ->toThrow(ConnectionException::class);

    $delivery->refresh();
    $endpoint->refresh();

    expect($delivery->status)->toBeInstanceOf(Retrying::class)
        ->and($delivery->response_status)->toBeNull()
        ->and($delivery->response_body)->toContain('Connection timed out')
        ->and($delivery->duration_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($endpoint->failure_count)->toBe(1);
});

it('transitions retrying delivery to failed on final attempt and skips already-succeeded deliveries', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/exhausted',
        'secret' => 'whsec_exhausted_1234567890',
        'subscribed_events' => ['*'],
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.resized',
        'payload' => ['instance_id' => 33],
    ]);

    Http::fake([
        'https://hooks.example.test/exhausted' => Http::sequence()
            ->push('Gateway Timeout', 504)
            ->push('Bad Gateway', 502)
            ->push('Service Unavailable', 503),
    ]);

    // Attempt 1 -> Retrying
    $job1 = (new DeliverWebhookJob($delivery))->withFakeQueueInteractions();
    expect(fn () => $job1->handle())->toThrow(RequestException::class);
    expect($delivery->fresh()?->status)->toBeInstanceOf(Retrying::class);

    // Attempt 2 -> stays Retrying (idempotent, no self-transition error)
    $queueJob2 = Mockery::mock(QueueJobContract::class);
    $queueJob2->shouldReceive('attempts')->andReturn(2);
    $job2 = new DeliverWebhookJob($delivery->fresh());
    $job2->setJob($queueJob2);
    expect(fn () => $job2->handle())->toThrow(RequestException::class);
    expect($delivery->fresh()?->status)->toBeInstanceOf(Retrying::class)
        ->and($delivery->fresh()?->attempt)->toBe(2)
        ->and($delivery->fresh()?->response_status)->toBe(502);

    // Final attempt (attempt 4 >= tries 4) -> Failed
    $queueJob4 = Mockery::mock(QueueJobContract::class);
    $queueJob4->shouldReceive('attempts')->andReturn(4);
    $job4 = new DeliverWebhookJob($delivery->fresh());
    $job4->setJob($queueJob4);
    expect(fn () => $job4->handle())->toThrow(RequestException::class);
    expect($delivery->fresh()?->status)->toBeInstanceOf(Failed::class)
        ->and($delivery->fresh()?->attempt)->toBe(4)
        ->and($delivery->fresh()?->response_status)->toBe(503);

    // Already succeeded delivery returns early without sending HTTP requests
    $succeeded = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.created',
        'payload' => ['instance_id' => 99],
        'status' => Success::class,
    ]);

    Http::fake();
    (new DeliverWebhookJob($succeeded))->handle();
    Http::assertNothingSent();
});

it('transitions retrying delivery to success on retry and marks failed in failed() hook', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/recover',
        'secret' => 'whsec_recover_1234567890',
        'subscribed_events' => ['*'],
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.started',
        'payload' => ['instance_id' => 44],
        'status' => Retrying::class,
    ]);

    Http::fake([
        'https://hooks.example.test/recover' => Http::response('OK', 200),
    ]);

    (new DeliverWebhookJob($delivery))->handle();
    expect($delivery->fresh()?->status)->toBeInstanceOf(Success::class);

    // Calling failed() on terminal Success is a safe no-op
    (new DeliverWebhookJob($delivery->fresh()))->failed(new RuntimeException('late failure'));
    expect($delivery->fresh()?->status)->toBeInstanceOf(Success::class);

    // Calling failed() on Retrying transitions to Failed
    $retryingDelivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.stopped',
        'payload' => ['instance_id' => 45],
        'status' => Retrying::class,
    ]);

    (new DeliverWebhookJob($retryingDelivery))->failed(new RuntimeException('exhausted'));
    expect($retryingDelivery->fresh()?->status)->toBeInstanceOf(Failed::class);
});

it('blocks webhook delivery when DNS rebinds to a private address between registration and delivery', function (): void {
    config(['webhooks.allow_private_endpoints' => false]);

    // Step 1: Host resolves to a public IP during registration
    WebhookUrlGuard::resolveUsing(static fn (string $host): array => ['93.184.216.34']);
    expect(WebhookUrlGuard::isAllowed('https://rebind.example.com/hook'))->toBeTrue();

    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://rebind.example.com/hook',
        'secret' => 'whsec_rebind_1234567890',
        'subscribed_events' => ['instance.created'],
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.created',
        'payload' => ['instance_id' => 55],
        'status' => Pending::class,
    ]);

    // Step 2: DNS rebinds to cloud metadata IP before delivery runs
    WebhookUrlGuard::resolveUsing(static fn (string $host): array => ['169.254.169.254']);

    Http::fake();

    (new DeliverWebhookJob($delivery))->handle();

    Http::assertNothingSent();

    $delivery->refresh();
    $endpoint->refresh();

    expect($delivery->status)->toBeInstanceOf(Retrying::class)
        ->and($delivery->response_status)->toBeNull()
        ->and($delivery->response_body)->toContain('Blocked webhook delivery')
        ->and($endpoint->failure_count)->toBe(1);
});

it('pins the validated IP via CURLOPT_RESOLVE during hostname webhook delivery', function (): void {
    config(['webhooks.allow_private_endpoints' => false]);
    WebhookUrlGuard::resolveUsing(static fn (string $host): array => ['93.184.216.34']);

    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://pinned.example.com:8443/hook',
        'secret' => 'whsec_pinned_1234567890',
        'subscribed_events' => ['instance.created'],
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.created',
        'payload' => ['instance_id' => 60],
        'status' => Pending::class,
    ]);

    $capturedOptions = [];

    Http::fake([
        'https://pinned.example.com:8443/hook' => static function (Request $request, array $options) use (&$capturedOptions) {
            $capturedOptions = $options;

            return Http::response('OK', 200);
        },
    ]);

    (new DeliverWebhookJob($delivery))->handle();

    expect($delivery->fresh()?->status)->toBeInstanceOf(Success::class)
        ->and($capturedOptions['allow_redirects'] ?? null)->toBeFalse();

    if (defined('CURLOPT_RESOLVE')) {
        expect($capturedOptions['curl'][CURLOPT_RESOLVE] ?? null)
            ->toBe(['pinned.example.com:8443:93.184.216.34']);
    }
});

it('does not follow HTTP redirects to private or metadata endpoints', function (int $redirectStatus, string $location): void {
    config(['webhooks.allow_private_endpoints' => false]);
    WebhookUrlGuard::resolveUsing(static fn (string $host): array => ['93.184.216.34']);

    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'https://hooks.example.test/redirect',
        'secret' => 'whsec_redirect_1234567890',
        'subscribed_events' => ['instance.created'],
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.created',
        'payload' => ['instance_id' => 77],
        'status' => Pending::class,
    ]);

    Http::fake([
        'https://hooks.example.test/redirect' => Http::response('', $redirectStatus, ['Location' => $location]),
        '*' => Http::response('SHOULD_NOT_BE_REACHED', 200),
    ]);

    expect(fn () => (new DeliverWebhookJob($delivery))->handle())
        ->toThrow(RuntimeException::class);

    Http::assertSentCount(1);
    Http::assertNotSent(static fn (Request $request): bool => $request->url() === $location);

    $delivery->refresh();
    expect($delivery->status)->toBeInstanceOf(Retrying::class)
        ->and($delivery->response_status)->toBe($redirectStatus);
})->with([
    '301 to metadata' => [301, 'http://169.254.169.254/latest/meta-data/'],
    '302 to loopback' => [302, 'http://127.0.0.1:8080/internal'],
    '307 to IPv6 loopback' => [307, 'http://[::1]/admin'],
]);

it('allows delivery to a private billing host explicitly allowlisted via allowed_private_hosts', function (): void {
    config([
        'webhooks.allow_private_endpoints' => false,
        'webhooks.allowed_private_hosts' => ['billing.lan'],
    ]);
    WebhookUrlGuard::resolveUsing(static fn (string $host): array => $host === 'billing.lan' ? ['10.20.0.5'] : []);

    $endpoint = WebhookEndpoint::query()->create([
        'url' => 'http://billing.lan/api/webhook',
        'secret' => 'whsec_lan_1234567890',
        'subscribed_events' => ['instance.created'],
    ]);

    $delivery = WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'event_name' => 'instance.created',
        'payload' => ['instance_id' => 88],
        'status' => Pending::class,
    ]);

    Http::fake([
        'http://billing.lan/api/webhook' => Http::response('{"ok":true}', 200),
    ]);

    (new DeliverWebhookJob($delivery))->handle();

    expect($delivery->fresh()?->status)->toBeInstanceOf(Success::class);
});
