<?php

declare(strict_types=1);

namespace App\Queries\Vm;

use App\Models\VirtualMachine;
use App\Services\Metrics\VmMetricsConfigService;
use App\Services\Metrics\VmMetricsQueryService;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only query returning cached historical telemetry metrics for a virtual machine.
 */
final readonly class GetCachedVmMetricsQuery
{
    public function __construct(
        private VmMetricsConfigService $metricsConfig,
        private VmMetricsQueryService $metricsQuery,
    ) {}

    /**
     * @param  list<string>  $metrics
     * @return array<string, mixed>
     */
    public function handle(VirtualMachine $virtualMachine, string $range, array $metrics, int $maxPoints): array
    {
        $cacheKey = sprintf('vm-metrics:%d:%s:%s:%d', $virtualMachine->id, $range, implode(',', $metrics), $maxPoints);
        $ttlSeconds = match ($range) {
            '1h', '6h' => $this->metricsConfig->intervalSeconds(),
            '24h' => 300,
            default => 3600,
        };

        /** @var array<string, mixed> $payload */
        $payload = Cache::remember(
            $cacheKey,
            $ttlSeconds,
            fn (): array => $this->metricsQuery->query($virtualMachine, $range, $metrics, $maxPoints),
        );

        return $payload;
    }
}
