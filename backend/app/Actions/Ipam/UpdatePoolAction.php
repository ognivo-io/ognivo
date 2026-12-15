<?php

declare(strict_types=1);

namespace App\Actions\Ipam;

use App\DTO\Network\UpdateIpPoolDTO;
use App\Enums\IpAllocationStatus;
use App\Enums\Network\NetworkMode;
use App\Exceptions\PoolAllocationConflictException;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Queries\Ipam\CheckPoolOverlapQuery;
use App\Services\Network\IpPoolConfigValidator;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\Support\Unchanged;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Update an existing IP pool, validating CIDR/range/gateway/exclusion changes against active allocations.
 *
 * Lock order:
 * 1. IpPool row (IpPool lockForUpdate) to serialize pool configuration mutations and allocation consistency checks.
 */
final readonly class UpdatePoolAction
{
    public function __construct(
        private CheckPoolOverlapQuery $overlapQuery,
    ) {}

    /**
     * @throws ValidationException
     * @throws PoolAllocationConflictException|\Throwable
     */
    public function handle(IpPool $pool, UpdateIpPoolDTO $dto): IpPool
    {
        return DB::transaction(function () use ($pool, $dto): IpPool {
            /** @var IpPool $lockedPool */
            $lockedPool = IpPool::where('id', $pool->id)->lockForUpdate()->firstOrFail();

            $this->assertIpVersionImmutable($lockedPool, $dto);

            $cooldownLimit = now()->subSeconds($lockedPool->cooldown_seconds);
            $activeOrCoolingQuery = $lockedPool->allocations()
                ->where(static function (Builder $query) use ($cooldownLimit): void {
                    $query->where('status', IpAllocationStatus::Allocated->value)
                        ->orWhere(static function (Builder $sub) use ($cooldownLimit): void {
                            $sub->where('status', IpAllocationStatus::Cooling->value)
                                ->where('released_at', '>', $cooldownLimit);
                        });
                });

            $hasAllocations = (clone $activeOrCoolingQuery)->count() > 0;
            $rawGateway = $dto->gateway !== Unchanged::Value ? $dto->gateway : $lockedPool->gateway;

            if ($hasAllocations) {
                $this->assertImmutableFieldsWhenAllocated($lockedPool, $dto, $rawGateway);
            }

            $fieldsToUpdate = $this->buildValidatedUpdateFields(
                $lockedPool,
                $dto,
                $activeOrCoolingQuery,
                $rawGateway,
                $hasAllocations,
            );

            $lockedPool->update($fieldsToUpdate);

            return $lockedPool->fresh(['host']) ?? $lockedPool;
        });
    }

    private function assertIpVersionImmutable(IpPool $lockedPool, UpdateIpPoolDTO $dto): void
    {
        if ($dto->ipVersion === Unchanged::Value || $dto->ipVersion === null || $dto->ipVersion === '') {
            return;
        }

        $requestedVersion = is_numeric($dto->ipVersion) ? (int) $dto->ipVersion : null;
        if ($requestedVersion === $lockedPool->ip_version) {
            return;
        }

        $translated = __('messages.ip.ip_version_immutable');

        throw ValidationException::withMessages([
            'ip_version' => [is_string($translated) ? $translated : 'IP version cannot be changed after the pool is created.'],
        ]);
    }

    private function assertImmutableFieldsWhenAllocated(
        IpPool $lockedPool,
        UpdateIpPoolDTO $dto,
        ?string $rawGateway,
    ): void {
        if ($dto->cidr !== Unchanged::Value && $this->normalizeCidrForCompare($dto->cidr) !== $lockedPool->cidr) {
            throw ValidationException::withMessages(['cidr' => ['CIDR cannot be modified when allocations exist in the pool.']]);
        }

        if ($dto->hostId !== Unchanged::Value && $dto->hostId !== $lockedPool->host_id) {
            throw ValidationException::withMessages(['host_id' => ['Host node cannot be modified when allocations exist in the pool.']]);
        }

        if ($dto->networkMode !== Unchanged::Value) {
            $requestedMode = $dto->networkMode instanceof NetworkMode ? $dto->networkMode->value : $dto->networkMode;
            if ($requestedMode !== $lockedPool->network_mode->value) {
                throw ValidationException::withMessages(['network_mode' => ['Network mode cannot be modified when allocations exist in the pool.']]);
            }
        }

        if ($dto->gateway === Unchanged::Value || ! $lockedPool->network_mode->isLayer2()) {
            return;
        }

        if ($this->normalizeIpForCompare($rawGateway) !== $lockedPool->gateway) {
            throw ValidationException::withMessages(['gateway' => ['Gateway cannot be modified when allocations exist in bridged or macvlan pools.']]);
        }
    }

    private function normalizeCidrForCompare(string $cidr): string
    {
        try {
            return Cidr::fromString($cidr)->toString();
        } catch (InvalidCidrException) {
            return $cidr;
        }
    }

    private function normalizeIpForCompare(?string $ip): ?string
    {
        if ($ip === null) {
            return null;
        }

        try {
            return IpAddress::fromString($ip)->toString();
        } catch (InvalidIpAddressException) {
            return $ip;
        }
    }

    /**
     * @param  HasMany<IpAllocation, IpPool>  $activeOrCoolingQuery
     * @return array<string, mixed>
     *
     * @throws PoolAllocationConflictException
     */
    private function buildValidatedUpdateFields(
        IpPool $lockedPool,
        UpdateIpPoolDTO $dto,
        HasMany $activeOrCoolingQuery,
        ?string $rawGateway,
        bool $hasAllocations,
    ): array {
        $effectiveCidrRaw = $dto->cidr !== Unchanged::Value ? $dto->cidr : $lockedPool->cidr;
        $effectiveHostId = $dto->hostId !== Unchanged::Value ? $dto->hostId : $lockedPool->host_id;
        $effectiveIsPublic = $dto->isPublic !== Unchanged::Value ? $dto->isPublic : $lockedPool->is_public;
        $effectiveMode = $this->resolveEffectiveMode($lockedPool, $dto);
        $excludedRaw = $dto->excludedIps !== Unchanged::Value ? ($dto->excludedIps ?? []) : ($lockedPool->excluded_ips ?? []);
        $calculatedRange = $this->resolveCalculatedRangeIfCidrChanged($lockedPool, $effectiveCidrRaw);

        $firstUsableRaw = $dto->firstUsable !== Unchanged::Value
            ? $dto->firstUsable
            : ($calculatedRange !== null ? $calculatedRange['first'] : $lockedPool->first_usable);
        $lastUsableRaw = $dto->lastUsable !== Unchanged::Value
            ? $dto->lastUsable
            : ($calculatedRange !== null ? $calculatedRange['last'] : $lockedPool->last_usable);

        $configErrors = IpPoolConfigValidator::validate(
            $effectiveMode,
            $effectiveCidrRaw,
            $rawGateway,
            $excludedRaw,
            $firstUsableRaw,
            $lastUsableRaw,
            $lockedPool->ip_version,
        );
        if ($configErrors !== []) {
            throw ValidationException::withMessages($configErrors);
        }

        $effectiveCidr = Cidr::fromString($effectiveCidrRaw)->toString();
        $firstUsable = IpAddress::fromString((string) $firstUsableRaw)->toString();
        $lastUsable = IpAddress::fromString((string) $lastUsableRaw)->toString();
        $gateway = $rawGateway !== null ? IpAddress::fromString($rawGateway)->toString() : null;
        /** @var list<string> $excluded */
        $excluded = array_map(
            static fn (string $ip): string => IpAddress::fromString($ip)->toString(),
            $excludedRaw,
        )
                |> array_unique(...)
                |> array_values(...);

        $this->assertNoPoolOverlap($effectiveCidr, $effectiveHostId, $effectiveIsPublic, $lockedPool->id);
        $this->assertAllocationsWithinRange($activeOrCoolingQuery, $firstUsable, $lastUsable);
        $this->assertNoGatewayOrExclusionConflict($lockedPool, $dto, $gateway, $excluded);

        return $this->assembleUpdatePayload(
            $lockedPool,
            $dto,
            $effectiveCidr,
            $effectiveIsPublic,
            $gateway,
            $firstUsable,
            $lastUsable,
            $excluded,
            $hasAllocations,
        );
    }

    private function resolveEffectiveMode(IpPool $lockedPool, UpdateIpPoolDTO $dto): NetworkMode
    {
        if ($dto->networkMode instanceof NetworkMode) {
            return $dto->networkMode;
        }

        if (is_string($dto->networkMode)) {
            return NetworkMode::tryFrom($dto->networkMode) ?? $lockedPool->network_mode;
        }

        return $lockedPool->network_mode;
    }

    /**
     * @return array{first: string, last: string}|null
     */
    private function resolveCalculatedRangeIfCidrChanged(IpPool $lockedPool, string $effectiveCidrRaw): ?array
    {
        if ($this->normalizeCidrForCompare($effectiveCidrRaw) === $lockedPool->cidr) {
            return null;
        }

        try {
            $parsedNewCidr = Cidr::fromString($effectiveCidrRaw);
            if ($parsedNewCidr->family() !== $lockedPool->ip_version) {
                return null;
            }

            $usable = $parsedNewCidr->defaultUsableRange();

            return [
                'first' => $usable['first']->toString(),
                'last' => $usable['last']->toString(),
            ];
        } catch (InvalidCidrException) {
            return null;
        }
    }

    private function assertNoPoolOverlap(string $effectiveCidr, int $effectiveHostId, bool $effectiveIsPublic, int $poolId): void
    {
        $conflictingPool = $this->overlapQuery->findConflict($effectiveCidr, $effectiveHostId, $effectiveIsPublic, $poolId);
        if ($conflictingPool === null) {
            return;
        }

        throw ValidationException::withMessages([
            'cidr' => [sprintf(
                "Subnet '%s' overlaps with existing pool '%s' (ID #%d, CIDR %s).",
                $effectiveCidr,
                $conflictingPool->name,
                $conflictingPool->id,
                $conflictingPool->cidr,
            )],
        ]);
    }

    /**
     * @param  HasMany<IpAllocation, IpPool>  $activeOrCoolingQuery
     */
    private function assertAllocationsWithinRange(HasMany $activeOrCoolingQuery, string $firstUsable, string $lastUsable): void
    {
        $firstAddr = IpAddress::fromString($firstUsable);
        $lastAddr = IpAddress::fromString($lastUsable);
        $allocations = (clone $activeOrCoolingQuery)->get(['ip_string']);

        foreach ($allocations as $alloc) {
            $this->assertSingleAllocationWithinRange($alloc, $firstAddr, $lastAddr, $firstUsable, $lastUsable);
        }
    }

    private function assertSingleAllocationWithinRange(
        IpAllocation $alloc,
        IpAddress $firstAddr,
        IpAddress $lastAddr,
        string $firstUsable,
        string $lastUsable,
    ): void {
        try {
            $allocAddr = IpAddress::fromString($alloc->ip_string);
        } catch (InvalidIpAddressException) {
            return;
        }

        if ($allocAddr->family() === $firstAddr->family() && ($allocAddr->compare($firstAddr) < 0 || $allocAddr->compare($lastAddr) > 0)) {
            throw ValidationException::withMessages([
                'first_usable' => [sprintf(
                    'Cannot adjust IP range: existing allocation %s falls outside the new range (%s - %s).',
                    $alloc->ip_string,
                    $firstUsable,
                    $lastUsable,
                )],
            ]);
        }
    }

    /**
     * @param  list<string>  $excluded
     *
     * @throws PoolAllocationConflictException
     */
    private function assertNoGatewayOrExclusionConflict(
        IpPool $lockedPool,
        UpdateIpPoolDTO $dto,
        ?string $gateway,
        array $excluded,
    ): void {
        if ($dto->gateway === Unchanged::Value && $dto->excludedIps === Unchanged::Value) {
            return;
        }

        $activeAllocations = $lockedPool->allocations()
            ->where('status', IpAllocationStatus::Allocated->value)
            ->get(['id', 'ip_string']);

        foreach ($activeAllocations as $alloc) {
            $allocIp = $this->normalizeIpForCompare($alloc->ip_string) ?? $alloc->ip_string;

            if ($gateway !== null && $gateway === $allocIp) {
                throw new PoolAllocationConflictException($alloc->id, $allocIp, 'gateway');
            }

            if (in_array($allocIp, $excluded, true)) {
                throw new PoolAllocationConflictException($alloc->id, $allocIp, 'excluded_ips');
            }
        }
    }

    /**
     * @param  list<string>  $excluded
     * @return array<string, mixed>
     */
    private function assembleUpdatePayload(
        IpPool $lockedPool,
        UpdateIpPoolDTO $dto,
        string $effectiveCidr,
        bool $effectiveIsPublic,
        ?string $gateway,
        string $firstUsable,
        string $lastUsable,
        array $excluded,
        bool $hasAllocations,
    ): array {
        $fieldsToUpdate = [
            'name' => $dto->name !== Unchanged::Value ? $dto->name : $lockedPool->name,
            'description' => $dto->description !== Unchanged::Value ? $dto->description : $lockedPool->description,
            'dns_servers' => $dto->dnsServers !== Unchanged::Value ? $dto->dnsServers : $lockedPool->dns_servers,
            'cooldown_seconds' => $dto->cooldownSeconds !== Unchanged::Value ? $dto->cooldownSeconds : $lockedPool->cooldown_seconds,
            'active' => $dto->active !== Unchanged::Value && $dto->active !== null ? $dto->active : $lockedPool->active,
            'is_public' => $effectiveIsPublic,
            'gateway' => $gateway,
            'first_usable' => $firstUsable,
            'last_usable' => $lastUsable,
        ];

        if ($dto->excludedIps !== Unchanged::Value) {
            $fieldsToUpdate['excluded_ips'] = $excluded;
        }

        if (! $hasAllocations) {
            $this->appendStructuralFields($fieldsToUpdate, $dto, $effectiveCidr);
        }

        if ($dto->parentInterface !== Unchanged::Value) {
            $fieldsToUpdate['parent_interface'] = $dto->parentInterface ?? '';
        }

        return $fieldsToUpdate;
    }

    /**
     * @param  array<string, mixed>  $fieldsToUpdate
     */
    private function appendStructuralFields(array &$fieldsToUpdate, UpdateIpPoolDTO $dto, string $effectiveCidr): void
    {
        if ($dto->cidr !== Unchanged::Value) {
            $fieldsToUpdate['cidr'] = $effectiveCidr;
            $fieldsToUpdate['subnet'] = $effectiveCidr;
        }

        if ($dto->hostId !== Unchanged::Value) {
            $fieldsToUpdate['host_id'] = $dto->hostId;
        }

        if ($dto->networkMode !== Unchanged::Value) {
            $fieldsToUpdate['network_mode'] = $dto->networkMode instanceof NetworkMode
                ? $dto->networkMode->value
                : $dto->networkMode;
        }
    }
}
