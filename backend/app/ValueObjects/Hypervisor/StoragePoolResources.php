<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * Physical space telemetry reported by GET /1.0/storage-pools/{name}/resources.
 */
final readonly class StoragePoolResources
{
    public function __construct(
        public int $totalGb,
        public int $usedGb,
    ) {}
}
