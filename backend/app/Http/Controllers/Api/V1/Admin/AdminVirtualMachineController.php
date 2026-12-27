<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Vm\SuspendVmAction;
use App\Actions\Vm\UnsuspendVmAction;
use App\Enums\SuspensionSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminSuspendVmRequest;
use App\Http\Requests\Admin\AdminUnsuspendVmRequest;
use App\Http\Requests\Admin\ConfirmVmDeletionRequest;
use App\Http\Resources\VirtualMachineResource;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\VmLifecycleService;
use App\States\Vm\Running;
use App\States\Vm\Suspended;
use Illuminate\Http\JsonResponse;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Administrative endpoints for explicit virtual machine lifecycle confirmation and suspension locks.
 */
#[Prefix('admin/vms')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class AdminVirtualMachineController extends Controller
{
    public function __construct(
        private readonly VmLifecycleService $lifecycleService,
    ) {}

    /**
     * Explicitly confirm that a failed VM with held resources is absent on the hypervisor
     * and release its IP allocations and compute capacity.
     */
    #[Post('{virtualMachine}/confirm-deletion', name: 'admin.vms.confirm-deletion', middleware: ['throttle:vm-actions'])]
    public function confirmDeletion(ConfirmVmDeletionRequest $request, VirtualMachine $virtualMachine): VirtualMachineResource
    {
        /** @var User $admin */
        $admin = $request->user();
        $reason = $request->string('reason')->trim()->value();

        $confirmed = $this->lifecycleService->confirmDeletionByAdmin($virtualMachine, $admin, $reason);

        return new VirtualMachineResource($confirmed);
    }

    /**
     * Administratively suspend (lock) a virtual machine and stop it asynchronously if active.
     */
    #[Post('{virtualMachine}/suspend', name: 'admin.vms.suspend', middleware: ['throttle:vm-actions'])]
    public function suspend(
        AdminSuspendVmRequest $request,
        VirtualMachine $virtualMachine,
        SuspendVmAction $suspendAction,
    ): JsonResponse {
        /** @var User $admin */
        $admin = $request->user();
        $wasActive = $virtualMachine->status->equals(Running::class, Suspended::class);

        $vm = $suspendAction->handle(
            $virtualMachine,
            $request->toDTO($admin->id, SuspensionSource::Admin),
        );

        return response()->json([
            'message' => __('messages.vm.suspended_successfully'),
            'virtual_machine' => new VirtualMachineResource($vm),
        ], $wasActive ? 202 : 200);
    }

    /**
     * Lift an administrative (or explicitly overridden external) suspension lock without starting the VM.
     */
    #[Post('{virtualMachine}/unsuspend', name: 'admin.vms.unsuspend', middleware: ['throttle:vm-actions'])]
    public function unsuspend(
        AdminUnsuspendVmRequest $request,
        VirtualMachine $virtualMachine,
        UnsuspendVmAction $unsuspendAction,
    ): JsonResponse {
        /** @var User $admin */
        $admin = $request->user();

        $vm = $unsuspendAction->handle($virtualMachine, SuspensionSource::Admin, $admin, $request->scope());

        return response()->json([
            'message' => __('messages.vm.unsuspended_successfully'),
            'virtual_machine' => new VirtualMachineResource($vm),
        ], 200);
    }
}
