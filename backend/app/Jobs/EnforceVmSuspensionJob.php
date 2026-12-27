<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Vm\EnforceVmSuspensionAction;
use App\Enums\QueueName;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Identifier-only asynchronous job enforcing an administrative suspension lock on the high-priority queue.
 */
final class EnforceVmSuspensionJob implements ShouldQueue
{
    use Queueable;

    /**
     * Unlimited attempts so lock/lease release(15) contention does not exhaust retries.
     */
    public int $tries = 0;

    /**
     * Stop after 3 genuine unhandled exceptions.
     */
    public int $maxExceptions = 3;

    public int $timeout = 120;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function __construct(
        public readonly int $vmId,
        public readonly bool $force = false,
    ) {
        $this->onQueue(QueueName::High);
    }

    /**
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

    public function handle(EnforceVmSuspensionAction $action): void
    {
        if (! $action->handle($this->vmId, $this->force)) {
            $this->release(15);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $exceptionClass = $exception !== null ? $exception::class : 'unknown';

        Log::error(sprintf(
            'EnforceVmSuspensionJob failed for VM #%d [code=enforce_suspension_failed, exception=%s]',
            $this->vmId,
            $exceptionClass,
        ));
    }
}
