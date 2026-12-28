<?php

declare(strict_types=1);

namespace App\Services\Hypervisor;

use App\Enums\Image\SshServerMode;
use App\Enums\IpAllocationStatus;
use App\Enums\Network\NetworkMode;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\InstanceType;
use App\Exceptions\ImageCloudInitRequiredException;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\VirtualMachine;
use App\Services\Access\AccessMaterialProvider;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestAddress;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Service constructing Incus instance payload specifications according to platform architecture standards,
 * supporting single-stack and dual-stack routed, bridged, macvlan, and manual networking modes.
 */
class InstanceSpecBuilder
{
    protected readonly CloudConfigComposer $cloudConfigComposer;

    protected readonly ?AccessMaterialProvider $accessMaterialProvider;

    public function __construct(
        protected readonly GuestOsResolver $guestOsResolver = new GuestOsResolver,
        protected readonly NicDeviceBuilder $nicDeviceBuilder = new NicDeviceBuilder,
        ?CloudConfigComposer $cloudConfigComposer = null,
        ?AccessMaterialProvider $accessMaterialProvider = null,
    ) {
        $this->cloudConfigComposer = $cloudConfigComposer ?? new CloudConfigComposer;
        $this->accessMaterialProvider = $accessMaterialProvider;
    }

    /**
     * Build the instance creation payload for Incus/LXD REST API.
     *
     * @param  IpAllocation|array<int, IpAllocation>|null  $allocation
     * @param  list<string>|null  $availableNetworks
     * @return array<string, mixed>
     */
    public function build(
        VirtualMachine $vm,
        IpAllocation|array|null $allocation = null,
        string $storagePool = '',
        ?array $availableNetworks = null,
    ): array {
        if (trim($storagePool) === '') {
            throw new InvalidArgumentException('An explicit storage pool name is required to build an instance spec.');
        }
        // Enforce admin-approved image allowlist
        $image = Image::where('name', $vm->os_image)->where('enabled', true)->first();
        if (! $image instanceof Image) {
            throw new RuntimeException(sprintf("OS image '%s' is not in the approved allowlist or is disabled.", $vm->os_image));
        }

        if ($vm->instance_type->isContainer() && ! $image->os_type->isLinux()) {
            throw new RuntimeException('Containers (LXC) can only run Linux operating system images.');
        }

        $osAdapter = $this->guestOsResolver->resolve($image);

        $config = array_merge([
            'limits.cpu' => (string) $vm->cpu_cores,
            'limits.memory' => sprintf('%dMiB', $vm->ram_mb),
        ], $osAdapter->extraInstanceConfig($vm->instance_type));

        $userData = $this->extractUserData($vm);

        $allocations = $this->resolveAllocations($vm, $allocation);
        $networkMode = $this->assertConsistentAttachment($allocations);
        $isManual = $networkMode->isManual();
        $isRoutedMode = false;
        $isLayer2Mode = false;
        $profile = $image->profileForType($vm->instance_type);

        $devices = array_merge([
            'root' => [
                'type' => 'disk',
                'pool' => $storagePool,
                'path' => '/',
                'size' => sprintf('%dGiB', $vm->disk_gb),
            ],
        ], $osAdapter->extraDevices($vm->instance_type));

        if ($vm->instance_type->isVirtualMachine() && $profile?->agent_requires_cdrom === true && ! isset($devices['agent'])) {
            $devices['agent'] = [
                'type' => 'disk',
                'source' => 'agent:config',
            ];
        }

        $dnsServers = [];
        $ipv6 = null;
        $guestAddresses = [];
        $networkSpec = null;

        if (! $isManual) {
            $primaryAllocation = $allocations[4] ?? $allocations[6] ?? null;
            $configuredParent = $this->requireConfiguredParentInterface($primaryAllocation, $networkMode);
            $parentInterface = $this->resolveParentInterface($configuredParent, $networkMode, $availableNetworks);
            $macAddress = $this->resolveSharedMacAddress($allocations);
            $effectiveMode = $networkMode->effectiveHypervisorNicMode();
            $isRoutedMode = $effectiveMode->isRouted();
            $isLayer2Mode = $effectiveMode->isLayer2();

            $ipv4 = isset($allocations[4]) ? $allocations[4]->ip_string : null;
            $ipv6 = isset($allocations[6]) ? $allocations[6]->ip_string : null;

            $devices['eth0'] = $this->nicDeviceBuilder->build(
                networkMode: $effectiveMode,
                parentInterface: $parentInterface,
                ipv4: $ipv4,
                ipv6: $ipv6,
                macAddress: $macAddress,
                downloadMbps: $vm->net_download_mbps,
                uploadMbps: $vm->net_upload_mbps,
            );

            $dnsServers = $this->resolveMergedDnsServers($allocations);
            $guestAddresses = $this->buildGuestAddresses($allocations, $effectiveMode);

            if ($guestAddresses !== []) {
                $networkSpec = new GuestNetworkSpec(
                    mac: $macAddress,
                    instanceType: $vm->instance_type,
                    mode: $effectiveMode,
                    addresses: $guestAddresses,
                    dnsServers: $dnsServers,
                );

                $networkConfig = $osAdapter->buildNetworkConfig($networkSpec);
                if ($networkConfig !== null && $networkConfig !== '') {
                    $config['cloud-init.network-config'] = $networkConfig;
                }
            }
        }

        $rawAccessMethod = $vm->getAttribute('access_method');
        $accessMethod = $rawAccessMethod instanceof AccessMethod
            ? $rawAccessMethod->value
            : ($profile?->initialAccessMethod() ?? 'none');

        $rawVmDefaultUser = $vm->default_user;
        $rawProfileDefaultUser = $profile?->default_user;
        $defaultUser = ($rawVmDefaultUser !== null && trim($rawVmDefaultUser) !== '')
            ? trim($rawVmDefaultUser)
            : (($rawProfileDefaultUser !== null && trim($rawProfileDefaultUser) !== '') ? trim($rawProfileDefaultUser) : null);

        $hashedPassword = null;
        $sshKeys = [];
        $sshInstallSpec = null;

        if ($accessMethod === 'cloud_init') {
            $accessMaterialProvider = $this->accessMaterialProvider ?? app(AccessMaterialProvider::class);
            $rawRevision = $vm->getAttribute('credential_revision');
            $credentialRevision = is_int($rawRevision)
                ? $rawRevision
                : (is_numeric($rawRevision) ? (int) $rawRevision : null);
            $hashedPassword = $accessMaterialProvider->getHashedPassword($vm->id, $credentialRevision);

            /** @var list<string> $sshKeys */
            $sshKeys = $vm->sshKeys()
                ->pluck('public_key')
                ->filter(static fn (mixed $key): bool => is_string($key) && trim($key) !== '')
                ->values()
                ->all();

            $sshInstallSpec = ($profile?->ssh_server === SshServerMode::Install) ? $osAdapter->sshInstallSpec() : null;
        }

        $composed = $this->cloudConfigComposer->compose(
            tenantUserData: $userData,
            accessMethod: $accessMethod,
            defaultUser: $defaultUser,
            hashedPassword: $hashedPassword,
            sshPublicKeys: $sshKeys,
            sshInstallSpec: $sshInstallSpec,
            osAdapter: $isManual ? null : $osAdapter,
            instanceType: $vm->instance_type,
            isRoutedMode: $isRoutedMode,
            ipv6Address: $ipv6,
            dnsServers: $dnsServers,
            sshPasswordAuth: (bool) $vm->ssh_password_auth,
            networkSpec: $networkSpec,
            hostname: $isManual ? null : $vm->name,
        );

        if ($composed->userData !== null && $composed->userData !== '') {
            $config['cloud-init.user-data'] = $composed->userData;
        }

        if ($composed->vendorData !== null && $composed->vendorData !== '') {
            $config['cloud-init.vendor-data'] = $composed->vendorData;
        }

        if (! $isManual && $guestAddresses !== [] && ! $isRoutedMode && $osAdapter->family() === 'bsd' && ! isset($config['cloud-init.user-data'])) {
            $config['cloud-init.user-data'] = "#cloud-config\nmanage_etc_hosts: true\n";
        }

        $requiresCloudInit = ($userData !== null && $userData !== '')
            || ($composed->userData !== null && $composed->userData !== '')
            || ($accessMethod === 'cloud_init')
            || $isManual
            || $isLayer2Mode
            || ($isRoutedMode && ($profile?->has_cloud_init === true || $vm->instance_type->isVirtualMachine()))
            || ($vm->instance_type->isVirtualMachine() && $profile !== null && ! $profile->canExec());

        $source = [
            'type' => 'image',
            'mode' => 'pull',
            'server' => $image->source,
            'protocol' => $image->protocol,
            'alias' => $this->resolveImageAlias($image, $requiresCloudInit, $vm->instance_type),
        ];

        return [
            'name' => $vm->name,
            'type' => $vm->instance_type->value,
            'source' => $source,
            'config' => $config,
            'devices' => $devices,
        ];
    }

    /**
     * Normalize an image name/alias for hypervisor remote image servers using its capability profile.
     *
     * Strips CLI remote prefixes (e.g. 'images:ubuntu/24.04' -> 'ubuntu/24.04') and applies the
     * profile's cloud_init_alias_override when cloud-init is required. Never blindly appends '/cloud'.
     *
     * @throws ImageCloudInitRequiredException When cloud-init is required but the profile does not support it.
     */
    public function resolveImageAlias(
        Image $image,
        bool $requiresCloudInit = false,
        InstanceType|string $instanceType = InstanceType::VirtualMachine,
    ): string {
        $alias = $this->stripRemotePrefix($image->name);

        if ($requiresCloudInit) {
            $profile = $image->profileForType($instanceType);

            if ($profile !== null) {
                if (! $profile->has_cloud_init) {
                    $typeLabel = $instanceType instanceof InstanceType ? $instanceType->value : $instanceType;

                    throw new ImageCloudInitRequiredException(sprintf(
                        "Image '%s' does not support cloud-init for type '%s'.",
                        $image->name,
                        $typeLabel,
                    ));
                }

                if ($profile->cloud_init_alias_override !== null && trim($profile->cloud_init_alias_override) !== '') {
                    return $this->stripRemotePrefix($profile->cloud_init_alias_override);
                }
            }
        }

        return $alias;
    }

    /**
     * Strip leading CLI remote prefixes (e.g. 'images:', 'local:') from an image alias.
     */
    private function stripRemotePrefix(string $alias): string
    {
        $trimmed = trim($alias);

        if (preg_match('/^[a-z0-9_-]+:([a-z0-9_.-]+\/.+)$/i', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/^(?:images|local):(.+)$/i', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        return $trimmed;
    }

    /**
     * Validate the configured parent network interface against host networks.
     *
     * When host networks were not queried ($availableNetworks is null or empty),
     * returns the configured value unchanged. When a non-empty list is provided
     * and the configured parent interface is absent, throws a DomainException.
     *
     * @param  list<string>|null  $availableNetworks
     */
    public function resolveParentInterface(string $configuredParent, NetworkMode $networkMode, ?array $availableNetworks = null): string
    {
        if ($availableNetworks === null || $availableNetworks === []) {
            return $configuredParent;
        }

        if (in_array($configuredParent, $availableNetworks, true)) {
            return $configuredParent;
        }

        throw new DomainException(sprintf(
            'Permanent network configuration error: Configured parent_interface "%s" for network mode "%s" was not found on the hypervisor host (available: %s).',
            $configuredParent,
            $networkMode->value,
            implode(', ', $availableNetworks)
        ));
    }

    /**
     * Generate Netplan v2 YAML configuration with link-local default route (for routed mode).
     *
     * @param  array<string>|null  $dnsServers
     */
    public function generateNetplanConfig(
        string $macAddress,
        string $ipAddress,
        ?array $dnsServers = null,
        InstanceType $instanceType = InstanceType::VirtualMachine,
        string $imageName = '',
    ): string {
        $spec = new GuestNetworkSpec(
            mac: $macAddress,
            instanceType: $instanceType,
            mode: NetworkMode::Routed,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: $ipAddress,
                    prefix: 32,
                    gateway: NetworkConstants::ROUTED_GUEST_GATEWAY,
                    onLink: true,
                ),
            ],
            dnsServers: NetworkConstants::normalizeDnsServers($dnsServers),
        );

        return (string) $this->guestOsResolver
            ->resolve($imageName)
            ->buildNetworkConfig($spec);
    }

    /**
     * Generate Netplan v2 YAML configuration for standard subnet modes (bridged / macvlan).
     *
     * @param  array<string>|null  $dnsServers
     */
    public function generateSubnetNetplanConfig(
        string $macAddress,
        string $ipAddress,
        int $prefix = 24,
        ?string $gateway = null,
        ?array $dnsServers = null,
        InstanceType $instanceType = InstanceType::VirtualMachine,
        string $imageName = '',
    ): string {
        $trimmedGateway = $gateway !== null && trim($gateway) !== '' ? trim($gateway) : null;
        $spec = new GuestNetworkSpec(
            mac: $macAddress,
            instanceType: $instanceType,
            mode: NetworkMode::Bridged,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: $ipAddress,
                    prefix: $prefix,
                    gateway: $trimmedGateway,
                    onLink: $this->requiresOnLinkRoute(4, $ipAddress, $prefix, $trimmedGateway),
                ),
            ],
            dnsServers: NetworkConstants::normalizeDnsServers($dnsServers),
        );

        return (string) $this->guestOsResolver
            ->resolve($imageName)
            ->buildNetworkConfig($spec);
    }

    /**
     * Extract integer subnet prefix from CIDR string (defaults to /24 for IPv4 or /64 for IPv6).
     *
     * @param  4|6  $family
     */
    protected function extractPrefixFromCidr(?string $cidr, int $family = 4): int
    {
        if ($cidr !== null && trim($cidr) !== '') {
            try {
                return Cidr::fromString($cidr)->prefix();
            } catch (InvalidCidrException) {
                // Fall back to family default below.
            }
        }

        return $family === 6 ? 64 : 24;
    }

    /**
     * Extract user-data string from the VM's cloud_init configuration.
     */
    protected function extractUserData(VirtualMachine $vm): ?string
    {
        if (is_array($vm->cloud_init)) {
            $userData = $vm->cloud_init['user-data'] ?? $vm->cloud_init['user_data'] ?? null;

            return is_string($userData) ? $userData : null;
        }

        return null;
    }

    /**
     * Ensure a non-manual pool has a non-empty parent_interface configured.
     */
    protected function requireConfiguredParentInterface(?IpAllocation $allocation, NetworkMode $networkMode): string
    {
        $configuredParent = $allocation !== null ? trim($allocation->pool->parent_interface) : '';
        if ($configuredParent === '') {
            $poolContext = $allocation !== null
                ? sprintf("IP pool '%s' (#%d)", $allocation->pool->name, $allocation->pool->id)
                : 'the target VM (no IP pool allocation)';

            throw new DomainException(sprintf(
                'Permanent network configuration error: %s uses network mode "%s" which requires a non-empty parent_interface.',
                $poolContext,
                $networkMode->value
            ));
        }

        return $configuredParent;
    }

    /**
     * Resolve active allocated IP records keyed by family (4 and/or 6).
     *
     * @param  IpAllocation|array<int, IpAllocation>|null  $allocation
     * @return array<4|6, IpAllocation>
     */
    protected function resolveAllocations(VirtualMachine $vm, IpAllocation|array|null $allocation): array
    {
        /** @var array<4|6, IpAllocation> $byFamily */
        $byFamily = [];

        if ($allocation instanceof IpAllocation) {
            $allocation->loadMissing('pool');
            $byFamily[$this->resolveAllocationFamily($allocation)] = $allocation;

            return $byFamily;
        }

        if (is_array($allocation)) {
            foreach ($allocation as $item) {
                $item->loadMissing('pool');
                $family = $this->resolveAllocationFamily($item);
                if (isset($byFamily[$family])) {
                    throw new InvalidArgumentException(sprintf('Duplicate IPv%d allocation provided for VM "%s".', $family, $vm->name));
                }
                $byFamily[$family] = $item;
            }

            ksort($byFamily);

            return $byFamily;
        }

        $ipv4 = $this->resolveSingleAllocationForFamily($vm, 4);
        if ($ipv4 !== null) {
            $byFamily[4] = $ipv4;
        }

        $ipv6 = $this->resolveSingleAllocationForFamily($vm, 6);
        if ($ipv6 !== null) {
            $byFamily[6] = $ipv6;
        }

        return $byFamily;
    }

    /**
     * Resolve a single active allocation for the requested IP family from loaded relations or DB.
     *
     * @param  4|6  $family
     */
    private function resolveSingleAllocationForFamily(VirtualMachine $vm, int $family): ?IpAllocation
    {
        $relation = $family === 4 ? 'ipv4Allocation' : 'ipv6Allocation';
        if ($vm->relationLoaded($relation)) {
            $loaded = $vm->getRelation($relation);
            if ($loaded instanceof IpAllocation) {
                $loaded->loadMissing('pool');

                return $loaded;
            }

            return null;
        }

        if ($family === 4 && $vm->relationLoaded('primaryAllocation')) {
            $primary = $vm->getRelation('primaryAllocation');
            if ($primary instanceof IpAllocation) {
                $primary->loadMissing('pool');

                return $primary;
            }
        }

        if ($vm->relationLoaded('allocations')) {
            /** @var IpAllocation|null $found */
            $found = $vm->allocations->first(function (IpAllocation $a) use ($family): bool {
                if ($a->status !== IpAllocationStatus::Allocated) {
                    return false;
                }

                return $this->resolveAllocationFamily($a) === $family;
            });

            if ($found !== null) {
                $found->loadMissing('pool');

                return $found;
            }

            return null;
        }

        $query = $family === 4 ? $vm->ipv4Allocation() : $vm->ipv6Allocation();
        $found = $query->with('pool')->first();
        if ($found instanceof IpAllocation) {
            return $found;
        }

        if ($family === 4 && $vm->ipv4_address !== null) {
            return IpAllocation::with('pool')
                ->where('ip_string', $vm->ipv4_address)
                ->where('status', IpAllocationStatus::Allocated->value)
                ->first();
        }

        return null;
    }

    /**
     * Determine IP family (4 or 6) for an IpAllocation record.
     *
     * @return 4|6
     */
    private function resolveAllocationFamily(IpAllocation $allocation): int
    {
        $poolVersion = $allocation->pool->ip_version;
        if ($poolVersion === 6 || $allocation->ip_version === 6) {
            return 6;
        }

        if ($poolVersion === 4) {
            return 4;
        }

        try {
            return IpAddress::fromString($allocation->ip_string)->family();
        } catch (InvalidIpAddressException) {
            return 4;
        }
    }

    /**
     * Assert that all provided allocations share the exact same network_mode and parent_interface.
     *
     * @param  array<4|6, IpAllocation>  $allocations
     */
    private function assertConsistentAttachment(array $allocations): NetworkMode
    {
        if ($allocations === []) {
            return NetworkMode::Routed;
        }

        $items = array_values($allocations);
        $expectedMode = $items[0]->pool->network_mode;
        $expectedParent = trim($items[0]->pool->parent_interface);

        foreach ($items as $allocation) {
            $mode = $allocation->pool->network_mode;
            $parent = trim($allocation->pool->parent_interface);

            if ($mode !== $expectedMode) {
                throw new InvalidArgumentException(sprintf(
                    'All allocations for a VM must share the same network_mode (got "%s" and "%s").',
                    $expectedMode->value,
                    $mode->value,
                ));
            }

            if ($parent !== $expectedParent) {
                throw new InvalidArgumentException(sprintf(
                    'All allocations for a VM must share the same parent_interface (got "%s" and "%s").',
                    $expectedParent,
                    $parent,
                ));
            }
        }

        return $expectedMode;
    }

    /**
     * Assert that all non-manual allocations share a single non-empty MAC address (Invariant I5).
     *
     * @param  array<4|6, IpAllocation>  $allocations
     */
    private function resolveSharedMacAddress(array $allocations): string
    {
        $resolvedMac = '';

        foreach ($allocations as $allocation) {
            $mac = $allocation->mac_address !== null ? trim($allocation->mac_address) : '';
            if ($mac === '') {
                throw new InvalidArgumentException(sprintf(
                    'IPv%d allocation #%d is missing a required mac_address (Invariant I5).',
                    $this->resolveAllocationFamily($allocation),
                    $allocation->id,
                ));
            }

            if ($resolvedMac === '') {
                $resolvedMac = $mac;

                continue;
            }

            if (strtolower($mac) !== strtolower($resolvedMac)) {
                throw new InvalidArgumentException(sprintf(
                    'All allocations for a VM must share the same mac_address (got "%s" and "%s").',
                    $resolvedMac,
                    $mac,
                ));
            }
        }

        if ($resolvedMac === '') {
            throw new InvalidArgumentException('Cannot build non-manual NIC without an IP allocation MAC address (Invariant I5).');
        }

        return $resolvedMac;
    }

    /**
     * Merge DNS servers in ordered union (IPv4 pool DNS first, IPv6 pool DNS second), deduplicated.
     *
     * @param  array<4|6, IpAllocation>  $allocations
     * @return list<string>
     */
    private function resolveMergedDnsServers(array $allocations): array
    {
        $merged = [];

        foreach ([4, 6] as $family) {
            if (! isset($allocations[$family])) {
                continue;
            }

            $poolDns = $allocations[$family]->pool->dns_servers;
            $normalized = [];

            if (is_array($poolDns)) {
                foreach ($poolDns as $entry) {
                    $trimmed = trim($entry);
                    if ($trimmed !== '') {
                        $normalized[] = $trimmed;
                    }
                }
            }

            $familyServers = $normalized !== []
                ? $normalized
                : NetworkConstants::defaultDnsServersForFamily($family);

            foreach ($familyServers as $server) {
                if (! in_array($server, $merged, true)) {
                    $merged[] = $server;
                }
            }
        }

        return $merged;
    }

    /**
     * Build ordered GuestAddress value objects for each allocated family.
     *
     * @param  array<4|6, IpAllocation>  $allocations
     * @return list<GuestAddress>
     */
    private function buildGuestAddresses(array $allocations, NetworkMode $networkMode): array
    {
        $guestAddresses = [];

        foreach ($allocations as $family => $allocation) {
            if ($networkMode->isRouted()) {
                $guestAddresses[] = new GuestAddress(
                    family: $family,
                    address: $allocation->ip_string,
                    prefix: $family === 6 ? 128 : 32,
                    gateway: $family === 6
                        ? NetworkConstants::ROUTED_GUEST_GATEWAY_V6
                        : NetworkConstants::ROUTED_GUEST_GATEWAY,
                    onLink: true,
                );

                continue;
            }

            $prefix = $this->extractPrefixFromCidr(
                $allocation->pool->cidr ?: $allocation->pool->subnet,
                $family,
            );
            $rawGateway = $allocation->pool->gateway;
            $gateway = $rawGateway !== null && trim($rawGateway) !== '' ? trim($rawGateway) : null;

            $guestAddresses[] = new GuestAddress(
                family: $family,
                address: $allocation->ip_string,
                prefix: $prefix,
                gateway: $gateway,
                onLink: $this->requiresOnLinkRoute($family, $allocation->ip_string, $prefix, $gateway),
            );
        }

        return $guestAddresses;
    }

    /**
     * Determine whether a bridged/macvlan gateway sits outside the guest subnet and requires on-link routing.
     *
     * @param  4|6  $family
     */
    private function requiresOnLinkRoute(int $family, string $address, int $prefix, ?string $gateway): bool
    {
        if ($gateway === null || $gateway === '') {
            return false;
        }

        try {
            $subnetCidr = Cidr::fromString(sprintf('%s/%d', $address, $prefix));
            $gatewayIp = IpAddress::fromString($gateway);

            if ($family === 6 && $gatewayIp->isLinkLocal()) {
                return false;
            }

            return ! $subnetCidr->contains($gatewayIp);
        } catch (InvalidCidrException|InvalidIpAddressException) {
            return false;
        }
    }
}
