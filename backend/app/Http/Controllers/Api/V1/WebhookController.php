<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Audit\AuditRedactor;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateWebhookEndpointRequest;
use App\Http\Requests\UpdateWebhookEndpointRequest;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Cast;
use App\Support\Security\WebhookUrlGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Random\RandomException;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Patch;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\WhereNumber;

/**
 * Controller managing administrative CRUD, delivery history, secret rotation, and test pings for webhook endpoints.
 */
#[Prefix('webhooks')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class WebhookController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * List all configured webhook endpoints without exposing their secrets.
     */
    #[Get('', name: 'webhooks.index')]
    public function index(): JsonResponse
    {
        $endpoints = WebhookEndpoint::query()
            ->select([
                'id',
                'name',
                'description',
                'url',
                'subscribed_events',
                'is_active',
                'failure_count',
                'created_at',
                'updated_at',
            ])
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $endpoints,
        ]);
    }

    /**
     * Create a new webhook endpoint and return the generated plain-text signing secret once.
     *
     * @throws RandomException|\Throwable
     */
    #[Post('', name: 'webhooks.store')]
    public function store(CreateWebhookEndpointRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $name = Cast::stringOrNull($validated['name'] ?? null);
        $description = Cast::stringOrNull($validated['description'] ?? null);
        $url = trim(Cast::string($validated['url'] ?? ''));

        /** @var list<string> $subscribedEvents */
        $subscribedEvents = [];
        $rawEvents = $validated['subscribed_events'] ?? [];
        if (is_array($rawEvents)) {
            foreach ($rawEvents as $event) {
                $subscribedEvents[] = trim(Cast::string($event));
            }
        }

        $secret = bin2hex(random_bytes(32));

        /** @var WebhookEndpoint $endpoint */
        $endpoint = DB::transaction(function () use ($name, $description, $url, $secret, $subscribedEvents): WebhookEndpoint {
            /** @var WebhookEndpoint $created */
            $created = WebhookEndpoint::query()->create([
                'name' => $name,
                'description' => $description,
                'url' => $url,
                'secret' => $secret,
                'subscribed_events' => $subscribedEvents,
            ]);

            $context = [
                'name' => $created->name,
                'url' => $created->url,
                'subscribed_events' => $created->subscribed_events,
            ];

            $privateAccessVia = WebhookUrlGuard::classifyPrivateAccess($created->url);
            if ($privateAccessVia !== null) {
                $context['targets_private_network'] = true;
                $context['private_access_via'] = $privateAccessVia;
            }

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::WebhookCreated,
                outcome: AuditOutcome::Success,
                subject: $created,
                visibility: 'admin',
                context: $context,
            ));

            return $created;
        });

        return response()->json([
            'data' => $endpoint,
            'secret' => $secret,
        ], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * Update an existing webhook endpoint's metadata, URL, subscribed events, or active state.
     *
     * @throws \Throwable
     */
    #[Patch('{id}', name: 'webhooks.update')]
    #[WhereNumber('id')]
    public function update(UpdateWebhookEndpointRequest $request, int $id): JsonResponse
    {
        /** @var WebhookEndpoint $endpoint */
        $endpoint = WebhookEndpoint::query()->findOrFail($id);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();
        $before = [
            'name' => $endpoint->name,
            'description' => $endpoint->description,
            'url' => $endpoint->url,
            'subscribed_events' => $endpoint->subscribed_events,
            'is_active' => $endpoint->is_active,
        ];

        DB::transaction(function () use ($endpoint, $validated, $before): void {
            if (array_key_exists('name', $validated)) {
                $endpoint->name = Cast::stringOrNull($validated['name']);
            }
            if (array_key_exists('description', $validated)) {
                $endpoint->description = Cast::stringOrNull($validated['description']);
            }
            if (array_key_exists('url', $validated)) {
                $endpoint->url = trim(Cast::string($validated['url']));
            }
            if (array_key_exists('subscribed_events', $validated) && is_array($validated['subscribed_events'])) {
                $events = [];
                foreach ($validated['subscribed_events'] as $event) {
                    $events[] = trim(Cast::string($event));
                }
                $endpoint->subscribed_events = $events;
            }
            if (array_key_exists('is_active', $validated)) {
                $endpoint->is_active = (bool) $validated['is_active'];
            }

            $endpoint->save();

            $after = [
                'name' => $endpoint->name,
                'description' => $endpoint->description,
                'url' => $endpoint->url,
                'subscribed_events' => $endpoint->subscribed_events,
                'is_active' => $endpoint->is_active,
            ];

            $context = [
                'url' => $endpoint->url,
                'changes' => AuditRedactor::diff($before, $after),
            ];

            $privateAccessVia = WebhookUrlGuard::classifyPrivateAccess($endpoint->url);
            if ($privateAccessVia !== null) {
                $context['targets_private_network'] = true;
                $context['private_access_via'] = $privateAccessVia;
            }

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::WebhookUpdated,
                outcome: AuditOutcome::Success,
                subject: $endpoint,
                visibility: 'admin',
                context: $context,
            ));
        });

        return response()->json([
            'data' => $endpoint->fresh(),
        ]);
    }

    /**
     * Rotate the signing secret for a webhook endpoint and return the new plain-text secret once.
     *
     * @throws \Throwable
     */
    #[Post('{id}/rotate-secret', name: 'webhooks.rotate_secret')]
    #[WhereNumber('id')]
    public function rotateSecret(int $id): JsonResponse
    {
        /** @var WebhookEndpoint $endpoint */
        $endpoint = WebhookEndpoint::query()->findOrFail($id);
        $newSecret = bin2hex(random_bytes(32));

        DB::transaction(function () use ($endpoint, $newSecret): void {
            $endpoint->secret = $newSecret;
            $endpoint->save();

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::WebhookSecretRotated,
                outcome: AuditOutcome::Success,
                subject: $endpoint,
                visibility: 'admin',
                context: [
                    'name' => $endpoint->name,
                    'url' => $endpoint->url,
                ],
            ));
        });

        return response()->json([
            'data' => $endpoint->fresh(),
            'secret' => $newSecret,
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Delete a webhook endpoint and cascade its delivery records.
     *
     * @throws \Throwable
     */
    #[Delete('{id}', name: 'webhooks.destroy')]
    #[WhereNumber('id')]
    public function destroy(int $id): JsonResponse
    {
        /** @var WebhookEndpoint $endpoint */
        $endpoint = WebhookEndpoint::query()->findOrFail($id);

        DB::transaction(function () use ($endpoint): void {
            $endpoint->delete();

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::WebhookDeleted,
                outcome: AuditOutcome::Success,
                subject: $endpoint,
                visibility: 'admin',
                context: [
                    'url' => $endpoint->url,
                ],
            ));
        });

        return response()->json([
            'message' => 'Webhook endpoint deleted successfully.',
        ]);
    }

    /**
     * List past delivery attempts for a given webhook endpoint, ordered newest first.
     */
    #[Get('{id}/deliveries', name: 'webhooks.deliveries')]
    #[WhereNumber('id')]
    public function deliveries(Request $request, int $id): JsonResponse
    {
        /** @var WebhookEndpoint $endpoint */
        $endpoint = WebhookEndpoint::query()->findOrFail($id);

        $perPage = min(max($request->integer('per_page', 25), 1), 100);

        $paginated = WebhookDelivery::query()
            ->where('webhook_endpoint_id', $endpoint->id)
            ->select([
                'id',
                'event_name',
                'response_status',
                'attempt',
                'duration_ms',
                'status',
                'created_at',
            ])
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    /**
     * Queue a test ping delivery for the specified webhook endpoint.
     */
    #[Post('{id}/test', name: 'webhooks.test')]
    #[WhereNumber('id')]
    public function test(int $id): JsonResponse
    {
        /** @var WebhookEndpoint $endpoint */
        $endpoint = WebhookEndpoint::query()->findOrFail($id);

        /** @var WebhookDelivery $delivery */
        $delivery = WebhookDelivery::query()->create([
            'webhook_endpoint_id' => $endpoint->id,
            'event_name' => 'ping',
            'payload' => [
                'ping' => true,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);

        DeliverWebhookJob::dispatch($delivery);

        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::WebhookTestDispatched,
            outcome: AuditOutcome::Success,
            subject: $endpoint,
            visibility: 'admin',
            context: [
                'url' => $endpoint->url,
                'delivery_id' => $delivery->id,
            ],
        ));

        return response()->json([
            'message' => 'Test webhook queued successfully.',
            'delivery_id' => $delivery->id,
        ], 202);
    }
}
