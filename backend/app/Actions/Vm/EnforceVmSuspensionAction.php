<?php

declare(strict_types=1);

namespace App\Actions\Vm;

use App\Events\Instance\InstanceStopped;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Failed;
use App\States\Vm\Provisioning;
use App\States\Vm\Stopped;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Enforce an active administrative suspension lock by stopping the instance on its hypervisor.
 */
final readonly class EnforceVmSuspensionAction
{
    public function __construct(
        private HypervisorManager $hypervisorManager,
    ) {}

    /**
     * Returns true when enforcement finished (or was skipped), false when the VM operation lease is busy.
     */
    public function handle(int $vmId, bool $force = false): bool
    {
        $lease = VmOperationLease::forVm($vmId);

        if (! $lease->acquire()) {
            return false;
        }

        try {
            $vm = VirtualMachine::query()->with('host')->find($vmId);

            if ($this->shouldSkip($vm)) {
                return true;
            }

            /** @var VirtualMachine $targetVm */
            $targetVm = $vm;
            $this->stopOnHypervisor($targetVm, $force);
            $this->transitionToStopped($targetVm);

            return true;
        } finally {
            $lease->release();
        }
    }

    private function shouldSkip(?VirtualMachine $vm): bool
    {
        if ($vm === null || ! $vm->isSuspended()) {
            return true;
        }

        return $vm->status->equals(
            Stopped::class,
            Deleted::class,
            Deleting::class,
            Failed::class,
            Provisioning::class,
        );
    }

    private function stopOnHypervisor(VirtualMachine $vm, bool $force): void
    {
        $driver = $this->hypervisorManager->driverForVm($vm);

        if ($force) {
            $stopped = $driver->stopInstance($vm, true);
            if (! $stopped) {
                throw new RuntimeException(sprintf('Hypervisor failed to force-stop suspended VM #%d.', $vm->id));
            }

            return;
        }

        try {
            if ($driver->stopInstance($vm, false)) {
                return;
            }
        } catch (Throwable) {
            // Fall back to a forced stop when graceful shutdown fails.
        }

        if (! $driver->stopInstance($vm, true)) {
            throw new RuntimeException(sprintf('Hypervisor failed to stop suspended VM #%d even with force fallback.', $vm->id));
        }
    }

    private function transitionToStopped(VirtualMachine $vm): void
    {
        DB::transaction(function () use ($vm): void {
            if (! $vm->status->equals(Stopped::class)) {
                $vm->status->transitionTo(Stopped::class);
                $vm->save();
            }

            event(new InstanceStopped($vm->id, $vm->name));
        });
    }
}
