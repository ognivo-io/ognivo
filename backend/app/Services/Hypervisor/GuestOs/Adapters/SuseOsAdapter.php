<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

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
    public function sudoGroup(): string
    {
        return 'users';
    }

    /**
     * Ensure the target sudo group exists before creating the user on minimal openSUSE images.
     *
     * @return list<string>
     */
    #[Override]
    public function userCreateCommand(string $username, string $sudoGroup): array
    {
        $safeGroup = $this->sanitizeShellToken($sudoGroup);
        $safeUser = $this->sanitizeShellToken($username);

        return [
            sprintf('groupadd -f %s && useradd -m -s /bin/bash -G %s %s', $safeGroup, $safeGroup, $safeUser),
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
