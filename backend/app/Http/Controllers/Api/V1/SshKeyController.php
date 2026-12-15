<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Http\Controllers\Controller;
use App\Http\Requests\SshKey\StoreSshKeyRequest;
use App\Http\Resources\SshKeyResource;
use App\Models\SshKey;
use App\Models\User;
use App\Support\Cast;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Post;

/**
 * Controller managing tenant-owned SSH public keys.
 */
final class SshKeyController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * List all SSH public keys registered by the authenticated user.
     */
    #[Get('ssh-keys', name: 'ssh-keys.index', middleware: ['auth:sanctum', 'active'])]
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SshKey::class);

        /** @var User $user */
        $user = $request->user();

        return SshKeyResource::collection(
            $user->sshKeys()->orderByDesc('id')->get()
        );
    }

    /**
     * Register a validated OpenSSH public key for the authenticated user.
     */
    #[Post('ssh-keys', name: 'ssh-keys.store', middleware: ['auth:sanctum', 'active'])]
    public function store(StoreSshKeyRequest $request): JsonResponse
    {
        Gate::authorize('create', SshKey::class);

        /** @var User $user */
        $user = $request->user();

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();
        $name = trim(Cast::string($validated['name'] ?? ''));
        $parsed = $request->parsedKey();

        try {
            /** @var SshKey $sshKey */
            $sshKey = DB::transaction(function () use ($user, $name, $parsed): SshKey {
                /** @var SshKey $created */
                $created = SshKey::query()->create([
                    'user_id' => $user->id,
                    'name' => $name,
                    'public_key' => $parsed->publicKey,
                    'fingerprint' => $parsed->fingerprint,
                ]);

                $this->auditLogger->record(new AuditEntry(
                    action: AuditAction::SshKeyCreated,
                    outcome: AuditOutcome::Success,
                    subject: $created,
                    tenantUserId: $user->id,
                    visibility: 'tenant',
                    context: [
                        'ssh_key_id' => $created->id,
                        'name' => $created->name,
                        'fingerprint' => $created->fingerprint,
                    ],
                ));

                return $created;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'public_key' => [Cast::string(__('messages.ssh_key.duplicate_fingerprint'))],
            ]);
        } catch (\Throwable $e) {
        }

        return response()->json([
            'message' => Cast::string(__('messages.ssh_key.created')),
            'ssh_key' => new SshKeyResource($sshKey),
        ], 201);
    }

    /**
     * Delete a tenant-owned SSH public key and its VM pivot associations.
     * @throws \Throwable
     */
    #[Delete('ssh-keys/{sshKey}', name: 'ssh-keys.destroy', middleware: ['auth:sanctum', 'active'])]
    public function destroy(Request $request, SshKey $sshKey): JsonResponse
    {
        Gate::authorize('delete', $sshKey);

        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $sshKey): void {
            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::SshKeyDeleted,
                outcome: AuditOutcome::Success,
                subject: $sshKey,
                tenantUserId: $user->id,
                visibility: 'tenant',
                context: [
                    'ssh_key_id' => $sshKey->id,
                    'name' => $sshKey->name,
                    'fingerprint' => $sshKey->fingerprint,
                ],
            ));

            $sshKey->delete();
        });

        return response()->json([
            'message' => Cast::string(__('messages.ssh_key.deleted')),
        ]);
    }
}
