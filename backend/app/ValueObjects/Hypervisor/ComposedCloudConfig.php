<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * Immutable result of composing cloud-init user-data, vendor-data, and non-fatal warnings.
 */
final readonly class ComposedCloudConfig
{
    /**
     * @param  list<string>  $warnings
     */
    public function __construct(
        public ?string $userData,
        public ?string $vendorData,
        public array $warnings = [],
    ) {}
}
