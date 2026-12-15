<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\MetricsStoreInterface;
use App\Enums\QueueName;
use App\Services\Metrics\VmMetricsConfigService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Asynchronous job to clear cached counters and purge VictoriaMetrics series for a deleted instance.
 */
final class PurgeVmMetricsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(
        public readonly int $virtualMachineId,
    ) {
        $this->onQueue(QueueName::Default);
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("purge-vm-metrics-{$this->virtualMachineId}"))
                ->expireAfter(120),
        ];
    }

    public function handle(MetricsStoreInterface $store, VmMetricsConfigService $config): void
    {
        Cache::forget("metrics:counters:{$this->virtualMachineId}");
        Cache::forget("metrics:totals_latest:{$this->virtualMachineId}");

        if ($config->purgeOnDelete()) {
            $store->deleteInstance($this->virtualMachineId);
        }
    }
}
