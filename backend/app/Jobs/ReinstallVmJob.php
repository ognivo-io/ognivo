<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Storage\ReconcileInstanceStorageDevicesAction;
use App\Enums\NetworkStatus;
use App\Enums\QueueName;
use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Jobs\Concerns\InteractsWithHypervisorNetwork;
use App\Models\StorageVolumeAttachment;
use App\Models\VirtualMachine;
use App\Services\Access\AccessMaterialProvider;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Failed;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\Support\Cast;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Asynchronous job to reinstall a virtual machine or container via hypervisor,
 * recreating the instance from scratch while preserving IP allocations and networking.
 */
final class ReinstallVmJob implements ShouldQueue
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

    public function __construct(
        public readonly int $vmId,
        public readonly ?string $osImage = null,
    ) {
        $this->onQueue(QueueName::Heavy);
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
     * Execute the reinstallation workflow.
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
                Log::info(sprintf('Skipping ReinstallVmJob for missing VM #%d', $this->vmId));

                return;
            }

            Log::info(sprintf('Processing reinstallation step for VM #%d (%s)', $vm->id, $vm->name));

            // Return immediately if the VM is being deleted or has been deleted
            if ($vm->status->equals(Deleting::class, Deleted::class)) {
                return;
            }

            $meta = is_array($vm->metadata) ? $vm->metadata : [];
            $reinstallInProgress = ($meta['reinstall_in_progress'] ?? false) === true;

            // If reinstallation was already initiated and VM is Failed, stop processing
            if ($reinstallInProgress && $vm->status->equals(Failed::class)) {
                return;
            }

            // If reinstallation was already initiated and VM has finished reinstallation
            if ($reinstallInProgress && $vm->status->equals(Running::class) && $this->areAllRequestedNetworkFamiliesTerminal($vm)) {
                return;
            }

            $driver = $manager->driverForVm($vm);

            // Step 0: Initial run - detach custom volumes, delete existing hypervisor instance, update configs, and transition state
            if (! $reinstallInProgress) {
                $attachments = StorageVolumeAttachment::query()
                    ->where('virtual_machine_id', $vm->id)
                    ->where('status', StorageVolumeAttachmentStatus::Attached->value)
                    ->orderBy('storage_volume_id')
                    ->get();

                foreach ($attachments as $attachment) {
                    try {
                        $driver->detachCustomVolume($vm, $attachment->device_name);
                    } catch (Throwable $detachEx) {
                        Log::warning(sprintf('Best-effort volume detach warning during reinstall for VM #%d (%s): %s', $vm->id, $attachment->device_name, $detachEx->getMessage()));
                    }
                }

                try {
                    $deleted = $driver->deleteInstance($vm);
                } catch (Throwable $e) {
                    if ($this->isTransient($e)) {
                        throw $e;
                    }

                    $this->failVm($vm, $e->getMessage());

                    return;
                }

                if (! $deleted) {
                    $driverError = method_exists($driver, 'getLastError') ? $driver->getLastError() : null;
                    $reason = is_string($driverError) && $driverError !== ''
                        ? sprintf('Hypervisor rejected instance deletion during reinstall: %s', $driverError)
                        : 'Hypervisor rejected instance deletion during reinstall.';

                    $exception = new RuntimeException($reason);
                    if ($this->isTransient($exception)) {
                        throw $exception;
                    }

                    $this->failVm($vm, $reason);

                    return;
                }

                if ($this->osImage !== null && $this->osImage !== '') {
                    $vm->os_image = $this->osImage;
                }

                $meta = is_array($vm->metadata) ? $vm->metadata : [];
                $meta['reinstall_in_progress'] = true;
                unset($meta['observed_ips']);
                $vm->metadata = $meta;

                $vm->network_wait_started_at = null;
                $vm->ipv6_network_wait_started_at = null;
                $vm->network_status = NetworkStatus::Assigned;
                $vm->ipv6_network_status = ($vm->ipv6_address !== null || $vm->ipv6Allocation()->exists())
                    ? NetworkStatus::Assigned
                    : null;

                if (! $vm->status->equals(Provisioning::class)) {
                    $vm->status->transitionTo(Provisioning::class);
                }
                $vm->resources_held = false;

                $vm->save();
            }

            // Step 1: Create instance ONLY when the driver reports it does not exist ('Unknown')
            $lease->renew();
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
                        $this->failVm($vm, 'ACCESS_MATERIAL_EXPIRED');

                        return;
                    }
                }

                try {
                    $created = $driver->createInstance($vm);
                    if (! $created) {
                        $driverError = method_exists($driver, 'getLastError') ? $driver->getLastError() : null;
                        $reason = is_string($driverError) && $driverError !== ''
                            ? sprintf('Hypervisor rejected instance creation during reinstall: %s', $driverError)
                            : 'Hypervisor rejected instance creation during reinstall.';
                        $this->failVm($vm, $reason);

                        return;
                    }
                    $justCreated = true;
                    app(ReconcileInstanceStorageDevicesAction::class)->handle($vm, $vm->disk_gb);
                } catch (Throwable $e) {
                    if ($this->isTransient($e)) {
                        throw $e;
                    }

                    $this->failVm($vm, $e->getMessage());

                    return;
                }
            }

            // Step 2: Start instance only if it is not running
            $lease->renew();
            $vm->refresh();
            if ($vm->isSuspended()) {
                Log::info(sprintf('Skipping startInstance in ReinstallVmJob for administratively suspended VM #%d (%s).', $vm->id, $vm->name));
                $meta = is_array($vm->metadata) ? $vm->metadata : [];
                unset($meta['reinstall_in_progress']);
                $vm->metadata = $meta;
                if (! $vm->status->equals(Stopped::class, Failed::class, Deleting::class, Deleted::class) && $vm->status->canTransitionTo(Stopped::class)) {
                    $vm->status->transitionTo(Stopped::class);
                }
                $vm->save();

                return;
            }

            $status = $justCreated ? 'Stopped' : $driver->getInstanceStatus($vm);
            if ($status !== 'Running') {
                try {
                    $started = $driver->startInstance($vm);
                    if (! $started) {
                        $driverError = method_exists($driver, 'getLastError') ? $driver->getLastError() : null;
                        $reason = is_string($driverError) && $driverError !== ''
                            ? sprintf('Hypervisor rejected instance startup during reinstall: %s', $driverError)
                            : 'Hypervisor rejected instance startup during reinstall.';
                        $this->failVm($vm, $reason);

                        return;
                    }
                } catch (Throwable $e) {
                    if ($this->isTransient($e)) {
                        throw $e;
                    }

                    $this->failVm($vm, $e->getMessage());

                    return;
                }
            }

            // Step 3: await_network - check observed IP per family on instance state
            $lease->renew();
            $state = $driver->getInstanceState($vm);
            $ipv4Allocation = $vm->ipv4Allocation()->first();
            $ipv6Allocation = $vm->ipv6Allocation()->first();
            /** @var list<int> $allocationIds */
            $allocationIds = array_values(array_filter(
                [$ipv4Allocation?->id, $ipv6Allocation?->id],
                static fn (?int $id): bool => $id !== null,
            ));
            $observation = $this->evaluateNetworkObservation($vm, $allocationIds, $state);

            $this->applyNetworkObservation($vm, $observation);

            if ($observation['all_terminal']) {
                $this->completeReinstall($vm);
                $this->logCompletedNetworkObservation($vm, $observation, 'Reinstall');

                return;
            }

            if ($vm->isDirty()) {
                $vm->save();
            }

            $waitingElapsed = max($observation['ipv4']['elapsed'], $observation['ipv6']['elapsed']);
            Log::info(sprintf('VM #%d (%s) waiting for network during reinstall (%ds/%ds). Releasing for %ds.', $vm->id, $vm->name, $waitingElapsed, $observation['wait_limit'], $observation['poll_interval']));
            $this->release($observation['poll_interval']);
        } finally {
            $lease->release();
        }
    }

    /**
     * Clear the reinstall flag, transition the VM to Running, persist network/access statuses,
     * and dispatch guest access provisioning for the active credential revision.
     */
    private function completeReinstall(VirtualMachine $vm): void
    {
        $meta = is_array($vm->metadata) ? $vm->metadata : [];
        unset($meta['reinstall_in_progress']);
        $vm->metadata = $meta;
        if (! $vm->status->equals(Running::class)) {
            $vm->status->transitionTo(Running::class);
        }
        $vm->access_status = AccessStatus::Pending;
        $vm->save();

        $credentialRevision = $vm->credential_revision > 0 ? $vm->credential_revision : 1;
        $provisionId = $vm->latestAccessProvision()
            ->where('credential_revision', $credentialRevision)
            ->value('id');

        AccessProvisionJob::dispatch(
            $vm->id,
            Cast::intOrNull($provisionId),
            $credentialRevision,
        )->afterCommit();
    }

    /**
     * Mark VM as Failed with failure_reason in metadata WITHOUT releasing IP allocation.
     */
    protected function failVm(VirtualMachine $vm, string $reason): void
    {
        Log::error(sprintf(
            'ReinstallVmJob: Reinstallation failed for VM #%d (%s): %s',
            $vm->id,
            $vm->name,
            $reason
        ));

        try {
            $vm->refresh();
            $existingMeta = is_array($vm->metadata) ? $vm->metadata : [];
            unset($existingMeta['reinstall_in_progress']);
            $vm->metadata = array_merge($existingMeta, [
                'failure_reason' => $reason,
                'failed_at' => now()->toIso8601String(),
            ]);
            if (! $vm->status->equals(Failed::class)) {
                $vm->status->transitionTo(Failed::class);
            }
            $vm->save();
        } catch (Throwable $e) {
            Log::error(sprintf(
                'ReinstallVmJob: Failed to persist Failed state for VM #%d (%s): %s',
                $vm->id,
                $vm->name,
                $e->getMessage()
            ));
        }
    }

    /**
     * Handle a permanent job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error(sprintf(
            'ReinstallVmJob failed permanently for VM #%d [code=reinstall_job_failed, exception=%s]',
            $this->vmId,
            $exception !== null ? $exception::class : 'none',
        ));

        $vm = VirtualMachine::query()->find($this->vmId);
        if ($vm !== null) {
            $this->failVm($vm, 'Reinstallation job deadline or retries exceeded.');
        }
    }
}
