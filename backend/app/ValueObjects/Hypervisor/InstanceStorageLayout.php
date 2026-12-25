<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * Live storage layout observed from GET /1.0/instances/{name}.
 */
final readonly class InstanceStorageLayout
{
    /**
     * @param  list<AttachedDeviceInfo>  $attachedVolumes
     */
    public function __construct(
        public ?string $rootPool,
        public ?int $rootSizeGb,
        public array $attachedVolumes = [],
    ) {}
}
