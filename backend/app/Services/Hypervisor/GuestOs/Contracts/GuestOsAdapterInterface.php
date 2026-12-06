<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Contracts;

use App\Enums\Vm\InstanceType;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use App\ValueObjects\Hypervisor\SshInstallSpec;

/**
 * Contract for guest OS-specific hypervisor configuration and cloud-init networking adapters.
 */
interface GuestOsAdapterInterface
{
    /**
     * Get the normalized guest OS family identifier (e.g. 'ubuntu', 'debian', 'rhel').
     */
    public function family(): string;

    /**
     * Get the default cloud-init login username for the guest OS image.
     */
    public function defaultUsername(): string;

    /**
     * Get the primary network interface name inside the guest OS for the given instance type.
     */
    public function primaryInterfaceName(InstanceType $instanceType): string;

    /**
     * Get extra hypervisor instance config keys required by the guest OS.
     *
     * @return array<string, string>
     */
    public function extraInstanceConfig(InstanceType $instanceType): array;

    /**
     * Get extra hypervisor devices required by the guest OS.
     *
     * @return array<string, array<string, string>>
     */
    public function extraDevices(InstanceType $instanceType): array;

    /**
     * Build the cloud-init network configuration for single-stack or dual-stack guests.
     */
    public function buildNetworkConfig(GuestNetworkSpec $spec): ?string;

    /**
     * Merge routed-mode kernel/interface routing configuration into cloud-init user-data when required by the guest OS.
     */
    public function mergeRoutedUserData(
        ?string $userData,
        InstanceType $instanceType = InstanceType::VirtualMachine,
        ?string $ipv6Address = null,
        int $ipv6Prefix = 128,
    ): string;

    /**
     * Build optional cloud-init vendor-data configuration for the guest OS.
     *
     * @param  array<string>|null  $dnsServers
     */
    public function buildVendorData(
        ?array $dnsServers = null,
        InstanceType $instanceType = InstanceType::VirtualMachine,
    ): ?string;

    /**
     * Get the OpenSSH installation and service-activation specification for this guest OS, or null if unsupported.
     */
    public function sshInstallSpec(): ?SshInstallSpec;

    /**
     * Get the primary sudo group name for this guest OS (e.g. 'sudo', 'wheel').
     */
    public function sudoGroup(): string;

    /**
     * Get the package name providing sudo for this guest OS, or null if unsupported.
     */
    public function sudoPackage(): ?string;

    /**
     * Get the shell commands to install sudo inside this guest OS.
     *
     * @return list<string>
     */
    public function sudoInstallCommands(): array;

    /**
     * Get the shell commands to create a non-root user belonging to the given sudo group.
     *
     * @return list<string>
     */
    public function userCreateCommand(string $username, string $sudoGroup): array;
}
