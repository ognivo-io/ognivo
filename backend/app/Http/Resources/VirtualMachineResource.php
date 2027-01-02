<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Image\SshServerMode;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\SshKey;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\ProvisioningCompensator;
use App\States\Vm\Running;
use App\Support\Cast;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\NetworkConstants;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * API Resource transforming VirtualMachine entity.
 *
 * @property-read VirtualMachine $resource
 *
 * @mixin VirtualMachine
 */
final class VirtualMachineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $vm = $this->resource;
        /** @var User|null $user */
        $user = $request->user();
        $isAdmin = $user?->hasRole('admin') ?? false;
        $isServiceToken = $request->attributes->get('service_token') !== null;
        $isAdminOrServiceToken = $isAdmin || $isServiceToken;

        $v4Allocation = $this->resolveAllocation($vm, 4);
        $v6Allocation = $this->resolveAllocation($vm, 6);

        $pool = $v4Allocation?->pool;
        $v6Pool = $v6Allocation?->pool;

        $vpsPlanPayload = null;
        if ($vm->vps_plan_version_id !== null) {
            /** @var VpsPlanVersion|null $planVersion */
            $planVersion = $vm->relationLoaded('vpsPlanVersion')
                ? $vm->vpsPlanVersion
                : $vm->vpsPlanVersion()->with('vpsPlan')->first();

            if ($planVersion !== null) {
                /** @var VpsPlan|null $plan */
                $plan = $planVersion->relationLoaded('vpsPlan')
                    ? $planVersion->vpsPlan
                    : $planVersion->vpsPlan()->first();

                if ($plan !== null) {
                    $vpsPlanPayload = [
                        'id' => $plan->id,
                        'name' => $plan->name,
                        'slug' => $plan->slug,
                        'version_id' => $planVersion->id,
                        'version' => $planVersion->version,
                        'is_current_version' => $plan->current_version_id === $planVersion->id,
                        'auto_snapshot_frequency' => $planVersion->auto_snapshot_frequency?->value,
                        'auto_snapshot_retention' => $planVersion->auto_snapshot_retention,
                    ];
                }
            }
        }

        $prefix = $this->resolvePoolPrefix($pool, fallbackDefault32: true);

        $address = $v4Allocation !== null ? $v4Allocation->ip_string : $vm->ipv4_address;
        $macAddress = ($v4Allocation !== null ? $v4Allocation->mac_address : null)
            ?? ($v6Allocation !== null ? $v6Allocation->mac_address : null);
        $observedV4 = $this->resolveObservedAddresses($vm, 4);
        $observedV6 = $this->resolveObservedAddresses($vm, 6);

        /** @var list<array{family: int, address: string, observed_address: string|null, observed_addresses: list<string>, status: string|null, prefix: int|null, gateway: string|null}> $addresses */
        $addresses = [];
        /** @var array<int|string, array{prefix: int|null, gateway: string|null, dns: list<string>, mode: string|null}> $settingsByFamily */
        $settingsByFamily = [];
        /** @var list<string|null> $presentStatuses */
        $presentStatuses = [];

        if ($address !== null && $address !== '') {
            $v4Status = $vm->network_status?->value;
            $v4AddressPrefix = $this->resolvePoolPrefix($pool);
            $v4Gateway = $this->resolveFamilyGateway(4, $pool);

            $addresses[] = [
                'family' => 4,
                'address' => $address,
                'observed_address' => $observedV4[0] ?? null,
                'observed_addresses' => $observedV4,
                'status' => $v4Status,
                'prefix' => $v4AddressPrefix,
                'gateway' => $v4Gateway,
            ];
            $settingsByFamily['4'] = [
                'prefix' => $v4AddressPrefix,
                'gateway' => $v4Gateway,
                'dns' => $this->resolveFamilyDns($pool),
                'mode' => $pool?->network_mode->value,
            ];
            $presentStatuses[] = $v4Status;
        }

        $v6Address = $v6Allocation !== null ? $v6Allocation->ip_string : $vm->ipv6_address;
        if ($v6Address !== null && $v6Address !== '') {
            $v6Status = $vm->ipv6_network_status?->value;
            $v6Prefix = $this->resolvePoolPrefix($v6Pool);
            $v6Gateway = $this->resolveFamilyGateway(6, $v6Pool);

            $addresses[] = [
                'family' => 6,
                'address' => $v6Address,
                'observed_address' => $observedV6[0] ?? null,
                'observed_addresses' => $observedV6,
                'status' => $v6Status,
                'prefix' => $v6Prefix,
                'gateway' => $v6Gateway,
            ];
            $settingsByFamily['6'] = [
                'prefix' => $v6Prefix,
                'gateway' => $v6Gateway,
                'dns' => $this->resolveFamilyDns($v6Pool),
                'mode' => $v6Pool?->network_mode->value,
            ];
            $presentStatuses[] = $v6Status;
        }

        $summaryStatus = $this->computeSummaryStatus($addresses !== [], $presentStatuses);

        $rawFailureReason = is_array($vm->metadata) && isset($vm->metadata['raw_failure_reason']) && is_string($vm->metadata['raw_failure_reason'])
            ? $vm->metadata['raw_failure_reason']
            : (is_array($vm->metadata) && isset($vm->metadata['failure_reason']) && is_string($vm->metadata['failure_reason']) ? $vm->metadata['failure_reason'] : null);

        $sanitizedFailureReason = is_array($vm->metadata) && isset($vm->metadata['failure_reason']) && is_string($vm->metadata['failure_reason'])
            ? (isset($vm->metadata['raw_failure_reason']) ? $vm->metadata['failure_reason'] : ProvisioningCompensator::sanitizeFailureReason($vm->metadata['failure_reason']))
            : ($rawFailureReason !== null ? ProvisioningCompensator::sanitizeFailureReason($rawFailureReason) : null);

        $image = $vm->image;
        $profile = $image?->profileForType($vm->instance_type);
        $rawAccessMethod = $vm->getAttribute('access_method');
        $accessMethod = $rawAccessMethod instanceof AccessMethod ? $rawAccessMethod : null;
        $rawCredentialRevision = $vm->getAttribute('credential_revision');
        $credentialRevision = is_numeric($rawCredentialRevision) ? (int) $rawCredentialRevision : 1;

        $primaryLock = $vm->primaryLock();
        $serializedLocks = $vm->locks
            ->sortBy(static fn (VmLock $lock): int => $lock->scope->priority())
            ->values()
            ->toBase()
            ->map(static function (VmLock $lock) use ($isAdminOrServiceToken): array {
                $entry = [
                    'scope' => $lock->scope->value,
                    'reason' => $lock->reason->value,
                    'created_at' => $lock->created_at?->toISOString(),
                ];

                if ($isAdminOrServiceToken) {
                    $entry['note'] = $lock->note;
                    $entry['created_by_id'] = $lock->created_by_id;
                    $entry['created_by_source'] = $lock->created_by_source->value;
                }

                return $entry;
            })
            ->all();

        return [
            'id' => $vm->id,
            'user_id' => $vm->user_id,
            'host_id' => $vm->host_id,
            'storage_pool' => $this->when($isAdmin, function () use ($vm): ?array {
                $pool = $vm->relationLoaded('storagePool') ? $vm->storagePool : $vm->storagePool()->first();
                if ($pool === null) {
                    return null;
                }

                return [
                    'id' => $pool->id,
                    'name' => $pool->name,
                    'driver' => $pool->driver->value,
                    'usage' => $pool->usage->value,
                ];
            }),
            'name' => $vm->name,
            'incus_project' => $this->when($isAdmin, $vm->incus_project),
            'instance_type' => $vm->instance_type->value,
            'status' => (string) $vm->status,
            'resources_held' => (bool) $vm->resources_held,
            'is_suspended' => $primaryLock !== null,
            'suspended_at' => $primaryLock?->created_at?->toISOString(),
            'suspension_reason' => $primaryLock?->reason->value,
            'suspension_note' => $this->when($isAdminOrServiceToken, $primaryLock?->note),
            'suspended_by_id' => $this->when($isAdminOrServiceToken, $primaryLock?->created_by_id),
            'suspended_by_source' => $this->when($isAdminOrServiceToken, $primaryLock?->created_by_source->value),
            'locks' => $serializedLocks,
            'unresolved_drifts_count' => $this->when($isAdmin, fn (): int => Cast::int($vm->getAttribute('unresolved_drifts_count'))),
            'failure_reason' => $isAdmin ? ($rawFailureReason ?? $sanitizedFailureReason) : $sanitizedFailureReason,
            'raw_failure_reason' => $this->when($isAdmin, $rawFailureReason),
            'cpu_cores' => $vm->cpu_cores,
            'ram_mb' => $vm->ram_mb,
            'disk_gb' => $vm->disk_gb,
            'vps_plan' => $vpsPlanPayload,
            'network_limits' => [
                'download_mbps' => $vm->net_download_mbps,
                'upload_mbps' => $vm->net_upload_mbps,
                // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
                'applicable' => $pool === null || $pool->network_mode->supportsBandwidthLimits(),
            ],
            'os_image' => $vm->os_image,
            'os_image_alias' => $image->alias ?? $vm->os_image,
            'access_method' => $accessMethod?->value,
            'access_status' => $vm->access_status?->value,
            'access_error' => $vm->access_error,
            'access_warnings' => $vm->access_warnings ?? [],
            'access_applied_at' => $vm->access_applied_at?->toISOString(),
            'default_user' => $vm->default_user,
            'credential_revision' => $credentialRevision,
            'ssh_password_auth' => (bool) $vm->ssh_password_auth,
            'ssh_keys' => $this->whenLoaded('sshKeys', fn (): array => $vm->sshKeys->map(static fn (SshKey $k): array => [
                'id' => $k->id,
                'name' => $k->name,
                'fingerprint' => $k->fingerprint,
            ])->values()->all()),
            'capabilities' => $this->computeCapabilities($vm, $profile, $accessMethod),
            'ipv4_address' => $vm->ipv4_address,
            'ipv6_address' => $vm->ipv6_address,
            'observed_ipv4_address' => $observedV4[0] ?? null,
            'observed_ipv6_address' => $observedV6[0] ?? null,
            'mac_address' => $macAddress,
            'network_status' => $vm->network_status?->value,
            'ipv6_network_status' => $vm->ipv6_network_status?->value,
            'network' => [
                'primary' => [
                    'address' => $address,
                    'observed_address' => $observedV4[0] ?? null,
                    'family' => $v4Allocation !== null ? $v4Allocation->ip_version : 4,
                    'status' => $vm->network_status?->value,
                    'mac_address' => $macAddress,
                ],
                'addresses' => $addresses,
                'settings' => [
                    'prefix' => $prefix,
                    'gateway' => $pool?->gateway,
                    'dns' => $pool?->dns_servers,
                    'mode' => $pool?->network_mode->value,
                ],
                'settings_by_family' => $this->toSettingsByFamilyObject($settingsByFamily),
                'summary_status' => $summaryStatus,
                'observed_at' => $vm->network_status === NetworkStatus::Observed ? $vm->updated_at?->toISOString() : null,
            ],
            'created_at' => $vm->created_at?->toISOString(),
            'updated_at' => $vm->updated_at?->toISOString(),
            'host' => $this->whenLoaded('host', fn (): ?JsonResource => $vm->host !== null ? ($isAdmin ? new HostNodeResource($vm->host) : new TenantHostResource($vm->host)) : null),
            'user' => $this->whenLoaded('user', fn (): ?array => $vm->user !== null ? [
                'id' => $vm->user->id,
                'name' => $vm->user->name,
                'email' => $vm->user->email,
            ] : null),
        ];
    }

    /**
     * Resolve active IP allocation for the requested IP family without causing N+1 queries.
     *
     * @param  4|6  $family
     */
    private function resolveAllocation(VirtualMachine $vm, int $family): ?IpAllocation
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

            return null;
        }

        if ($vm->relationLoaded('allocations')) {
            $found = $vm->allocations->first(
                static fn (IpAllocation $a): bool => $a->status === IpAllocationStatus::Allocated && $a->ip_version === $family
            );
            if ($found instanceof IpAllocation) {
                $found->loadMissing('pool');

                return $found;
            }

            return null;
        }

        $query = $family === 4 ? $vm->ipv4Allocation() : $vm->ipv6Allocation();
        /** @var IpAllocation|null $found */
        $found = $query->with('pool')->first();

        return $found;
    }

    private function resolvePoolPrefix(?IpPool $pool, bool $fallbackDefault32 = false): ?int
    {
        if ($pool === null) {
            return null;
        }

        $cidr = ! empty($pool->cidr) ? $pool->cidr : $pool->subnet;
        if ($cidr === null || $cidr === '') {
            return null;
        }

        try {
            return Cidr::fromString($cidr)->prefix();
        } catch (InvalidCidrException) {
            $parts = explode('/', $cidr);

            return isset($parts[1]) ? (int) $parts[1] : ($fallbackDefault32 ? 32 : null);
        }
    }

    /**
     * @param  4|6  $family
     */
    private function resolveFamilyGateway(int $family, ?IpPool $pool): ?string
    {
        if ($pool === null) {
            return null;
        }

        if ($pool->network_mode->isRouted()) {
            return $family === 6
                ? NetworkConstants::ROUTED_GUEST_GATEWAY_V6
                : NetworkConstants::ROUTED_GUEST_GATEWAY;
        }

        return $pool->gateway;
    }

    /**
     * Extract normalized observed global IP addresses for a family from VM metadata.
     *
     * @param  4|6  $family
     * @return list<string>
     */
    private function resolveObservedAddresses(VirtualMachine $vm, int $family): array
    {
        if (! is_array($vm->metadata) || ! isset($vm->metadata['observed_ips']) || ! is_array($vm->metadata['observed_ips'])) {
            return [];
        }

        $raw = $vm->metadata['observed_ips'][(string) $family] ?? $vm->metadata['observed_ips'][$family] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $addresses = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $addresses[] = trim($entry);
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * @return list<string>
     */
    private function resolveFamilyDns(?IpPool $pool): array
    {
        if ($pool === null || ! is_array($pool->dns_servers)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $dns): string => Cast::string($dns),
            $pool->dns_servers,
        ));
    }

    /**
     * Compute summary status across present address families with precedence:
     * mismatch > waiting > assigned > unverified > observed (unassigned only when no address is present).
     *
     * @param  list<string|null>  $presentStatuses
     */
    private function computeSummaryStatus(bool $hasAnyAddress, array $presentStatuses): string
    {
        if (! $hasAnyAddress) {
            return NetworkStatus::Unassigned->value;
        }

        $precedence = [
            NetworkStatus::Mismatch->value,
            NetworkStatus::Waiting->value,
            NetworkStatus::Assigned->value,
            NetworkStatus::Unverified->value,
            NetworkStatus::Observed->value,
        ];

        foreach ($precedence as $candidate) {
            if (in_array($candidate, $presentStatuses, true)) {
                return $candidate;
            }
        }

        return NetworkStatus::Assigned->value;
    }

    /**
     * Wrap settings_by_family in an object so Laravel JsonResource::filter() preserves '4'/'6' keys.
     *
     * @param  array<int|string, array{prefix: int|null, gateway: string|null, dns: list<string>, mode: string|null}>  $settingsByFamily
     */
    private function toSettingsByFamilyObject(array $settingsByFamily): stdClass
    {
        $obj = new stdClass;
        foreach ($settingsByFamily as $familyKey => $familySettings) {
            $prop = (string) $familyKey;
            $obj->{$prop} = $familySettings;
        }

        return $obj;
    }

    /**
     * Compute post-creation guest access capabilities from instance state, method, status, and image profile.
     *
     * @return array{
     *     can_reset_password: bool,
     *     can_manage_keys: bool,
     *     can_retry: bool,
     *     unavailable_reason: string|null,
     *     ssh_server: string|null,
     * }
     */
    private function computeCapabilities(VirtualMachine $vm, ?ImageTypeProfile $profile, ?AccessMethod $accessMethod): array
    {
        if ($vm->isSuspended()) {
            return [
                'can_reset_password' => false,
                'can_manage_keys' => false,
                'can_retry' => false,
                'unavailable_reason' => 'administratively_suspended',
                'ssh_server' => $profile?->ssh_server->value,
            ];
        }

        $isRunning = $vm->status->equals(Running::class);
        $isPending = $vm->access_status === AccessStatus::Pending;
        $supportsPostCreate = $profile !== null
            ? $profile->supportsPostCreateAccess()
            : ($accessMethod === AccessMethod::Exec);
        $sshServerAbsent = $profile?->ssh_server === SshServerMode::Absent;

        if (! $isRunning) {
            $unavailableReason = 'not_running';
        } elseif (! $supportsPostCreate) {
            $unavailableReason = 'no_agent';
        } elseif ($isPending) {
            $unavailableReason = 'access_pending';
        } else {
            $unavailableReason = null;
        }

        return [
            'can_reset_password' => $isRunning && $supportsPostCreate && ! $isPending,
            'can_manage_keys' => $isRunning && $supportsPostCreate && ! $isPending && ! $sshServerAbsent,
            'can_retry' => $isRunning && $vm->access_status === AccessStatus::Failed,
            'unavailable_reason' => $unavailableReason,
            'ssh_server' => $profile?->ssh_server->value,
        ];
    }
}
