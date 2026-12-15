<?php

declare(strict_types=1);

namespace App\Actions\Ipam;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Exceptions\IpPoolExhaustedException;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\Support\Network\MacAddressGenerator;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use stdClass;

/**
 * Atomically allocate the lowest available IP address in a pool for a virtual machine.
 *
 * Lock order:
 * 1. IpPool row (IpPool lockForUpdate) to serialize concurrent allocations within the pool.
 */
final readonly class AllocateIpAction
{
    public function __construct(
        private MacAddressGenerator $macGenerator,
        private ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * @throws IpPoolExhaustedException|\Throwable
     */
    public function handle(IpPool $pool, VirtualMachine $vm, User $user, ?string $mac = null): IpAllocation
    {
        return DB::transaction(function () use ($pool, $vm, $user, $mac): IpAllocation {
            /** @var IpPool $lockedPool */
            $lockedPool = IpPool::where('id', $pool->id)->lockForUpdate()->firstOrFail();

            if (! $lockedPool->active) {
                throw new IpPoolExhaustedException('The selected IP pool is disabled.');
            }

            [$first, $last] = $this->parsePoolBoundaries($lockedPool);
            $excluded = $lockedPool->effectiveExcludedAddresses();
            $cooldownLimit = now()->subSeconds($lockedPool->cooldown_seconds);

            $occupiedRows = $this->queryOccupiedRows($lockedPool->id, $cooldownLimit);
            $candidate = $this->findLowestAvailableAddress($lockedPool, $first, $last, $excluded, $occupiedRows);

            $candidateIp = $candidate->toString();
            $resolvedMac = ($mac !== null && $mac !== '') ? $mac : $this->macGenerator->generate();

            /** @var IpAllocation $allocation */
            $allocation = IpAllocation::updateOrCreate(
                [
                    'pool_id' => $lockedPool->id,
                    'address' => $candidate->packed(),
                ],
                [
                    'ip_string' => $candidateIp,
                    'ip_version' => $lockedPool->ip_version,
                    'virtual_machine_id' => $vm->id,
                    'user_id' => $user->id,
                    'mac_address' => $resolvedMac,
                    'status' => IpAllocationStatus::Allocated,
                    'allocated_at' => now(),
                    'released_at' => null,
                ],
            );

            $this->syncVmNetworkColumns($vm, $lockedPool->ip_version, $candidateIp);
            $this->recordAudit($allocation, $candidateIp, $lockedPool, $vm, $user);

            return $allocation;
        });
    }

    /**
     * @return array{IpAddress, IpAddress}
     */
    private function parsePoolBoundaries(IpPool $lockedPool): array
    {
        try {
            $cidr = Cidr::fromString((string) $lockedPool->cidr);
            $first = IpAddress::fromString((string) $lockedPool->first_usable);
            $last = IpAddress::fromString((string) $lockedPool->last_usable);
        } catch (InvalidCidrException|InvalidIpAddressException) {
            throw new IpPoolExhaustedException('Invalid IP pool boundary configuration.');
        }

        if ($first->family() !== $cidr->family() || $last->family() !== $cidr->family() || $first->compare($last) > 0) {
            throw new IpPoolExhaustedException('Invalid IP pool boundary configuration.');
        }

        return [$first, $last];
    }

    /**
     * @return LazyCollection<int, stdClass>
     */
    private function queryOccupiedRows(int $poolId, CarbonInterface $cooldownLimit): LazyCollection
    {
        return DB::table('ip_allocations')
            ->where('pool_id', $poolId)
            ->where(static function (QueryBuilder $query) use ($cooldownLimit): void {
                $query->where('status', IpAllocationStatus::Allocated->value)
                    ->orWhere(static function (QueryBuilder $sub) use ($cooldownLimit): void {
                        $sub->where('status', IpAllocationStatus::Cooling->value)
                            ->whereNotNull('released_at')
                            ->where('released_at', '>', $cooldownLimit);
                    });
            })
            ->select('address')
            ->orderBy('address', 'asc')
            ->cursor();
    }

    /**
     * @param  list<IpAddress>  $excluded
     * @param  LazyCollection<int, stdClass>  $occupiedRows
     */
    private function findLowestAvailableAddress(
        IpPool $lockedPool,
        IpAddress $first,
        IpAddress $last,
        array $excluded,
        LazyCollection $occupiedRows,
    ): IpAddress {
        $excludedIdx = 0;
        $cursor = $this->advanceExcluded($first, $last, $excluded, $excludedIdx);

        foreach ($occupiedRows as $row) {
            if ($cursor === null || $cursor->compare($last) > 0) {
                break;
            }

            $occAddr = $this->parseOccupiedAddress($row, $first->family());
            if ($occAddr === null) {
                continue;
            }

            $cmp = $occAddr->compare($cursor);
            if ($cmp < 0) {
                continue;
            }

            if ($cmp > 0) {
                break;
            }

            $cursor = $this->advanceExcluded($cursor->next(), $last, $excluded, $excludedIdx);
        }

        if ($cursor === null || $cursor->compare($last) > 0) {
            throw new IpPoolExhaustedException(sprintf('No available IP addresses in pool "%s" for host #%d.', $lockedPool->name, $lockedPool->host_id));
        }

        return $cursor;
    }

    /**
     * @param  list<IpAddress>  $excluded
     */
    private function advanceExcluded(?IpAddress $cursor, IpAddress $last, array $excluded, int &$excludedIdx): ?IpAddress
    {
        $excludedCount = count($excluded);

        while ($cursor !== null && $cursor->compare($last) <= 0 && $excludedIdx < $excludedCount) {
            $cmp = $excluded[$excludedIdx]->compare($cursor);
            if ($cmp < 0) {
                $excludedIdx++;

                continue;
            }

            if ($cmp === 0) {
                $cursor = $cursor->next();
                $excludedIdx++;

                continue;
            }

            break;
        }

        return $cursor;
    }

    private function parseOccupiedAddress(stdClass $row, int $expectedFamily): ?IpAddress
    {
        if (! property_exists($row, 'address') || ! is_string($row->address)) {
            return null;
        }

        try {
            $occAddr = IpAddress::fromPacked($row->address);
        } catch (InvalidIpAddressException) {
            return null;
        }

        return $occAddr->family() === $expectedFamily ? $occAddr : null;
    }

    private function syncVmNetworkColumns(VirtualMachine $vm, int $ipVersion, string $candidateIp): void
    {
        if ($ipVersion === 6) {
            $vm->ipv6_address = $candidateIp;
            $vm->ipv6_network_status = NetworkStatus::Assigned;
            $vm->save();

            return;
        }

        $vm->ipv4_address = $candidateIp;
        $vm->network_status = NetworkStatus::Assigned;
        $vm->save();
    }

    private function recordAudit(
        IpAllocation $allocation,
        string $candidateIp,
        IpPool $lockedPool,
        VirtualMachine $vm,
        User $user,
    ): void {
        ($this->auditLogger ?? app(AuditLogger::class))->record(new AuditEntry(
            action: AuditAction::IpAllocated,
            outcome: AuditOutcome::Success,
            subject: $allocation,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'ip' => $candidateIp,
                'family' => $lockedPool->ip_version,
                'virtual_machine_id' => $vm->id,
                'pool_id' => $lockedPool->id,
            ],
        ));
    }
}
