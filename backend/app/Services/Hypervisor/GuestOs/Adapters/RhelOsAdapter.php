<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Enums\Vm\InstanceType;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;

/**
 * Guest OS adapter for RHEL-family cloud images (AlmaLinux, Rocky, CentOS, Fedora, Oracle, RHEL, Amazon Linux, openEuler).
 */
final class RhelOsAdapter extends AbstractLinuxCloudInitOsAdapter
{
    public function __construct(
        private readonly bool $disableSecureBoot = false,
    ) {}

    #[Override]
    public function family(): string
    {
        return 'rhel';
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function extraInstanceConfig(InstanceType $instanceType): array
    {
        if ($this->disableSecureBoot && $instanceType->isVirtualMachine()) {
            return ['security.secureboot' => 'false'];
        }

        return [];
    }

    #[Override]
    public function sshInstallSpec(): SshInstallSpec
    {
        return new SshInstallSpec(
            packages: ['openssh-server'],
            installCommands: ['dnf install -y openssh-server'],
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
        return ['dnf install -y sudo'];
    }
}
