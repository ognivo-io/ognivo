<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConfirmVmDeletionRequest;
use App\Http\Resources\VirtualMachineResource;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\VmLifecycleService;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Administrative endpoints for explicit virtual machine lifecycle confirmation.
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
}
