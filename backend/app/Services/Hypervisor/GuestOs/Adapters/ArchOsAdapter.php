<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Enums\Vm\InstanceType;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;

/**
 * Guest OS adapter for Arch Linux cloud images using systemd-networkd via Netplan v2.
 */
final class ArchOsAdapter extends AbstractLinuxCloudInitOsAdapter
{
    #[Override]
    public function family(): string
    {
        return 'arch';
    }

    #[Override]
    public function defaultUsername(): string
    {
        return 'arch';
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
        return new SshInstallSpec(
            packages: ['openssh'],
            installCommands: ['pacman -Sy --noconfirm openssh'],
            enableStartCommands: ['systemctl enable --now sshd'],
            verifyCommand: 'systemctl is-active --quiet sshd',
            cloudInitRuncmd: ['systemctl enable --now sshd'],
        );
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function sudoInstallCommands(): array
    {
        return ['pacman -Sy --noconfirm sudo'];
    }
}
