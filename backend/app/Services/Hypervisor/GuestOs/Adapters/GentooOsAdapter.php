<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Enums\Vm\InstanceType;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;

/**
 * Guest OS adapter for Gentoo Linux cloud images requiring an explicit /32 host route to 169.254.0.1.
 */
final class GentooOsAdapter extends AbstractLinuxCloudInitOsAdapter
{
    #[Override]
    public function family(): string
    {
        return 'gentoo';
    }

    #[Override]
    public function defaultUsername(): string
    {
        return 'gentoo';
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function extraInstanceConfig(InstanceType $instanceType): array
    {
        if ($instanceType->isVirtualMachine()) {
            return ['security.secureboot' => 'false'];
        }

        return [];
    }

    #[Override]
    public function sshInstallSpec(): ?SshInstallSpec
    {
        return null;
    }

    #[Override]
    public function sudoPackage(): ?string
    {
        return null;
    }
}
