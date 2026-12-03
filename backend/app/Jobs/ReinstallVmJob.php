<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\NetworkStatus;
use App\Enums\QueueName;
use App\Jobs\Concerns\InteractsWithHypervisorNetwork;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Failed;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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

    /**
     * @param  array<string, mixed>|string|null  $cloudInit
     */
    public function __construct(
        public readonly VirtualMachine $vm,
        public readonly ?string $osImage = null,
        public readonly array|string|null $cloudInit = null,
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
            (new WithoutOverlapping("vm:{$this->vm->id}"))
                ->releaseAfter(10)
                ->expireAfter(300),
        ];
    }

    /**
     * Execute the reinstallation workflow.
     */
    public function handle(HypervisorManager $manager): void
    {
        Log::info(sprintf('Processing reinstallation step for VM #%d (%s)', $this->vm->id, $this->vm->name));

        $lock = Cache::lock("vm:{$this->vm->id}", 30);

        $lock->block(10, function () use ($manager): void {
            $this->vm->refresh();

            // Return immediately if the VM is being deleted or has been deleted
            if ($this->vm->status->equals(Deleting::class, Deleted::class)) {
                return;
            }

            $meta = is_array($this->vm->metadata) ? $this->vm->metadata : [];
            $reinstallInProgress = ($meta['reinstall_in_progress'] ?? false) === true;

            // If reinstallation was already initiated and VM is Failed, stop processing
            if ($reinstallInProgress && $this->vm->status->equals(Failed::class)) {
                return;
            }

            // If reinstallation was already initiated and VM has finished reinstallation
            if ($reinstallInProgress && $this->vm->status->equals(Running::class) && $this->areAllRequestedNetworkFamiliesTerminal($this->vm)) {
                return;
            }

            $driver = $manager->driverForVm($this->vm);

            // Step 0: Initial run - delete existing hypervisor instance, update configs, and transition state
            if (! $reinstallInProgress) {
                try {
                    $driver->deleteInstance($this->vm);
                } catch (Throwable $e) {
                    if ($this->isTransient($e)) {
                        throw $e;
                    }

                    Log::warning(sprintf(
                        'ReinstallVmJob: deleteInstance ignored error for VM #%d (%s): %s',
                        $this->vm->id,
                        $this->vm->name,
                        $e->getMessage()
                    ));
                }

                if ($this->osImage !== null && $this->osImage !== '') {
                    $this->vm->os_image = $this->osImage;
                }

                if ($this->cloudInit !== null) {
                    if (is_array($this->cloudInit)) {
                        $this->vm->cloud_init = $this->cloudInit;
                    } else {
                        /** @var mixed $decoded */
                        $decoded = json_decode($this->cloudInit, true);
                        /** @var array<string, mixed> $cloudInitData */
                        $cloudInitData = is_array($decoded) ? $decoded : ['user-data' => $this->cloudInit];
                        $this->vm->cloud_init = $cloudInitData;
                    }
                }

                $meta = is_array($this->vm->metadata) ? $this->vm->metadata : [];
                $meta['reinstall_in_progress'] = true;
                $this->vm->metadata = $meta;

                $this->vm->network_wait_started_at = null;
                $this->vm->ipv6_network_wait_started_at = null;
                $this->vm->network_status = NetworkStatus::Assigned;
                $this->vm->ipv6_network_status = ($this->vm->ipv6_address !== null || $this->vm->ipv6Allocation()->exists())
                    ? NetworkStatus::Assigned
                    : null;

                if (! $this->vm->status->equals(Provisioning::class)) {
                    $this->vm->status->transitionTo(Provisioning::class);
                }

                $this->vm->save();
            }

            // Step 1: Create instance ONLY when the driver reports it does not exist ('Unknown')
            $status = $driver->getInstanceStatus($this->vm);
            $justCreated = false;
            if ($status === 'Unknown') {
                try {
                    $created = $driver->createInstance($this->vm);
                    if (! $created) {
                        $driverError = method_exists($driver, 'getLastError') ? $driver->getLastError() : null;
                        $reason = is_string($driverError) && $driverError !== ''
                            ? sprintf('Hypervisor rejected instance creation during reinstall: %s', $driverError)
                            : 'Hypervisor rejected instance creation during reinstall.';
                        $this->failVm($reason);

                        return;
                    }
                    $justCreated = true;
                } catch (Throwable $e) {
                    if ($this->isTransient($e)) {
                        throw $e;
                    }

                    $this->failVm($e->getMessage());

                    return;
                }
            }

            // Step 2: Start instance only if it is not running
            $status = $justCreated ? 'Stopped' : $driver->getInstanceStatus($this->vm);
            if ($status !== 'Running') {
                try {
                    $started = $driver->startInstance($this->vm);
                    if (! $started) {
                        $driverError = method_exists($driver, 'getLastError') ? $driver->getLastError() : null;
                        $reason = is_string($driverError) && $driverError !== ''
                            ? sprintf('Hypervisor rejected instance startup during reinstall: %s', $driverError)
                            : 'Hypervisor rejected instance startup during reinstall.';
                        $this->failVm($reason);

                        return;
                    }
                } catch (Throwable $e) {
                    if ($this->isTransient($e)) {
                        throw $e;
                    }

                    $this->failVm($e->getMessage());

                    return;
                }
            }

            // Step 3: await_network - check observed IP per family on instance state
            $state = $driver->getInstanceState($this->vm);
            $ipv4Allocation = $this->vm->ipv4Allocation()->first();
            $ipv6Allocation = $this->vm->ipv6Allocation()->first();
            /** @var list<int> $allocationIds */
            $allocationIds = array_values(array_filter(
                [$ipv4Allocation?->id, $ipv6Allocation?->id],
                static fn (?int $id): bool => $id !== null,
            ));
            $observation = $this->evaluateNetworkObservation($this->vm, $allocationIds, $state);

            $this->applyNetworkObservation($this->vm, $observation);

            if ($observation['all_terminal']) {
                $this->completeReinstall();
                $this->logCompletedNetworkObservation($this->vm, $observation, 'Reinstall');

                return;
            }

            if ($this->vm->isDirty()) {
                $this->vm->save();
            }

            $waitingElapsed = max($observation['ipv4']['elapsed'], $observation['ipv6']['elapsed']);
            Log::info(sprintf('VM #%d (%s) waiting for network during reinstall (%ds/%ds). Releasing for %ds.', $this->vm->id, $this->vm->name, $waitingElapsed, $observation['wait_limit'], $observation['poll_interval']));
            $this->release($observation['poll_interval']);
        });
    }

    /**
     * Clear the reinstall flag, transition the VM to Running, and persist per-family network statuses.
     */
    private function completeReinstall(): void
    {
        $meta = is_array($this->vm->metadata) ? $this->vm->metadata : [];
        unset($meta['reinstall_in_progress']);
        $this->vm->metadata = $meta;
        if (! $this->vm->status->equals(Running::class)) {
            $this->vm->status->transitionTo(Running::class);
        }
        $this->vm->save();
    }

    /**
     * Mark VM as Failed with failure_reason in metadata WITHOUT releasing IP allocation.
     */
    protected function failVm(string $reason): void
    {
        Log::error(sprintf(
            'ReinstallVmJob: Reinstallation failed for VM #%d (%s): %s',
            $this->vm->id,
            $this->vm->name,
            $reason
        ));

        try {
            $this->vm->refresh();
            $existingMeta = is_array($this->vm->metadata) ? $this->vm->metadata : [];
            unset($existingMeta['reinstall_in_progress']);
            $this->vm->metadata = array_merge($existingMeta, [
                'failure_reason' => $reason,
                'failed_at' => now()->toIso8601String(),
            ]);
            if (! $this->vm->status->equals(Failed::class)) {
                $this->vm->status->transitionTo(Failed::class);
            }
            $this->vm->save();
        } catch (Throwable $e) {
            Log::error(sprintf(
                'ReinstallVmJob: Failed to persist Failed state for VM #%d (%s): %s',
                $this->vm->id,
                $this->vm->name,
                $e->getMessage()
            ));
        }
    }

    /**
     * Handle a permanent job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error(sprintf('ReinstallVmJob failed permanently for VM #%d (%s): %s', $this->vm->id, $this->vm->name, $exception?->getMessage() ?? 'Unknown error'), [
            'exception' => $exception,
        ]);

        $this->failVm(
            $exception?->getMessage() ?? 'Reinstallation job deadline or retries exceeded.'
        );
    }
}
