<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\Actions\Vm\ProvisionInstanceAction;
use App\Actions\Vm\RequestExternalVmPlanChangeAction;
use App\Actions\Vm\SuspendVmAction;
use App\Actions\Vm\UnsuspendVmAction;
use App\DTO\Vm\ExternalVmFilterDTO;
use App\Enums\SuspensionSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\External\ExternalPlanChangeRequest;
use App\Http\Requests\External\ExternalProvisionVmRequest;
use App\Http\Requests\External\ExternalResetVmPasswordRequest;
use App\Http\Requests\External\ExternalSuspendVmRequest;
use App\Http\Requests\External\ExternalVmActionRequest;
use App\Http\Resources\VirtualMachineResource;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Queries\Vm\PaginateExternalVmsQuery;
use App\Services\Access\VmAccessService;
use App\Services\VmLifecycleService;
use App\States\Vm\Running;
use App\States\Vm\Suspended;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Virtual machine provisioning, lifecycle, plan-change, and access endpoints for external billing integrations.
 */
#[Prefix('external/vms')]
#[Middleware(['service_token:required', 'throttle:service-token-api'])]
final class ExternalVirtualMachineController extends Controller
{
    public function __construct(
        private readonly ProvisionInstanceAction $provisionInstanceAction,
        private readonly VmLifecycleService $lifecycleService,
        private readonly RequestExternalVmPlanChangeAction $planChangeAction,
        private readonly VmAccessService $accessService,
        private readonly PaginateExternalVmsQuery $paginateVms,
    ) {}

    /**
     * List virtual machines across tenants or filtered by user_id/status.
     */
    #[Get('', name: 'external.vms.index', middleware: ['token.ability:vms:read'])]
    public function index(Request $request): JsonResponse
    {
        $paginator = $this->paginateVms->handle(ExternalVmFilterDTO::fromRequest($request));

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

        return $this->secretJsonResponse(
            message: Cast::string(__('messages.vm.provisioning_started')),
            vm: $provisioned->instance,
            generatedPassword: $provisioned->generatedPassword,
            status: 202,
        );
    }

    /**
     * Retrieve details of a specific virtual machine.
     */
    #[Get('{virtualMachine}', name: 'external.vms.show', middleware: ['token.ability:vms:read'])]
    public function show(VirtualMachine $virtualMachine): JsonResponse
    {
        return response()->json([
            'data' => new VirtualMachineResource($this->paginateVms->loadDetail($virtualMachine)),
        ]);
    }

    /**
     * Execute a lifecycle action (start, stop, restart, suspend, delete, reinstall) on a virtual machine.
     */
    #[Post('{virtualMachine}/action', name: 'external.vms.action', middleware: ['token.ability:vms:lifecycle', 'throttle:vm-actions', 'idempotency:redact=generated_password'])]
    public function action(ExternalVmActionRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $dto = $request->toDTO();

        $generatedPassword = $this->lifecycleService->handleActionRequestWithResult(
            vm: $virtualMachine,
            action: $dto->action,
            force: $dto->force,
            user: $virtualMachine->user,
            dto: $dto,
            authorizedByServiceToken: true,
        );

        return $this->secretJsonResponse(
            message: Cast::string(__('messages.vm.action_dispatched', ['action' => $dto->action])),
            vm: $virtualMachine->fresh() ?? $virtualMachine,
            generatedPassword: $generatedPassword,
            status: 202,
        );
    }

    /**
     * Administratively suspend (lock) a virtual machine on behalf of an external billing integration.
     */
    #[Post('{virtualMachine}/suspend', name: 'external.vms.suspend', middleware: ['token.ability:vms:lifecycle', 'throttle:vm-actions', 'idempotency'])]
    public function suspend(
        ExternalSuspendVmRequest $request,
        VirtualMachine $virtualMachine,
        SuspendVmAction $suspendAction,
    ): JsonResponse {
        $wasActive = $virtualMachine->status->equals(Running::class, Suspended::class);

        $vm = $suspendAction->handle(
            $virtualMachine,
            $request->toDTO(null, SuspensionSource::External),
        );

        return response()->json([
            'message' => __('messages.vm.suspended_successfully'),
            'virtual_machine' => new VirtualMachineResource($vm),
        ], $wasActive ? 202 : 200);
    }

    /**
     * Lift a non-admin administrative suspension lock from a virtual machine without starting it.
     */
    #[Post('{virtualMachine}/unsuspend', name: 'external.vms.unsuspend', middleware: ['token.ability:vms:lifecycle', 'throttle:vm-actions', 'idempotency'])]
    public function unsuspend(
        VirtualMachine $virtualMachine,
        UnsuspendVmAction $unsuspendAction,
    ): JsonResponse {
        $vm = $unsuspendAction->handle($virtualMachine, SuspensionSource::External, null);

        return response()->json([
            'message' => __('messages.vm.unsuspended_successfully'),
            'virtual_machine' => new VirtualMachineResource($vm),
        ], 200);
    }

    /**
     * Request a VPS plan upgrade or downgrade for a virtual machine.
     */
    #[Post('{virtualMachine}/plan-change', name: 'external.vms.plan_change', middleware: ['token.ability:vms:plan_change'])]
    public function planChange(ExternalPlanChangeRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $change = $this->planChangeAction->handle($virtualMachine, $request->integer('vps_plan_id'));

        if ($change === null) {
            return response()->json([
                'message' => 'Selected VPS plan does not have a published version.',
            ], 422);
        }

        return response()->json([
            'data' => $change,
        ], 202);
    }

    /**
     * Reset the guest OS password for a running virtual machine or container.
     */
    #[Post('{virtualMachine}/access/password', name: 'external.vms.access.password', middleware: ['token.ability:vms:access', 'throttle:vm-access-password-reset', 'idempotency:redact=generated_password'])]
    public function resetPassword(ExternalResetVmPasswordRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $dto = $request->toDTO();

        ['vm' => $vm, 'generated_password' => $generatedPassword] = $this->accessService->resetPassword(
            $virtualMachine,
            $dto->passwordMode,
            $dto->password,
        );

        return $this->secretJsonResponse(
            message: Cast::string(__('messages.vm.password_reset_succeeded')),
            vm: $vm,
            generatedPassword: $generatedPassword,
            status: 200,
        );
    }

    private function secretJsonResponse(string $message, VirtualMachine $vm, ?string $generatedPassword, int $status): JsonResponse
    {
        $payload = [
            'message' => $message,
            'virtual_machine' => new VirtualMachineResource($vm),
        ];

        if ($generatedPassword !== null) {
            $payload['generated_password'] = $generatedPassword;

            return response()->json($payload, $status)->header('Cache-Control', 'no-store');
        }

        return response()->json($payload, $status);
    }
}
