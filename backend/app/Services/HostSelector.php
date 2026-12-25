<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Hypervisor\CapacitySource;
use App\Enums\Network\NetworkMode;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use App\Enums\Vm\InstanceType;
use App\Exceptions\Ipv6PoolUnavailableException;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpPool;
use App\Models\VirtualMachine;
use App\Queries\Ipam\GetPoolUtilizationQuery;
use App\Services\Storage\PoolCapacityGuard;
use App\Services\Storage\StoragePoolPlacementSelector;
use App\States\Host\FingerprintMismatch;
use App\States\Host\NotTrusted;
use App\States\Host\Ok;
use App\States\Host\Unreachable;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Service selecting the optimal compute host for VM provisioning based on health,
 * image availability, IP capacity, and committed resource load with overcommit factors.
 */
class HostSelector
{
    public function __construct(
        private readonly GetPoolUtilizationQuery $poolUtilizationQuery,
        private readonly HostCapacityGuard $capacityGuard = new HostCapacityGuard,
        private readonly PoolCapacityGuard $poolCapacityGuard = new PoolCapacityGuard,
        private readonly StoragePoolPlacementSelector $poolPlacementSelector = new StoragePoolPlacementSelector,
    ) {}

    /**
     * Select the optimal compute node given provisioning filters.
     *
     * @param array{
     *     os_image?: string|Image|null,
     *     image?: string|Image|null,
     *     instance_type?: string|null,
     *     cpu_cores?: int|null,
     *     ram_mb?: int|null,
     *     disk_gb?: int|null,
     *     requires_network_limits?: bool
     * } $filters
     * @param  list<int>  $ipFamilies
     */
    public function select(array $filters = [], array $ipFamilies = [4]): ?Host
    {
        $query = Host::query()
            ->with('storagePools')
            ->where('is_active', true)
            ->where('status', Ok::$name)
            ->whereNotIn('status', [FingerprintMismatch::$name, NotTrusted::$name, Unreachable::$name])
            ->where('capacity_source', '!=', CapacitySource::Unknown)
            ->where('total_cpu_cores', '>', 0)
            ->where('total_ram_mb', '>', 0)
            ->whereHas('storagePools', static function (Builder $poolQuery): void {
                $poolQuery->where('is_active', true)
                    ->where('status', StoragePoolStatus::Created->value)
                    ->whereIn('usage', [
                        StoragePoolUsage::Instances->value,
                        StoragePoolUsage::InstancesAndVolumes->value,
                    ])
                    ->where('total_gb', '>', 0);
            });

        $isLocalOrTesting = app()->environment('local', 'testing')
            || in_array(config('app.env'), ['local', 'testing'], true);

        if (! $isLocalOrTesting) {
            $query->where('driver', '!=', 'fake');
        }

        $imageName = $filters['os_image'] ?? ($filters['image'] ?? null);
        if ($imageName instanceof Image) {
            $imageName = $imageName->name;
        }

        if (is_string($imageName) && $imageName !== '') {
            $image = Image::where('name', $imageName)->where('enabled', true)->first();
            if ($image === null) {
                return null;
            }

            $query->whereHas('images', function (Builder $q) use ($image): void {
                $q->where('images.id', $image->id)->where('images.enabled', true);
            });
        }

        /** @var Collection<int, Host> $candidateHosts */
        $candidateHosts = $query->get();

        if ($candidateHosts->isEmpty()) {
            return null;
        }

        $reqCpu = max(1, $filters['cpu_cores'] ?? 1);
        $reqRam = max(1, $filters['ram_mb'] ?? 1024);
        $reqDisk = max(1, $filters['disk_gb'] ?? 10);
        $requiresNetworkLimits = (bool) ($filters['requires_network_limits'] ?? false);
        $instanceType = InstanceType::tryFromNormalized($filters['instance_type'] ?? null);

        // Filter candidates that have eligible free pools for all requested IP families, CPU/RAM, and root pool capacity
        $eligibleHosts = [];
        foreach ($candidateHosts as $host) {
            if (! $this->hostHasFreeIpPool($host, $requiresNetworkLimits, $ipFamilies)) {
                continue;
            }

            if (! $this->capacityGuard->canFit($host, $reqCpu, $reqRam, $reqDisk, lock: false, instanceType: $instanceType)) {
                continue;
            }

            if ($instanceType !== null && $this->poolPlacementSelector->selectForHost($host, $instanceType, $reqDisk) === null) {
                continue;
            }

            $eligibleHosts[] = $host;
        }

        if (empty($eligibleHosts)) {
            return null;
        }

        return $this->pickLeastLoadedHost($eligibleHosts);
    }

    /**
     * Validate that an explicitly specified host meets all provisioning requirements.
     *
     * @param array{
     *     os_image?: string|Image|null,
     *     image?: string|Image|null,
     *     instance_type?: string|null,
     *     cpu_cores?: int|null,
     *     ram_mb?: int|null,
     *     disk_gb?: int|null,
     *     requires_network_limits?: bool
     * } $filters
     * @param  list<int>  $ipFamilies
     *
     * @throws ValidationException
     * @throws Ipv6PoolUnavailableException
     */
    public function validateHost(Host $host, array $filters = [], array $ipFamilies = [4]): void
    {
        if (! $host->is_active) {
            throw ValidationException::withMessages([
                'host_id' => [__('messages.host.not_active_or_available')],
            ]);
        }

        if (! $host->status->equals(Ok::class)) {
            throw ValidationException::withMessages([
                'host_id' => ['The selected compute node is not healthy or available.'],
            ]);
        }

        $isLocalOrTesting = app()->environment('local', 'testing')
            || in_array(config('app.env'), ['local', 'testing'], true);

        if (! $isLocalOrTesting && $host->driver === 'fake') {
            throw ValidationException::withMessages([
                'host_id' => ['Fake driver compute nodes are not permitted in this environment.'],
            ]);
        }

        $imageName = $filters['os_image'] ?? ($filters['image'] ?? null);
        if ($imageName instanceof Image) {
            $imageName = $imageName->name;
        }

        if (is_string($imageName) && $imageName !== '') {
            $image = Image::where('name', $imageName)->where('enabled', true)->first();
            if ($image === null) {
                throw ValidationException::withMessages([
                    'os_image' => ['The selected image is not in the allowlist or is disabled.'],
                ]);
            }

            if (! $image->hosts()->where('hosts.id', $host->id)->exists()) {
                throw ValidationException::withMessages([
                    'os_image' => ['The selected image is not available on the chosen compute node.'],
                ]);
            }
        }

        $cpu = max(0, $filters['cpu_cores'] ?? 0);
        $ram = max(0, $filters['ram_mb'] ?? 0);
        $disk = max(0, $filters['disk_gb'] ?? 0);
        $instanceType = InstanceType::tryFromNormalized($filters['instance_type'] ?? null);

        if ($cpu > 0 || $ram > 0 || $disk > 0) {
            $this->capacityGuard->check($host, $cpu, $ram, $disk, lock: false, instanceType: $instanceType);
        } elseif (! $this->capacityGuard->hasKnownCapacity($host)) {
            throw ValidationException::withMessages([
                'host_id' => [__('messages.host.capacity_unknown')],
            ]);
        }

        $requiresNetworkLimits = (bool) ($filters['requires_network_limits'] ?? false);
        if ($requiresNetworkLimits && ! $this->hostHasFreeIpPool($host, true, $ipFamilies)) {
            if ($this->hostHasFreeIpPool($host, false, $ipFamilies)) {
                // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
                $exception = ValidationException::withMessages([
                    'ip_pool' => ['Network bandwidth limits are not supported by any available IP pool on the selected compute node (manual or macvlan mode).'],
                ]);
                $exception->response = response()->json([
                    'message' => 'Network bandwidth limits are not supported on hosts with only manual or macvlan IP pools.',
                    'code' => 'NETWORK_LIMIT_NOT_SUPPORTED_MODE',
                    'errors' => $exception->errors(),
                ], 422);

                throw $exception;
            }

            if (in_array(6, $ipFamilies, true) && $this->hostHasFreeIpPool($host, true, [4])) {
                throw new Ipv6PoolUnavailableException;
            }

            throw ValidationException::withMessages([
                'ip_pool' => ['no free IP on this compute node (No available IP addresses in pool)'],
            ]);
        }

        if (! $requiresNetworkLimits && in_array(6, $ipFamilies, true) && ! $this->hostHasFreeIpPool($host, false, $ipFamilies)) {
            if ($this->hostHasFreeIpPool($host, false, [4])) {
                throw new Ipv6PoolUnavailableException;
            }

            throw ValidationException::withMessages([
                'ip_pool' => ['no free IP on this compute node (No available IP addresses in pool)'],
            ]);
        }
    }

    /**
     * Check if a host has active IP pool(s) with free addresses for all requested IP families.
     *
     * @param  list<int>  $ipFamilies
     */
    public function hostHasFreeIpPool(Host $host, bool $requiresNetworkLimits = false, array $ipFamilies = [4]): bool
    {
        $families = array_values(array_unique($ipFamilies));
        if ($families === []) {
            return false;
        }

        if ($families === [4] || $families === [6]) {
            $family = $families[0];
            $query = IpPool::where('host_id', $host->id)
                ->where('active', true)
                ->where('ip_version', $family);

            if ($requiresNetworkLimits) {
                // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
                $query->whereNotIn('network_mode', NetworkMode::bandwidthUnsupportedValues());
            }

            /** @var Collection<int, IpPool> $activePools */
            $activePools = $query->orderBy('id', 'asc')->get();
            if ($activePools->isEmpty()) {
                return false;
            }

            $this->poolUtilizationQuery->attachToPools($activePools);

            foreach ($activePools as $pool) {
                /** @var array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}|null $util */
                $util = $pool->utilization;
                if ($util !== null && $util['has_free']) {
                    return true;
                }
            }

            return false;
        }

        return $this->hasCompatibleDualStackPair($host, $requiresNetworkLimits);
    }

    /**
     * Determine which IP families are currently available for provisioning on the given host.
     *
     * @return list<int>
     */
    public function availableIpFamilies(Host $host, bool $requiresNetworkLimits = false): array
    {
        [$freeV4Pools, $freeV6Pools] = $this->loadFreePoolsByFamily($host, $requiresNetworkLimits);

        if ($freeV4Pools === []) {
            return [];
        }

        if ($this->hasCompatiblePoolPair($freeV4Pools, $freeV6Pools)) {
            return [4, 6];
        }

        return [4];
    }

    private function hasCompatibleDualStackPair(Host $host, bool $requiresNetworkLimits): bool
    {
        [$freeV4Pools, $freeV6Pools] = $this->loadFreePoolsByFamily($host, $requiresNetworkLimits);

        return $this->hasCompatiblePoolPair($freeV4Pools, $freeV6Pools);
    }

    /**
     * @return array{0: list<IpPool>, 1: list<IpPool>}
     */
    private function loadFreePoolsByFamily(Host $host, bool $requiresNetworkLimits): array
    {
        $query = IpPool::where('host_id', $host->id)
            ->where('active', true)
            ->whereIn('ip_version', [4, 6]);

        if ($requiresNetworkLimits) {
            // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
            $query->whereNotIn('network_mode', ['manual', 'macvlan']);
        }

        /** @var Collection<int, IpPool> $activePools */
        $activePools = $query->orderBy('id', 'asc')->get();
        if ($activePools->isEmpty()) {
            return [[], []];
        }

        $this->poolUtilizationQuery->attachToPools($activePools);

        /** @var list<IpPool> $freeV4 */
        $freeV4 = [];
        /** @var list<IpPool> $freeV6 */
        $freeV6 = [];

        foreach ($activePools as $pool) {
            /** @var array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}|null $util */
            $util = $pool->utilization;
            if ($util === null || ! $util['has_free']) {
                continue;
            }

            if ($pool->ip_version === 4) {
                $freeV4[] = $pool;
            } elseif ($pool->ip_version === 6) {
                $freeV6[] = $pool;
            }
        }

        return [$freeV4, $freeV6];
    }

    /**
     * @param  list<IpPool>  $freeV4Pools
     * @param  list<IpPool>  $freeV6Pools
     */
    private function hasCompatiblePoolPair(array $freeV4Pools, array $freeV6Pools): bool
    {
        foreach ($freeV4Pools as $v4Pool) {
            foreach ($freeV6Pools as $v6Pool) {
                if (
                    $v4Pool->network_mode === $v6Pool->network_mode
                    && $v4Pool->parent_interface === $v6Pool->parent_interface
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Among candidate hosts, choose the least loaded one based on committed resources
     * divided by host totals (when available) with overcommit factors, tie-breaking by id.
     *
     * @param  list<Host>  $hosts
     */
    private function pickLeastLoadedHost(array $hosts): Host
    {
        $hostIds = array_map(fn (Host $h) => $h->id, $hosts);

        $usagesQuery = DB::table('virtual_machines')
            ->whereIn('host_id', $hostIds);
        VirtualMachine::applyConsumingResourcesConstraint($usagesQuery);
        $usages = $usagesQuery
            ->groupBy('host_id')
            ->selectRaw('host_id, COALESCE(SUM(cpu_cores), 0) as cpu, COALESCE(SUM(ram_mb), 0) as ram, COALESCE(SUM(disk_gb), 0) as disk')
            ->get()
            ->keyBy('host_id');

        $reserves = $this->capacityGuard->getHostReserves();

        $scored = [];
        foreach ($hosts as $host) {
            $usage = $usages->get($host->id);
            $committedCpu = Cast::float($usage->cpu ?? 0);
            $committedRam = Cast::float($usage->ram ?? 0);
            $committedDisk = Cast::float($usage->disk ?? 0);

            $cpuOvercommit = $host->cpu_overcommit > 0.0 ? $host->cpu_overcommit : 1.0;
            $ramOvercommit = $host->ram_overcommit > 0.0 ? $host->ram_overcommit : 1.0;
            $diskAggregate = $this->poolCapacityGuard->getHostDiskAggregate($host);

            $hasTotals = ($host->total_cpu_cores > 0 || $host->total_ram_mb > 0 || $diskAggregate['total_gb'] > 0);

            if ($hasTotals) {
                $effectiveCpu = max(1.0, ((float) $host->total_cpu_cores * $cpuOvercommit) - (float) $reserves['cpu']);
                $effectiveRam = max(1.0, ((float) $host->total_ram_mb * $ramOvercommit) - (float) $reserves['ram']);
                $effectiveDisk = max(1.0, (float) $diskAggregate['max_allocatable_gb']);

                $cpuScore = $host->total_cpu_cores > 0
                    ? ($committedCpu / $effectiveCpu)
                    : 0.0;
                $ramScore = $host->total_ram_mb > 0
                    ? ($committedRam / $effectiveRam)
                    : 0.0;
                $diskScore = $diskAggregate['total_gb'] > 0
                    ? ((float) $diskAggregate['committed_gb'] / $effectiveDisk)
                    : 0.0;

                $load = ($cpuScore + $ramScore + $diskScore) / 3.0;
            } else {
                $load = $committedCpu + ($committedRam / 1024.0) + $committedDisk;
            }

            $scored[] = [
                'host' => $host,
                'load' => $load,
                'id' => $host->id,
            ];
        }

        usort($scored, function (array $a, array $b): int {
            if (abs($a['load'] - $b['load']) > 0.000001) {
                return $a['load'] <=> $b['load'];
            }

            return $a['id'] <=> $b['id'];
        });

        return $scored[0]['host'];
    }
}
