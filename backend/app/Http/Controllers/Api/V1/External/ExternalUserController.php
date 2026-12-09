<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\DTO\User\CreateUserDTO;
use App\DTO\User\UpdateUserDTO;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminUserResource;
use App\Models\User;
use App\Services\UserService;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\Put;

/**
 * Tenant user management endpoints exposed to authenticated external billing integrations.
 */
#[Prefix('external/users')]
#[Middleware(['service_token:required', 'throttle:service-token-api'])]
final class ExternalUserController extends Controller
{
    public function __construct(
        private readonly UserService $userService,
    ) {}

    /**
     * List tenant users with optional search and status filters.
     */
    #[Get('', name: 'external.users.index', middleware: ['token.ability:users:read'])]
    public function index(Request $request): JsonResponse
    {
        $filters = [
            'user_id' => $request->filled('user_id') ? $request->integer('user_id') : null,
            'status' => $request->filled('status') ? $request->string('status')->value() : null,
            'search' => $request->filled('search') ? $request->string('search')->value() : null,
        ];

        $perPage = max(1, min(100, $request->integer('per_page', 15)));
        $paginator = $this->userService->paginateAll($filters, $perPage);

        return response()->json([
            'data' => AdminUserResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Retrieve a single tenant user by ID.
     */
    #[Get('{user}', name: 'external.users.show', middleware: ['token.ability:users:read'])]
    public function show(User $user): JsonResponse
    {
        $user->loadMissing(['roles:id,name', 'quota', 'quotaGroup'])
            ->loadCount(UserService::workloadCountRelations());

        return response()->json([
            'data' => new AdminUserResource($user),
        ]);
    }

    /**
     * Create a new tenant user account (administrator creation is strictly forbidden).
     */
    #[Post('', name: 'external.users.store', middleware: ['token.ability:users:write'])]
    public function store(Request $request): JsonResponse
    {
        $requestedRole = strtolower(trim(Cast::string($request->input('role', 'customer'))));
        if ($requestedRole === 'admin') {
            return response()->json([
                'message' => 'External integrations cannot create administrator accounts.',
            ], 403);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['nullable', 'string', 'min:12', 'max:128'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive', 'pending'])],
            'quota_group_id' => ['nullable', 'integer', 'exists:quota_groups,id'],
        ]);

        $password = Cast::stringOrNull($validated['password'] ?? null) ?? Str::password(24);

        $user = $this->userService->create(CreateUserDTO::fromArray([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $password,
            'role' => 'customer',
            'status' => $validated['status'] ?? 'active',
            'quota_group_id' => $validated['quota_group_id'] ?? null,
        ]));

        return response()->json([
            'data' => new AdminUserResource($user),
        ], 201);
    }

    /**
     * Update an existing tenant user account (administrator accounts cannot be modified).
     */
    #[Put('{user}', name: 'external.users.update', middleware: ['token.ability:users:write'])]
    public function update(Request $request, User $user): JsonResponse
    {
        if ($user->hasRole('admin')) {
            return response()->json([
                'message' => 'External integrations cannot modify administrator accounts.',
            ], 403);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'quota_group_id' => ['sometimes', 'nullable', 'integer', 'exists:quota_groups,id'],
        ]);

        $updated = $this->userService->update($user, UpdateUserDTO::fromArray($validated));

        return response()->json([
            'data' => new AdminUserResource($updated),
        ]);
    }

    /**
     * Update a tenant user's status (active / suspended / inactive).
     */
    #[Post('{user}/status', name: 'external.users.status', middleware: ['token.ability:users:write'])]
    public function updateStatus(Request $request, User $user): JsonResponse
    {
        if ($user->hasRole('admin')) {
            return response()->json([
                'message' => 'External integrations cannot modify administrator accounts.',
            ], 403);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(['active', 'inactive', 'suspended'])],
        ]);

        $updated = $this->userService->updateStatus(null, $user, Cast::string($validated['status']));

        return response()->json([
            'data' => new AdminUserResource($updated),
        ]);
    }

    /**
     * Delete a tenant user account and its workloads.
     */
    #[Delete('{user}', name: 'external.users.destroy', middleware: ['token.ability:users:write'])]
    public function destroy(User $user): JsonResponse
    {
        if ($user->hasRole('admin')) {
            return response()->json([
                'message' => 'External integrations cannot delete administrator accounts.',
            ], 403);
        }

        $this->userService->delete(null, $user);

        return response()->json([
            'message' => 'User deletion scheduled successfully.',
        ]);
    }
}
