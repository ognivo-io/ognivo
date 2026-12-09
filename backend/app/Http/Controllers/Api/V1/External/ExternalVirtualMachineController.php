<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\Actions\Vm\ProvisionInstanceAction;
use App\DTO\Vm\VmActionDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\External\ExternalPlanChangeRequest;
use App\Http\Requests\External\ExternalProvisionVmRequest;
use App\Http\Requests\Vm\CreateSnapshotRequest;
use App\Http\Requests\Vm\VmMetricsRequest;
use App\Http\Resources\VirtualMachineResource;
use App\Http\Resources\VmSnapshotResource;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Models\VpsPlan;
use App\Services\Access\VmAccessService;
use App\Services\Metrics\VmMetricsConfigService;
use App\Services\Metrics\VmMetricsQueryService;
use App\Services\VmLifecycleService;
use App\Services\VmSnapshotService;
use App\Services\Vps\VpsPlanChangeService;
use App\States\Vm\Deleted;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Virtual machine provisioning, lifecycle, snapshot, and metrics endpoints for external integrations.
 */
#[Prefix('external/vms')]
#[Middleware(['service_token:required', 'throttle:service-token-api'])]
final class ExternalVirtualMachineController extends Controller
{
    public function __construct(
        private readonly ProvisionInstanceAction $provisionInstanceAction,
        private readonly VmLifecycleService $lifecycleService,
        private readonly VpsPlanChangeService $planChangeService,
        private readonly VmAccessService $accessService,
        private readonly VmSnapshotService $snapshotService,
        private readonly VmMetricsConfigService $metricsConfig,
        private readonly VmMetricsQueryService $metricsQuery,
    ) {}

    /**
     * List virtual machines across tenants or filtered by user_id/status.
     */
    #[Get('', name: 'external.vms.index', middleware: ['token.ability:vms:read'])]
    public function index(Request $request): JsonResponse
    {
        $query = VirtualMachine::with([
            'host',
            'primaryAllocation.pool',
            'ipv4Allocation.pool',
            'ipv6Allocation.pool',
            'user:id,name,email',
            'image',
        ])->where('status', '!=', Deleted::$name);

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->value());
        }

        $perPage = max(1, min(100, $request->integer('per_page', 15)));
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'data' => VirtualMachineResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Provision a new virtual machine or container for a specified tenant user.
     */
    #[Post('', name: 'external.vms.store', middleware: ['token.ability:vms:provision', 'idempotency:redact=generated_password'])]
    public function store(ExternalProvisionVmRequest $request): JsonResponse
    {
        /** @var User $targetUser */
        $targetUser = User::query()->findOrFail($request->integer('user_id'));
        $provisioned = $this->provisionInstanceAction->handle($targetUser, $request->toDTO());

        $payload = [
            'message' => Cast::string(__('messages.vm.provisioning_started')),
            'virtual_machine' => new VirtualMachineResource($provisioned->instance),
        ];

        if ($provisioned->generatedPassword !== null) {
            $payload['generated_password'] = $provisioned->generatedPassword;

            return response()->json($payload, 202)->header('Cache-Control', 'no-store');
        }

        return response()->json($payload, 202);
    }

    /**
     * Retrieve details of a specific virtual machine.
     */
    #[Get('{virtualMachine}', name: 'external.vms.show', middleware: ['token.ability:vms:read'])]
    public function show(VirtualMachine $virtualMachine): JsonResponse
    {
        $virtualMachine->loadMissing([
            'host',
            'primaryAllocation.pool',
            'ipv4Allocation.pool',
            'ipv6Allocation.pool',
            'user:id,name,email',
            'image',
        ]);

        return response()->json([
            'data' => new VirtualMachineResource($virtualMachine),
        ]);
    }

    /**
     * Execute a lifecycle action (start, stop, restart, suspend, delete, reinstall) on a virtual machine.
     */
    #[Post('{virtualMachine}/action', name: 'external.vms.action', middleware: ['token.ability:vms:lifecycle', 'throttle:vm-actions', 'idempotency:redact=generated_password'])]
    public function action(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['start', 'stop', 'restart', 'suspend', 'delete', 'reinstall'])],
            'force' => ['nullable', 'boolean'],
            'os_image' => ['nullable', 'string', 'max:255', Rule::exists('images', 'name')->where('enabled', true)],
            'password_mode' => ['sometimes', 'nullable', 'string', Rule::in(['generate', 'custom', 'none'])],
            'password' => ['required_if:password_mode,custom', 'nullable', 'string', 'min:12', 'max:128'],
        ]);

        $dto = VmActionDTO::fromArray($validated);

        $generatedPassword = $this->lifecycleService->handleActionRequestWithResult(
            vm: $virtualMachine,
            action: $dto->action,
            force: $dto->force,
            user: $virtualMachine->user,
            dto: $dto,
            authorizedByServiceToken: true,
        );

        $payload = [
            'message' => Cast::string(__('messages.vm.action_dispatched', ['action' => $dto->action])),
            'virtual_machine' => new VirtualMachineResource($virtualMachine->fresh() ?? $virtualMachine),
        ];

        if ($generatedPassword !== null) {
            $payload['generated_password'] = $generatedPassword;

            return response()->json($payload, 202)->header('Cache-Control', 'no-store');
        }

        return response()->json($payload, 202);
    }

    /**
     * Request a VPS plan upgrade or downgrade for a virtual machine.
     */
    #[Post('{virtualMachine}/plan-change', name: 'external.vms.plan_change', middleware: ['token.ability:vms:plan_change'])]
    public function planChange(ExternalPlanChangeRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        /** @var VpsPlan $plan */
        $plan = VpsPlan::with('currentVersion')->findOrFail($request->integer('vps_plan_id'));
        $targetVersion = $plan->currentVersion;

        if ($targetVersion === null) {
            return response()->json([
                'message' => 'Selected VPS plan does not have a published version.',
            ], 422);
        }

        /** @var User $owner */
        $owner = $virtualMachine->user;
        $change = $this->planChangeService->request($virtualMachine, $targetVersion, $owner, isAdmin: true);

        return response()->json([
            'data' => $change,
        ], 202);
    }

    /**
     * Reset the guest OS password for a running virtual machine or container.
     */
    #[Post('{virtualMachine}/access/password', name: 'external.vms.access.password', middleware: ['token.ability:vms:access', 'throttle:vm-access-password-reset', 'idempotency:redact=generated_password'])]
    public function resetPassword(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'password_mode' => ['sometimes', 'nullable', 'string', Rule::in(['generate', 'custom'])],
            'password' => ['required_if:password_mode,custom', 'nullable', 'string', 'min:12', 'max:128'],
        ]);

        $passwordMode = Cast::string($validated['password_mode'] ?? 'generate');
        $rawPassword = $validated['password'] ?? null;
        $customPassword = is_string($rawPassword) && $rawPassword !== '' ? $rawPassword : null;

        ['vm' => $vm, 'generated_password' => $generatedPassword] = $this->accessService->resetPassword(
            $virtualMachine,
            $passwordMode,
            $customPassword,
        );

        $payload = [
            'message' => Cast::string(__('messages.vm.password_reset_succeeded')),
            'virtual_machine' => new VirtualMachineResource($vm),
        ];

        if ($generatedPassword !== null) {
            $payload['generated_password'] = $generatedPassword;

            return response()->json($payload, 200)->header('Cache-Control', 'no-store');
        }

        return response()->json($payload, 200);
    }

    /**
     * List snapshots for a virtual machine.
     */
    #[Get('{virtualMachine}/snapshots', name: 'external.vms.snapshots.index', middleware: ['token.ability:snapshots:read'])]
    public function snapshots(VirtualMachine $virtualMachine): JsonResponse
    {
        $snapshots = $virtualMachine->snapshots()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => VmSnapshotResource::collection($snapshots),
        ]);
    }

    /**
     * Create a manual snapshot for a virtual machine.
     */
    #[Post('{virtualMachine}/snapshots', name: 'external.vms.snapshots.store', middleware: ['token.ability:snapshots:write', 'throttle:vm-actions'])]
    public function storeSnapshot(CreateSnapshotRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $snapshot = $this->snapshotService->create($virtualMachine, $request->toDTO()->name);

        return response()->json([
            'data' => new VmSnapshotResource($snapshot),
        ], 202);
    }

    /**
     * Restore a virtual machine snapshot.
     */
    #[Post('{virtualMachine}/snapshots/{snapshot}/restore', name: 'external.vms.snapshots.restore', middleware: ['token.ability:snapshots:write', 'throttle:vm-actions'])]
    public function restoreSnapshot(VirtualMachine $virtualMachine, VmSnapshot $snapshot): JsonResponse
    {
        if ($snapshot->virtual_machine_id !== $virtualMachine->id) {
            abort(404);
        }

        $restored = $this->snapshotService->restore($virtualMachine, $snapshot);

        return response()->json([
            'data' => new VmSnapshotResource($restored),
        ], 202);
    }

    /**
     * Delete a virtual machine snapshot.
     */
    #[Delete('{virtualMachine}/snapshots/{snapshot}', name: 'external.vms.snapshots.destroy', middleware: ['token.ability:snapshots:write'])]
    public function destroySnapshot(VirtualMachine $virtualMachine, VmSnapshot $snapshot): JsonResponse
    {
        if ($snapshot->virtual_machine_id !== $virtualMachine->id) {
            abort(404);
        }

        $this->snapshotService->delete($virtualMachine, $snapshot);

        return response()->json([
            'message' => 'Snapshot deletion scheduled.',
        ], 202);
    }

    /**
     * Retrieve historical telemetry metrics for a virtual machine.
     */
    #[Get('{virtualMachine}/metrics', name: 'external.vms.metrics', middleware: ['token.ability:metrics:read', 'throttle:vm-metrics'])]
    public function metrics(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        if (! $this->metricsConfig->isEnabled()) {
            return response()->json([
                'message' => 'Instance metrics collection and viewing are currently disabled.',
                'code' => 'metrics_disabled',
            ], 503);
        }

        $validated = VmMetricsRequest::validateQuery($request, $this->metricsConfig);
        $range = $validated['range'];
        $metrics = $validated['metrics'];
        $maxPoints = $validated['max_points'];

        $cacheKey = sprintf('vm-metrics:%d:%s:%s:%d', $virtualMachine->id, $range, implode(',', $metrics), $maxPoints);
        $ttlSeconds = match ($range) {
            '1h', '6h' => $this->metricsConfig->intervalSeconds(),
            '24h' => 300,
            default => 3600,
        };
        /** @var array<string, mixed> $payload */
        $payload = Cache::remember(
            $cacheKey,
            $ttlSeconds,
            fn (): array => $this->metricsQuery->query($virtualMachine, $range, $metrics, $maxPoints),
        );

        return response()->json($payload);
    }
}
