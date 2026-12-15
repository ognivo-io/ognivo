<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Enums\Vm\InstanceType;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;
use Symfony\Component\Yaml\Yaml;

/**
 * Guest OS adapter for Alpine Linux using Netplan v2 with vendor-data on-link reconciliation and resolv.conf management.
 */
final class AlpineOsAdapter extends AbstractLinuxCloudInitOsAdapter
{
    #[Override]
    public function family(): string
    {
        return 'alpine';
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

    /**
     * Build a Cloud-Init vendor-data YAML document to manage /etc/resolv.conf and reconcile on-link routes.
     *
     * @param  array<string>|null  $dnsServers
     */
    #[Override]
    public function buildVendorData(
        ?array $dnsServers = null,
        InstanceType $instanceType = InstanceType::VirtualMachine,
        ?GuestNetworkSpec $networkSpec = null,
    ): string {
        $dnsList = NetworkConstants::normalizeDnsServers($dnsServers);

        $data = [
            'manage_resolv_conf' => true,
            'resolv_conf' => [
                'nameservers' => $dnsList,
            ],
        ];

        $reconcileVendorData = parent::buildVendorData($dnsServers, $instanceType, $networkSpec);
        if ($reconcileVendorData !== null) {
            $body = preg_replace('/^#cloud-config[^\r\n]*(?:\r?\n|$)/', '', ltrim($reconcileVendorData)) ?? '';
            $parsed = trim($body) === '' ? [] : Yaml::parse($body);
            if (is_array($parsed)) {
                if (isset($parsed['write_files']) && is_array($parsed['write_files'])) {
                    $data['write_files'] = $parsed['write_files'];
                }
                if (isset($parsed['runcmd']) && is_array($parsed['runcmd'])) {
                    $data['runcmd'] = $parsed['runcmd'];
                }
            }
        }

        return "#cloud-config\n".Yaml::dump($data, inline: 10, indent: 2, flags: Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    }

    #[Override]
    public function sshInstallSpec(): SshInstallSpec
    {
        return new SshInstallSpec(
            packages: ['openssh', 'sudo'],
            installCommands: ['apk add --no-cache openssh'],
            enableStartCommands: ['rc-update add sshd default', 'rc-service sshd start'],
            verifyCommand: 'rc-service sshd status',
            cloudInitRuncmd: ['rc-update add sshd default', 'rc-service sshd start'],
        );
    }

    #[Override]
    public function defaultShell(): string
    {
        return '/bin/sh';
    }

    #[Override]
    public function sudoGroup(): string
    {
        return 'wheel';
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function sudoInstallCommands(): array
    {
        return ['apk update && apk add --no-cache sudo'];
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function userCreateCommand(string $username, string $sudoGroup): array
    {
        $safeUser = preg_match('/^[a-zA-Z0-9_.-]+$/', $username) === 1 ? $username : escapeshellarg($username);
        $safeGroup = preg_match('/^[a-zA-Z0-9_.-]+$/', $sudoGroup) === 1 ? $sudoGroup : escapeshellarg($sudoGroup);
        $shell = $this->defaultShell();
        $safeShell = preg_match('/^[a-zA-Z0-9_\/.-]+$/', $shell) === 1 ? $shell : escapeshellarg($shell);

        return [
            sprintf('adduser -D -s %s %s', $safeShell, $safeUser),
            sprintf('addgroup %s %s', $safeUser, $safeGroup),
        ];
    }
}
