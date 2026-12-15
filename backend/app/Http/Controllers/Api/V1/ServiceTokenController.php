<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Audit\AuditRedactor;
use App\Events\Access\ServiceTokenCreated;
use App\Events\Access\ServiceTokenRevoked;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateServiceTokenRequest;
use App\Http\Requests\UpdateServiceTokenRequest;
use App\Http\Resources\ServiceTokenResource;
use App\Models\ServiceToken;
use App\Models\User;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Patch;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\WhereNumber;

/**
 * Controller managing administrative CRUD operations for external service tokens.
 */
#[Prefix('service-tokens')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class ServiceTokenController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * List all registered service tokens without exposing token hashes.
     */
    #[Get('', name: 'service_tokens.index')]
    public function index(): JsonResponse
    {
        $tokens = ServiceToken::query()
            ->select([
                'id',
                'name',
                'token_prefix',
                'description',
                'abilities',
                'rate_limit_per_minute',
                'last_used_at',
                'expires_at',
                'revoked_at',
                'created_at',
                'created_by_user_id',
                'revoked_by_user_id',
            ])
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => ServiceTokenResource::collection($tokens)->resolve(),
        ]);
    }

    /**
     * Create a new service token and return the one-time plain-text secret.
     *
     * @throws \Throwable
     */
    #[Post('', name: 'service_tokens.store')]
    public function store(CreateServiceTokenRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $name = trim(Cast::string($validated['name'] ?? ''));
        $description = Cast::stringOrNull($validated['description'] ?? null);
        $rateLimit = Cast::int($validated['rate_limit_per_minute'] ?? 60, 60);

        /** @var list<string> $abilities */
        $abilities = [];
        $rawAbilities = $validated['abilities'] ?? [];
        if (is_array($rawAbilities)) {
            foreach ($rawAbilities as $ability) {
                $abilities[] = trim(Cast::string($ability));
            }
        }
        $abilities = array_values(array_unique($abilities));

        $rawExpiresAt = Cast::stringOrNull($validated['expires_at'] ?? null);
        $expiresAt = $rawExpiresAt !== null ? Carbon::parse($rawExpiresAt) : null;

        $creator = $request->user();
        $creatorUser = $creator instanceof User ? $creator : null;

        /** @var array{token: ServiceToken, plain_text_token: string} $result */
        $result = DB::transaction(function () use ($name, $description, $abilities, $rateLimit, $expiresAt, $creatorUser): array {
            $generated = ServiceToken::generate(
                name: $name,
                abilities: $abilities,
                expiresAt: $expiresAt,
                creator: $creatorUser,
                description: $description,
                rateLimitPerMinute: $rateLimit,
            );

            $token = $generated['token'];

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::ServiceTokenCreated,
                outcome: AuditOutcome::Success,
                subject: $token,
                visibility: 'admin',
                context: [
                    'name' => $token->name,
                    'token_prefix' => $token->token_prefix,
                    'abilities' => $token->abilities,
                    'rate_limit_per_minute' => $token->rate_limit_per_minute,
                    'expires_at' => $token->expires_at?->toIso8601String(),
                ],
            ));

            return $generated;
        });

        $token = $result['token'];

        event(new ServiceTokenCreated(
            tokenId: $token->id,
            name: $token->name,
            abilities: $token->abilities,
            actor: $creatorUser instanceof User
                ? ['type' => 'user', 'id' => (string) $creatorUser->id, 'label' => $creatorUser->email]
                : null,
        ));

        return response()->json([
            'token' => (new ServiceTokenResource($token))->resolve(),
            'plain_text_token' => $result['plain_text_token'],
        ], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * Update metadata, abilities, rate limit, or expiration of an active service token.
     */
    #[Patch('{id}', name: 'service_tokens.update')]
    #[WhereNumber('id')]
    public function update(UpdateServiceTokenRequest $request, int $id): JsonResponse
    {
        /** @var ServiceToken $token */
        $token = ServiceToken::query()->findOrFail($id);

        if ($token->isRevoked()) {
            return response()->json([
                'message' => 'Cannot modify a revoked service token.',
            ], 409);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();
        $before = [
            'name' => $token->name,
            'description' => $token->description,
            'abilities' => $token->abilities,
            'rate_limit_per_minute' => $token->rate_limit_per_minute,
            'expires_at' => $token->expires_at?->toIso8601String(),
        ];

        DB::transaction(function () use ($token, $validated, $before): void {
            if (array_key_exists('name', $validated)) {
                $token->name = trim(Cast::string($validated['name']));
            }
            if (array_key_exists('description', $validated)) {
                $token->description = Cast::stringOrNull($validated['description']);
            }
            if (array_key_exists('abilities', $validated) && is_array($validated['abilities'])) {
                $abilities = [];
                foreach ($validated['abilities'] as $ability) {
                    $abilities[] = trim(Cast::string($ability));
                }
                $token->abilities = array_values(array_unique($abilities));
            }
            if (array_key_exists('rate_limit_per_minute', $validated)) {
                $token->rate_limit_per_minute = Cast::int($validated['rate_limit_per_minute'], $token->rate_limit_per_minute);
            }
            if (array_key_exists('expires_at', $validated)) {
                $rawExpiresAt = Cast::stringOrNull($validated['expires_at']);
                $token->expires_at = $rawExpiresAt !== null ? Carbon::parse($rawExpiresAt) : null;
            }

            $token->save();

            $after = [
                'name' => $token->name,
                'description' => $token->description,
                'abilities' => $token->abilities,
                'rate_limit_per_minute' => $token->rate_limit_per_minute,
                'expires_at' => $token->expires_at?->toIso8601String(),
            ];

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::ServiceTokenUpdated,
                outcome: AuditOutcome::Success,
                subject: $token,
                visibility: 'admin',
                context: [
                    'token_prefix' => $token->token_prefix,
                    'changes' => AuditRedactor::diff($before, $after),
                ],
            ));
        });

        return response()->json([
            'token' => (new ServiceTokenResource($token->fresh()))->resolve(),
        ]);
    }

    /**
     * Soft-revoke a service token by ID while preserving its record and audit trail.
     */
    #[Delete('{id}', name: 'service_tokens.destroy')]
    #[WhereNumber('id')]
    public function destroy(int $id): JsonResponse
    {
        /** @var ServiceToken $token */
        $token = ServiceToken::query()->findOrFail($id);

        if ($token->isRevoked()) {
            return response()->json([
                'message' => 'Service token is already revoked.',
            ], 409);
        }

        $actor = request()->user();
        $revokedBy = $actor instanceof User ? $actor : null;

        DB::transaction(function () use ($token, $revokedBy): void {
            $token->revoke($revokedBy);

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::ServiceTokenRevoked,
                outcome: AuditOutcome::Success,
                subject: $token,
                visibility: 'admin',
                context: [
                    'name' => $token->name,
                    'token_prefix' => $token->token_prefix,
                ],
            ));
        });

        event(new ServiceTokenRevoked(
            tokenId: $token->id,
            name: $token->name,
            tokenPrefix: $token->token_prefix,
            revokedByUserId: $revokedBy?->id,
            actor: $revokedBy instanceof User
                ? ['type' => 'user', 'id' => (string) $revokedBy->id, 'label' => $revokedBy->email]
                : null,
        ));

        return response()->json([
            'message' => 'Service token revoked successfully.',
            'token' => (new ServiceTokenResource($token))->resolve(),
        ]);
    }
}
