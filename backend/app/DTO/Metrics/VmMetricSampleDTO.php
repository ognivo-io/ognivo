<?php

declare(strict_types=1);

namespace App\DTO\Metrics;

/**
 * Normalized per-instance telemetry sample ready for time-series storage ingestion.
 */
final readonly class VmMetricSampleDTO
{
    public function __construct(
        public int $virtualMachineId,
        public int $tenantId,
        public int $hostId,
        public string $instanceType,
        public int $bucketTs,
        public int $availMask,
        public ?int $cpuUsageBp,
        public ?int $ramUsedBytes,
        public ?int $diskUsedBytes,
        public ?int $diskReadBps,
        public ?int $diskWriteBps,
        public ?int $netRxBps,
        public ?int $netTxBps,
    ) {}
}
