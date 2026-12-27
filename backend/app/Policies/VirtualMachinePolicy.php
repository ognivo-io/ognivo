<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\VirtualMachine;
use Illuminate\Auth\Access\Response;

/**
 * Eloquent authorization policy for Virtual Machines and LXC Containers.
 */
final class VirtualMachinePolicy
{
    /**
     * Determine whether the user can view the virtual machine details.
     */
    public function view(User $user, VirtualMachine $vm): Response
    {
        if ($user->hasRole('admin') || $vm->user_id === $user->id) {
            return Response::allow();
        }

        $msg = __('messages.vm.unauthorized_access');

        return Response::deny(
            is_string($msg) ? $msg : 'Unauthorized access.'
        );
    }

    /**
     * Determine whether the user can execute lifecycle actions (start, stop, restart, delete).
     */
    public function executeAction(User $user, VirtualMachine $vm): Response
    {
        if (! $user->hasRole('admin') && $vm->user_id === $user->id && $vm->isSuspended()) {
            $msg = __('messages.vm.administratively_suspended');

            return Response::deny(
                is_string($msg) ? $msg : 'This virtual machine is administratively suspended.'
            );
        }

        if ($user->hasRole('admin') || $vm->user_id === $user->id) {
            return Response::allow();
        }

        $msg = __('messages.vm.unauthorized_access');

        return Response::deny(
            is_string($msg) ? $msg : 'Unauthorized access.'
        );
    }

    /**
     * Determine whether the user can preview or request a plan change for the virtual machine.
     */
    public function changePlan(User $user, VirtualMachine $vm): Response
    {
        return $this->executeAction($user, $vm);
    }

    /**
     * Determine whether the user can access the interactive web console.
     *
     * Privacy constraint: Workload owners (including administrators for their own instances)
     * are permitted access, while administrators remain strictly forbidden from other
     * tenants' guest consoles.
     */
    public function viewConsole(User $user, VirtualMachine $vm): Response
    {
        if ($vm->user_id === $user->id) {
            if ($vm->isSuspended()) {
                $msg = __('messages.vm.administratively_suspended');

                return Response::deny(
                    is_string($msg) ? $msg : 'This virtual machine is administratively suspended.'
                );
            }

            return Response::allow();
        }

        if ($user->hasRole('admin')) {
            $msg = __('messages.vm.console_access_forbidden');

            return Response::deny(
                is_string($msg) ? $msg : 'Console access is restricted to the workload owner only. Administrators are denied guest access.'
            );
        }

        $msg = __('messages.vm.unauthorized_access');

        return Response::deny(
            is_string($msg) ? $msg : 'Unauthorized access.'
        );
    }
}
