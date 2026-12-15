<?php

declare(strict_types=1);

namespace App\DTO\Metrics;

/**
 * Aggregated telemetry bucket for a single grid timestamp with min/avg/max statistics and availability.
 */
final readonly class VmMetricBucketDTO
{
    /**
     * @param  array<string, array{avg: float|int|null, min: float|int|null, max: float|int|null}>  $metrics
     */
    public function __construct(
        public int $bucketTs,
        public bool $hasRows,
        public int $availMask,
        public array $metrics,
    ) {}
}
