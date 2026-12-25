<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * Live attached custom disk volume device observed on an instance.
 */
final readonly class AttachedDeviceInfo
{
    public function __construct(
        public string $deviceName,
        public string $pool,
        public string $source,
        public ?string $path = null,
        public bool $readonly = false,
    ) {}
}
