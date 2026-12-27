<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\DTO\User\UserFilterDTO;
use App\Enums\SuspensionSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\External\ExternalCreateUserRequest;
use App\Http\Requests\External\ExternalUpdateUserRequest;
use App\Http\Requests\External\ExternalUpdateUserStatusRequest;
use App\Http\Resources\AdminUserResource;
use App\Models\User;
use App\Queries\User\LoadAdminUserDetailQuery;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        private readonly LoadAdminUserDetailQuery $loadUserDetail,
    ) {}

    /**
     * List tenant users with optional search and status filters.
     */
    #[Get('', name: 'external.users.index', middleware: ['token.ability:users:read'])]
    public function index(Request $request): JsonResponse
    {
        $filter = UserFilterDTO::fromRequest($request);
        $paginator = $this->userService->paginateAll($filter->toFilterArray(), $filter->perPage);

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
        return response()->json([
            'data' => new AdminUserResource($this->loadUserDetail->handle($user)),
        ]);
    }

    /**
     * Create a new tenant user account (administrator creation is strictly forbidden).
     */
    #[Post('', name: 'external.users.store', middleware: ['token.ability:users:write'])]
    public function store(ExternalCreateUserRequest $request): JsonResponse
    {
        $user = $this->userService->create($request->toDTO());

        return response()->json([
            'data' => new AdminUserResource($user),
        ], 201);
    }

    /**
     * Update an existing tenant user account (administrator accounts cannot be modified).
     */
    #[Put('{user}', name: 'external.users.update', middleware: ['token.ability:users:write'])]
    public function update(ExternalUpdateUserRequest $request, User $user): JsonResponse
    {
        $updated = $this->userService->update($user, $request->toDTO(), null, SuspensionSource::External);

        return response()->json([
            'data' => new AdminUserResource($updated),
        ]);
    }

    /**
     * Update a tenant user's status (active / suspended / inactive).
     */
    #[Post('{user}/status', name: 'external.users.status', middleware: ['token.ability:users:write'])]
    public function updateStatus(ExternalUpdateUserStatusRequest $request, User $user): JsonResponse
    {
        $updated = $this->userService->updateStatus(
            null,
            $user,
            $request->status(),
            $request->reason(),
            $request->note(),
            SuspensionSource::External,
        );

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
