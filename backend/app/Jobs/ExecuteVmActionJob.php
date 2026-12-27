<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\QueueName;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\VmOperationLease;
use App\Services\VmLifecycleService;
use App\States\Vm\Deleted;
use App\States\Vm\Failed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Asynchronous job to execute virtual machine lifecycle actions via VmLifecycleService.
 */
final class ExecuteVmActionJob implements ShouldQueue
{
    use Queueable;

    /**
     * Number of retry attempts.
     */
    public int $tries = 3;

    /**
     * Timeout for lifecycle operations (seconds).
     * Must not exceed the `high` queue worker's `--timeout=120`.
     */
    public int $timeout = 120;

    public function __construct(
        public readonly VirtualMachine $vm,
        public readonly string $action,
        public readonly bool $force = false,
    ) {
        $this->onQueue(QueueName::High);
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
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(360),
        ];
    }

    /**
     * Execute the lifecycle action on the hypervisor driver via VmLifecycleService.
     */
    public function handle(VmLifecycleService $lifecycleService): void
    {
        if (in_array($this->action, ['start', 'restart'], true)) {
            $fresh = VirtualMachine::query()->find($this->vm->id);
            if ($fresh !== null && $fresh->isSuspended()) {
                Log::info(sprintf(
                    'Skipping ExecuteVmActionJob action "%s" for administratively suspended VM #%d (%s).',
                    $this->action,
                    $fresh->id,
                    $fresh->name,
                ));

                return;
            }
        }

        Log::info(sprintf('Executing VM action "%s" on VM #%d (%s)', $this->action, $this->vm->id, $this->vm->name));

        try {
            match ($this->action) {
                'start' => $lifecycleService->start($this->vm),
                'stop' => $lifecycleService->stop($this->vm, $this->force),
                'restart' => $lifecycleService->restart($this->vm),
                'suspend' => $lifecycleService->suspend($this->vm),
                'delete' => $lifecycleService->delete($this->vm, $this->force),
                default => throw new InvalidArgumentException(sprintf('Unsupported VM action "%s"', $this->action)),
            };

            Log::info(sprintf('Successfully completed VM action "%s" on VM #%d', $this->action, $this->vm->id));
        } catch (Throwable $e) {
            Log::error(sprintf('Exception during VM action "%s" on VM #%d: %s', $this->action, $this->vm->id, $e->getMessage()), [
                'exception' => $e,
            ]);

            if ($this->action === 'delete') {
                $this->markDeleteFailed();
            }

            throw $e;
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error(sprintf('ExecuteVmActionJob failed for action "%s" on VM #%d (%s): %s', $this->action, $this->vm->id, $this->vm->name, $exception?->getMessage()), [
            'exception' => $exception,
        ]);

        if ($this->action === 'delete') {
            $this->markDeleteFailed();
        }
    }

    /**
     * Transition the VM to Failed under lock when deletion fails and it is not already Failed or Deleted.
     */
    private function markDeleteFailed(): void
    {
        $lease = VmOperationLease::forVm($this->vm->id);

        if (! $lease->acquire()) {
            Log::warning(sprintf('Could not acquire VM operation lease to mark delete failed for VM #%d.', $this->vm->id));

            return;
        }

        try {
            $this->vm->refresh();

            if ($this->vm->status->equals(Deleted::class)) {
                return;
            }

            $changed = false;
            if (! $this->vm->resources_held) {
                $this->vm->resources_held = true;
                $changed = true;
            }
            if (! $this->vm->status->equals(Failed::class)) {
                $this->vm->status->transitionTo(Failed::class);
                $changed = true;
            }
            if ($changed) {
                $this->vm->save();
            }
        } finally {
            $lease->release();
        }
    }
}
