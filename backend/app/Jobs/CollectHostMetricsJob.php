<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\QueueName;
use App\Exceptions\MetricsStoreUnavailableException;
use App\Models\Host;
use App\Services\Metrics\VmMetricsCollectorService;
use App\Services\Metrics\VmMetricsConfigService;
use App\States\Host\FingerprintMismatch;
use App\States\Host\NotTrusted;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Isolated per-node metrics collection job.
 */
final class CollectHostMetricsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 15;

    public function __construct(
        public readonly int $hostId,
        public readonly ?int $nowEpoch = null,
    ) {
        $this->onQueue(QueueName::Metrics);
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("metrics-collect-host-{$this->hostId}"))
                ->dontRelease()
                ->expireAfter(30),
        ];
    }

    public function handle(VmMetricsCollectorService $collector, VmMetricsConfigService $config): void
    {
        if (! $config->isEnabled()) {
            return;
        }

        $lock = Cache::lock("metrics:lock:host:{$this->hostId}", 25);
        if (! $lock->get()) {
            return;
        }

        try {
            $host = Host::find($this->hostId);
            if (
                $host === null
                || ! $host->is_active
                || $host->status->equals(FingerprintMismatch::class, NotTrusted::class)
            ) {
                return;
            }

            $t0 = microtime(true);
            try {
                $collector->collectForHost($host, $this->nowEpoch);
            } catch (MetricsStoreUnavailableException $e) {
                if (! Cache::has('metrics:store:dropped_batches')) {
                    Cache::put('metrics:store:dropped_batches', 0, 86400);
                }
                Cache::increment('metrics:store:dropped_batches');

                if (Cache::add('metrics:store:drop_warn_lock', 1, 60)) {
                    Log::warning(sprintf(
                        'VictoriaMetrics unavailable while writing metrics for host [%s]; sample batch dropped: %s',
                        $host->name,
                        $e->getMessage(),
                    ));
                }
            } catch (Throwable $e) {
                $durationMs = max(1, (int) round((microtime(true) - $t0) * 1000.0));
                $collector->recordHostFailure($host, $e, $durationMs, $this->nowEpoch);
            }
        } finally {
            $lock->release();
        }
    }
}
