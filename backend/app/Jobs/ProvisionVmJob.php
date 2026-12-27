<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\QueueName;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Jobs\Concerns\InteractsWithHypervisorNetwork;
use App\Models\VirtualMachine;
use App\Services\Access\AccessMaterialProvider;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\Services\ProvisioningCompensator;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Failed;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\Support\Cast;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asynchronous job to provision a virtual machine or container via hypervisor,
 * tracking network verification and maintaining idempotent state transitions under lock.
 */
final class ProvisionVmJob implements ShouldQueue
{
    use InteractsWithHypervisorNetwork;
    use Queueable;

    /**
     * Unlimited retry attempts for non-blocking polling releases.
     */
    public int $tries = 0;

    /**
     * Stop only on genuine unhandled exceptions.
     */
    public int $maxExceptions = 3;

    /**
     * Timeout for heavy provisioning operations (seconds).
     */
    public int $timeout = 300;

    /**
     * Time-based expiration for job execution attempts configured via provisioning config.
     */
    public function retryUntil(): DateTimeInterface
    {
        $deadline = config('provisioning.job_deadline_seconds');

        return now()->addSeconds(is_numeric($deadline) ? (int) $deadline : 900);
    }

    /**
     * @var list<int>
     */
    public array $allocationIds = [];

    /**
     * @param  list<int>  $allocationIds
     */
    public function __construct(
        public readonly int $vmId,
        public readonly ?int $allocationId = null,
        array $allocationIds = [],
    ) {
        $this->allocationIds = $allocationIds;
        $this->onQueue(QueueName::Heavy);
    }

    /**
     * Resolve allocation IDs from either the dual-stack array or the legacy single allocationId.
     *
     * @return list<int>
     */
    public function resolveAllocationIds(): array
    {
        if ($this->allocationIds !== []) {
            return array_map('intval', $this->allocationIds);
        }

        return $this->allocationId !== null ? [$this->allocationId] : [];
    }

    /**
     * Get the middleware the job should pass through.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("vm:{$this->vmId}"))
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(360),
        ];
    }

    /**
     * Execute the provisioning workflow.
     */
    public function handle(HypervisorManager $manager): void
    {
        $lease = VmOperationLease::forVm($this->vmId);

        if (! $lease->acquire()) {
            $this->release(15);

            return;
        }

        try {
            $vm = VirtualMachine::query()->find($this->vmId);
            if ($vm === null) {
                Log::info(sprintf('Skipping ProvisionVmJob for missing VM #%d', $this->vmId));

                return;
            }

            Log::info(sprintf('Processing provisioning step for VM #%d (%s)', $vm->id, $vm->name));

            // Return immediately if the VM is already Failed, Deleting, or Deleted
            if ($vm->status->equals(Failed::class, Deleting::class, Deleted::class)) {
                return;
            }

            if ($vm->status->equals(Running::class) && $this->areAllRequestedNetworkFamiliesTerminal($vm)) {
                return;
            }

            $driver = $manager->driverForVm($vm);

            // Step 1: Create instance ONLY when the driver reports it does not exist ('Unknown')
            $status = $driver->getInstanceStatus($vm);
            $justCreated = false;
            if ($status === 'Unknown') {
                if ($vm->access_method === AccessMethod::CloudInit && $vm->guest_password_set) {
                    $materialProvider = app(AccessMaterialProvider::class);
                    $revision = (int) $vm->credential_revision;
                    $materialProvider->extendTtl($vm->id, $revision);

                    if ($materialProvider->getHashedPassword($vm->id, $revision) === null) {
                        $vm->access_status = AccessStatus::Failed;
                        $vm->access_error = 'ACCESS_MATERIAL_EXPIRED';
                        $vm->save();
                        ProvisioningCompensator::compensate($vm, 'ACCESS_MATERIAL_EXPIRED');

                        return;
                    }
                }

                try {
                    $created = $driver->createInstance($vm);
                    if (! $created) {
                        $driverError = method_exists($driver, 'getLastError') ? $driver->getLastError() : null;
                        $reason = is_string($driverError) && $driverError !== ''
                            ? sprintf('Hypervisor rejected instance creation: %s', $driverError)
                            : 'Hypervisor rejected instance creation.';
                        ProvisioningCompensator::compensate($vm, $reason);

                        return;
                    }
                    $justCreated = true;
                } catch (Throwable $e) {
                    if ($this->isTransient($e)) {
                        throw $e;
                    }

                    ProvisioningCompensator::compensate($vm, $e->getMessage());

                    return;
                }
            }

            // Step 2: Start instance only if it is not running
            $lease->renew();
            $vm->refresh();
            if ($vm->isSuspended()) {
                Log::info(sprintf('Skipping startInstance in ProvisionVmJob for administratively suspended VM #%d (%s).', $vm->id, $vm->name));
                if (! $vm->status->equals(Stopped::class, Failed::class, Deleting::class, Deleted::class) && $vm->status->canTransitionTo(Stopped::class)) {
                    $vm->status->transitionTo(Stopped::class);
                    $vm->save();
                }

                return;
            }

            $status = $justCreated ? 'Stopped' : $driver->getInstanceStatus($vm);
            if ($status !== 'Running') {
                try {
                    $started = $driver->startInstance($vm);
                    if (! $started) {
                        $driverError = method_exists($driver, 'getLastError') ? $driver->getLastError() : null;
                        $reason = is_string($driverError) && $driverError !== ''
                            ? sprintf('Hypervisor rejected instance startup: %s', $driverError)
                            : 'Hypervisor rejected instance startup.';
                        ProvisioningCompensator::compensate($vm, $reason);

                        return;
                    }
                } catch (Throwable $e) {
                    if ($this->isTransient($e)) {
                        throw $e;
                    }

                    ProvisioningCompensator::compensate($vm, $e->getMessage());

                    return;
                }
            }

            // Step 3: await_network - check observed IP per family on instance state
            $lease->renew();
            $state = $driver->getInstanceState($vm);
            $observation = $this->evaluateNetworkObservation($vm, $this->resolveAllocationIds(), $state);

            $this->applyNetworkObservation($vm, $observation);

            if ($observation['all_terminal']) {
                $this->completeProvisioning($vm);
                $this->logCompletedNetworkObservation($vm, $observation, 'Provisioning');

                return;
            }

            if ($vm->isDirty()) {
                $vm->save();
            }

            $waitingElapsed = max($observation['ipv4']['elapsed'], $observation['ipv6']['elapsed']);
            Log::info(sprintf('VM #%d (%s) waiting for network (%ds/%ds). Releasing for %ds.', $vm->id, $vm->name, $waitingElapsed, $observation['wait_limit'], $observation['poll_interval']));
            $this->release($observation['poll_interval']);
        } finally {
            $lease->release();
        }
    }

    /**
     * Transition the VM to Running, persist observed per-family network statuses,
     * and dispatch guest access provisioning on the initial transition to Running.
     */
    private function completeProvisioning(VirtualMachine $vm): void
    {
        $transitionedToRunning = false;

        if (! $vm->status->equals(Running::class)) {
            $vm->status->transitionTo(Running::class);
            $transitionedToRunning = true;

            if ($vm->access_status === null) {
                $vm->access_status = AccessStatus::Pending;
            }
        }

        $vm->save();

        if ($transitionedToRunning && $vm->access_status === AccessStatus::Pending) {
            $provisionId = Cast::intOrNull($vm->latestAccessProvision()->value('id'));
            $credentialRevision = $vm->credential_revision > 0 ? $vm->credential_revision : 1;

            AccessProvisionJob::dispatch($vm->id, $provisionId, $credentialRevision)->afterCommit();
        }
    }

    /**
     * Handle a permanent job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error(sprintf(
            'ProvisionVmJob failed permanently for VM #%d [code=provision_job_failed, exception=%s]',
            $this->vmId,
            $exception !== null ? $exception::class : 'none',
        ));

        $vm = VirtualMachine::query()->find($this->vmId);
        if ($vm !== null) {
            ProvisioningCompensator::compensate(
                $vm,
                'Provisioning job deadline or retries exceeded.',
            );
        }
    }
}
