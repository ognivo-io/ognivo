<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTO\Metrics\VmMetricSampleDTO;
use App\DTO\Metrics\VmMetricsStoreResultDTO;
use App\Exceptions\MetricsStoreUnavailableException;

/**
 * Contract for the instance metrics time-series storage backend.
 */
interface MetricsStoreInterface
{
    /**
     * Persist a batch of normalized instance metric samples.
     *
     * @param  list<VmMetricSampleDTO>  $samples
     *
     * @throws MetricsStoreUnavailableException When the time-series store cannot accept writes.
     */
    public function writeSamples(array $samples): void;

    /**
     * Query bucketed min/avg/max telemetry series and availability for a tenant-owned instance.
     *
     * @throws MetricsStoreUnavailableException When the time-series store is unreachable or fails.
     */
    public function queryBuckets(
        int $virtualMachineId,
        int $tenantId,
        int $startTs,
        int $endTs,
        int $stepSeconds,
        int $retentionDays,
    ): VmMetricsStoreResultDTO;

    /**
     * Delete all stored time-series data for a deleted virtual machine.
     *
     * @throws MetricsStoreUnavailableException When the time-series store is unreachable or fails.
     */
    public function deleteInstance(int $virtualMachineId): void;

    /**
     * Check whether the time-series store is reachable and healthy.
     */
    public function healthCheck(): bool;
}
