<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;

/**
 * Guest OS adapter for openSUSE / SUSE cloud images using sysconfig/NetworkManager via Netplan v2.
 */
final class SuseOsAdapter extends AbstractLinuxCloudInitOsAdapter
{
    #[Override]
    public function family(): string
    {
        return 'suse';
    }

    #[Override]
    public function defaultUsername(): string
    {
        return 'opensuse';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Override]
    protected function routedRoutes(): array
    {
        return [
            ['to' => '0.0.0.0/0', 'via' => NetworkConstants::ROUTED_GUEST_GATEWAY],
        ];
    }

    #[Override]
    public function sshInstallSpec(): SshInstallSpec
    {
        return new SshInstallSpec(
            packages: ['openssh-server'],
            installCommands: ['zypper --non-interactive install -y openssh-server'],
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
        return ['zypper --non-interactive install -y sudo'];
    }
}
