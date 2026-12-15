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
    public function sshInstallSpec(): SshInstallSpec
    {
        $enableCmd = 'if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then systemctl enable --now sshd; else rc-update add sshd default && rc-service sshd start; fi';
        $verifyCmd = 'if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then systemctl is-active --quiet sshd; else rc-service sshd status; fi';

        return new SshInstallSpec(
            packages: ['net-misc/openssh'],
            installCommands: ['emerge --quiet net-misc/openssh'],
            enableStartCommands: [$enableCmd],
            verifyCommand: $verifyCmd,
            cloudInitRuncmd: [$enableCmd],
        );
    }
}
