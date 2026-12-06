<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Exceptions\Ipv6PoolUnavailableException;
use App\Models\IpPool;
use App\Queries\Ipam\GetPoolUtilizationQuery;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Selects eligible IPv4 (and matching IPv6) IP pools on a host under provisioning constraints.
 */
final readonly class ProvisioningPoolSelector
{
    public function __construct(
        private GetPoolUtilizationQuery $poolUtilizationQuery,
    ) {}

    /**
     * @param  list<int>  $ipFamilies
     * @return list<IpPool>
     *
     * @throws ValidationException
     * @throws Ipv6PoolUnavailableException
     */
    public function select(int $hostId, array $ipFamilies, bool $requiresNetworkLimits): array
    {
        $v4Classification = $this->classifyPools($hostId, 4, $requiresNetworkLimits);
        $eligibleV4 = $v4Classification['eligible'];
        $unsupportedLimitV4 = $v4Classification['unsupported'];

        if ($ipFamilies === [4]) {
            return [$this->selectSingleIpv4Pool($eligibleV4, $unsupportedLimitV4, $requiresNetworkLimits)];
        }

        if ($eligibleV4 === [] && ! ($requiresNetworkLimits && $unsupportedLimitV4 !== [])) {
            $this->throwNoFreeIp();
        }

        $v6Classification = $this->classifyPools($hostId, 6, $requiresNetworkLimits);
        $eligibleV6 = $v6Classification['eligible'];
        $unsupportedLimitV6 = $v6Classification['unsupported'];

        $pair = $this->findMatchingDualStackPair($eligibleV4, $eligibleV6);
        if ($pair !== null) {
            return $pair;
        }

        $this->throwDualStackFailure($eligibleV4, $unsupportedLimitV4, $unsupportedLimitV6, $requiresNetworkLimits);
    }

    /**
     * @return array{eligible: list<IpPool>, unsupported: list<IpPool>}
     */
    private function classifyPools(int $hostId, int $ipVersion, bool $requiresNetworkLimits): array
    {
        /** @var Collection<int, IpPool> $pools */
        $pools = IpPool::where('host_id', $hostId)
            ->where('active', true)
            ->where('ip_version', $ipVersion)
            ->orderBy('id', 'asc')
            ->get();

        $this->poolUtilizationQuery->attachToPools($pools);

        /** @var list<IpPool> $eligible */
        $eligible = [];
        /** @var list<IpPool> $unsupported */
        $unsupported = [];

        foreach ($pools as $candidate) {
            /** @var array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}|null $util */
            $util = $candidate->utilization;
            if ($util === null || ! $util['has_free']) {
                continue;
            }

            // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
            if ($requiresNetworkLimits && ! $candidate->network_mode->supportsBandwidthLimits()) {
                $unsupported[] = $candidate;

                continue;
            }

            $eligible[] = $candidate;
        }

        return ['eligible' => $eligible, 'unsupported' => $unsupported];
    }

    /**
     * @param  list<IpPool>  $eligibleV4
     * @param  list<IpPool>  $unsupportedLimitV4
     */
    private function selectSingleIpv4Pool(array $eligibleV4, array $unsupportedLimitV4, bool $requiresNetworkLimits): IpPool
    {
        if ($eligibleV4 !== []) {
            return $eligibleV4[0];
        }

        if ($requiresNetworkLimits && $unsupportedLimitV4 !== []) {
            $this->throwUnsupportedNetworkLimits();
        }

        $this->throwNoFreeIp();
    }

    /**
     * @param  list<IpPool>  $eligibleV4
     * @param  list<IpPool>  $eligibleV6
     * @return list<IpPool>|null
     */
    private function findMatchingDualStackPair(array $eligibleV4, array $eligibleV6): ?array
    {
        foreach ($eligibleV4 as $v4Pool) {
            $match = $this->findMatchingPool($v4Pool, $eligibleV6);
            if ($match !== null) {
                return [$v4Pool, $match];
            }
        }

        return null;
    }

    /**
     * @param  list<IpPool>  $candidates
     */
    private function findMatchingPool(IpPool $sourcePool, array $candidates): ?IpPool
    {
        foreach ($candidates as $candidate) {
            if ($sourcePool->network_mode === $candidate->network_mode && $sourcePool->parent_interface === $candidate->parent_interface) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  list<IpPool>  $eligibleV4
     * @param  list<IpPool>  $unsupportedLimitV4
     * @param  list<IpPool>  $unsupportedLimitV6
     */
    private function throwDualStackFailure(
        array $eligibleV4,
        array $unsupportedLimitV4,
        array $unsupportedLimitV6,
        bool $requiresNetworkLimits,
    ): never {
        if ($requiresNetworkLimits && $this->findMatchingDualStackPair($unsupportedLimitV4, $unsupportedLimitV6) !== null) {
            $this->throwUnsupportedNetworkLimits();
        }

        if ($eligibleV4 === []) {
            $this->throwUnsupportedNetworkLimits();
        }

        throw new Ipv6PoolUnavailableException;
    }

    private function throwUnsupportedNetworkLimits(): never
    {
        $message = 'Network bandwidth limits are not supported by manual or macvlan IP pools.';
        $exception = ValidationException::withMessages(['ip_pool' => [$message]]);
        $exception->response = response()->json([
            'message' => $message,
            'code' => 'NETWORK_LIMIT_NOT_SUPPORTED_MODE',
            'errors' => $exception->errors(),
        ], 422);

        throw $exception;
    }

    private function throwNoFreeIp(): never
    {
        throw ValidationException::withMessages([
            'ip_pool' => ['no free IP on this compute node (No available IP addresses in pool)'],
        ]);
    }
}
