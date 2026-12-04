<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;

/**
 * Guest OS adapter for Debian-based cloud images requiring an explicit /32 host route to 169.254.0.1.
 */
class DebianOsAdapter extends AbstractLinuxCloudInitOsAdapter
{
    #[Override]
    public function family(): string
    {
        return 'debian';
    }

    #[Override]
    public function defaultUsername(): string
    {
        return 'debian';
    }

    #[Override]
    public function sshInstallSpec(): SshInstallSpec
    {
        return new SshInstallSpec(
            packages: ['openssh-server', 'sudo'],
            installCommands: [
                'DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 update',
                'DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 install -y openssh-server',
            ],
            enableStartCommands: ['systemctl enable --now ssh'],
            verifyCommand: 'systemctl is-active --quiet ssh || systemctl is-active --quiet ssh.socket',
            cloudInitRuncmd: ['systemctl enable --now ssh || systemctl enable --now ssh.socket'],
        );
    }

    #[Override]
    public function sudoGroup(): string
    {
        return 'sudo';
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function sudoInstallCommands(): array
    {
        return [
            'DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 update && DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 install -y sudo',
        ];
    }
}
