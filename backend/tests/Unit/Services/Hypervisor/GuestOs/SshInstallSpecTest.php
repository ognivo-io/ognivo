<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor\GuestOs;

use App\Services\Hypervisor\GuestOs\Adapters\AlpineOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\ArchOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\BsdOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\DebianOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\GentooOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\RhelOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\SuseOsAdapter;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use PHPUnit\Framework\TestCase;

final class SshInstallSpecTest extends TestCase
{
    public function test_debian_adapter_returns_verified_ssh_install_spec(): void
    {
        $adapter = new DebianOsAdapter;
        $spec = $adapter->sshInstallSpec();

        $this->assertInstanceOf(SshInstallSpec::class, $spec);
        $this->assertSame(['openssh-server', 'sudo'], $spec->packages);
        $this->assertSame([
            'DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 update',
            'DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 install -y openssh-server',
        ], $spec->installCommands);
        $this->assertSame(['systemctl enable --now ssh'], $spec->enableStartCommands);
        $this->assertSame(
            'systemctl is-active --quiet ssh || systemctl is-active --quiet ssh.socket',
            $spec->verifyCommand,
        );
        $this->assertSame(
            ['systemctl enable --now ssh || systemctl enable --now ssh.socket'],
            $spec->cloudInitRuncmd,
        );
        $this->assertSpecDoesNotModifySshdConfig($spec);
    }

    public function test_alpine_adapter_returns_verified_ssh_install_spec(): void
    {
        $spec = (new AlpineOsAdapter)->sshInstallSpec();

        $this->assertInstanceOf(SshInstallSpec::class, $spec);
        $this->assertSame(['openssh', 'sudo'], $spec->packages);
        $this->assertSame(['apk add --no-cache openssh'], $spec->installCommands);
        $this->assertSame(['rc-update add sshd default', 'rc-service sshd start'], $spec->enableStartCommands);
        $this->assertSame('rc-service sshd status', $spec->verifyCommand);
        $this->assertSame(['rc-update add sshd default', 'rc-service sshd start'], $spec->cloudInitRuncmd);
        $this->assertSpecDoesNotModifySshdConfig($spec);
    }

    public function test_rhel_adapter_returns_verified_ssh_install_spec(): void
    {
        $spec = (new RhelOsAdapter)->sshInstallSpec();

        $this->assertInstanceOf(SshInstallSpec::class, $spec);
        $this->assertSame(['openssh-server'], $spec->packages);
        $this->assertSame(['dnf install -y openssh-server'], $spec->installCommands);
        $this->assertSame(['systemctl enable --now sshd'], $spec->enableStartCommands);
        $this->assertSame('systemctl is-active --quiet sshd', $spec->verifyCommand);
        $this->assertSame(['systemctl enable --now sshd'], $spec->cloudInitRuncmd);
        $this->assertSpecDoesNotModifySshdConfig($spec);
    }

    public function test_suse_adapter_returns_verified_ssh_install_spec(): void
    {
        $spec = (new SuseOsAdapter)->sshInstallSpec();

        $this->assertInstanceOf(SshInstallSpec::class, $spec);
        $this->assertSame(['openssh-server'], $spec->packages);
        $this->assertSame(['zypper --non-interactive install -y openssh-server'], $spec->installCommands);
        $this->assertSame(['systemctl enable --now sshd'], $spec->enableStartCommands);
        $this->assertSame('systemctl is-active --quiet sshd', $spec->verifyCommand);
        $this->assertSame(['systemctl enable --now sshd'], $spec->cloudInitRuncmd);
        $this->assertSpecDoesNotModifySshdConfig($spec);
    }

    public function test_arch_adapter_returns_verified_ssh_install_spec(): void
    {
        $spec = (new ArchOsAdapter)->sshInstallSpec();

        $this->assertInstanceOf(SshInstallSpec::class, $spec);
        $this->assertSame(['openssh'], $spec->packages);
        $this->assertSame(['pacman -Sy --noconfirm openssh'], $spec->installCommands);
        $this->assertSame(['systemctl enable --now sshd'], $spec->enableStartCommands);
        $this->assertSame('systemctl is-active --quiet sshd', $spec->verifyCommand);
        $this->assertSame(['systemctl enable --now sshd'], $spec->cloudInitRuncmd);
        $this->assertSpecDoesNotModifySshdConfig($spec);
    }

    public function test_gentoo_adapter_returns_verified_ssh_install_spec(): void
    {
        $spec = (new GentooOsAdapter)->sshInstallSpec();
        $expectedEnable = 'if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then systemctl enable --now sshd; else rc-update add sshd default && rc-service sshd start; fi';
        $expectedVerify = 'if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then systemctl is-active --quiet sshd; else rc-service sshd status; fi';

        $this->assertInstanceOf(SshInstallSpec::class, $spec);
        $this->assertSame(['net-misc/openssh'], $spec->packages);
        $this->assertSame(['emerge --quiet net-misc/openssh'], $spec->installCommands);
        $this->assertSame([$expectedEnable], $spec->enableStartCommands);
        $this->assertSame($expectedVerify, $spec->verifyCommand);
        $this->assertSame([$expectedEnable], $spec->cloudInitRuncmd);
        $this->assertSpecDoesNotModifySshdConfig($spec);
    }

    public function test_unsupported_adapters_return_null_ssh_install_spec(): void
    {
        $this->assertNull((new BsdOsAdapter)->sshInstallSpec());
    }

    private function assertSpecDoesNotModifySshdConfig(SshInstallSpec $spec): void
    {
        $commands = array_merge(
            $spec->installCommands,
            $spec->enableStartCommands,
            [$spec->verifyCommand],
            $spec->cloudInitRuncmd,
        );

        foreach ($commands as $command) {
            $this->assertStringNotContainsString('sshd_config', $command);
            $this->assertStringNotContainsString('PermitRootLogin', $command);
        }
    }
}
