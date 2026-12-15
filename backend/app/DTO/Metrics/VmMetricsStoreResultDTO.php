<?php

declare(strict_types=1);

namespace App\DTO\Metrics;

/**
 * Time-series store query result containing aligned grid buckets and the latest sample timestamp.
 */
final readonly class VmMetricsStoreResultDTO
{
    /**
     * @param  array<int, VmMetricBucketDTO>  $buckets
     */
    public function __construct(
        public array $buckets,
        public ?int $lastSampleTs,
    ) {}
}
