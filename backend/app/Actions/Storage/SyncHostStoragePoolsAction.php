<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\ValueObjects\Hypervisor\DiscoveredStoragePool;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Persists a verified storage pool discovery list onto host_storage_pools.
 *
 * On initial onboarding (host has zero existing pool rows), activates only the default
 * root-capable candidate (`default` if present and root-capable, else first alphabetically).
 * All other newly discovered pools start inactive with `needs_review = true`.
 */
final readonly class SyncHostStoragePoolsAction
{
    public function __construct(
        private AuditLogger $auditLogger,
    ) {}

    /**
     * @param  list<DiscoveredStoragePool>  $discoveredPools
     * @return int Number of newly discovered pools inserted.
     */
    public function handle(Host $host, array $discoveredPools): int
    {
        return DB::transaction(fn (): int => $this->syncWithinTransaction($host, $discoveredPools));
    }

    /**
     * @param  list<DiscoveredStoragePool>  $discoveredPools
     */
    private function syncWithinTransaction(Host $host, array $discoveredPools): int
    {
        $existing = HostStoragePool::query()
            ->where('host_id', $host->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('name');

        $isInitialOnboarding = $existing->isEmpty();
        $defaultCandidateName = $isInitialOnboarding ? $this->selectInitialDefaultCandidate($discoveredPools) : null;
        $now = now();
        $newlyDiscovered = 0;

        /** @var array<string, true> $seenNames */
        $seenNames = [];

        foreach ($discoveredPools as $discovered) {
            $seenNames[$discovered->name] = true;
            $pool = $existing->get($discovered->name);

            if ($pool instanceof HostStoragePool) {
                $this->updateExistingPool($pool, $discovered, $now);

                continue;
            }

            $isDefaultCandidate = $defaultCandidateName !== null && $discovered->name === $defaultCandidateName;
            $this->insertDiscoveredPool($host, $discovered, $isDefaultCandidate, $now);
            $newlyDiscovered++;
        }

        /** @var array<string, HostStoragePool> $existingByName */
        $existingByName = [];
        foreach ($existing as $poolName => $existingPool) {
            /** @var HostStoragePool $existingPool */
            $existingByName[(string) $poolName] = $existingPool;
        }

        $this->markMissingPools($existingByName, $seenNames, $now);

        return $newlyDiscovered;
    }

    /**
     * @param  list<DiscoveredStoragePool>  $discoveredPools
     */
    private function selectInitialDefaultCandidate(array $discoveredPools): ?string
    {
        $rootCandidates = [];

        foreach ($discoveredPools as $pool) {
            if ($pool->driver->supportsRoot() && $pool->status->isHealthy()) {
                $rootCandidates[] = $pool->name;
            }
        }

        if ($rootCandidates === []) {
            return null;
        }

        if (in_array('default', $rootCandidates, true)) {
            return 'default';
        }

        sort($rootCandidates);

        return $rootCandidates[0];
    }

    private function updateExistingPool(
        HostStoragePool $pool,
        DiscoveredStoragePool $discovered,
        CarbonInterface $now,
    ): void {
        HostStoragePool::withoutAuditing(function () use ($pool, $discovered, $now): void {
            $pool->fill([
                'driver' => $discovered->driver,
                'status' => $discovered->status,
                'driver_config' => $discovered->driverConfig !== [] ? $discovered->driverConfig : null,
                'total_gb' => max(0, $discovered->totalGb),
                'used_gb' => max(0, $discovered->usedGb),
                'synced_at' => $now,
            ]);
            $pool->save();
        });
    }

    private function insertDiscoveredPool(
        Host $host,
        DiscoveredStoragePool $discovered,
        bool $isDefaultCandidate,
        CarbonInterface $now,
    ): void {
        $usage = $discovered->driver->supportsRoot()
            ? StoragePoolUsage::InstancesAndVolumes
            : StoragePoolUsage::Volumes;

        $pool = HostStoragePool::withoutAuditing(static fn (): HostStoragePool => HostStoragePool::query()->create([
            'host_id' => $host->id,
            'name' => $discovered->name,
            'driver' => $discovered->driver,
            'status' => $discovered->status,
            'usage' => $usage,
            'allowed_instance_types' => InstanceTypeScope::Both,
            'is_default' => $isDefaultCandidate,
            'default_marker' => $isDefaultCandidate ? 1 : null,
            'is_active' => $isDefaultCandidate,
            'needs_review' => ! $isDefaultCandidate,
            'allow_snapshots' => true,
            'driver_config' => $discovered->driverConfig !== [] ? $discovered->driverConfig : null,
            'total_gb' => max(0, $discovered->totalGb),
            'used_gb' => max(0, $discovered->usedGb),
            'disk_overcommit' => 1.00,
            'max_physical_usage_percent' => 85,
            'synced_at' => $now,
        ]));

        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::HostStoragePoolDiscovered,
            outcome: AuditOutcome::Success,
            subject: $pool,
            tenantUserId: null,
            visibility: 'admin',
            context: [
                'host_id' => $host->id,
                'host_name' => $host->name,
                'pool_name' => $pool->name,
                'driver' => $pool->driver->value,
                'status' => $pool->status->value,
                'is_default' => $pool->is_default,
                'needs_review' => $pool->needs_review,
            ],
        ));
    }

    /**
     * @param  array<string, HostStoragePool>  $existing
     * @param  array<string, true>  $seenNames
     */
    private function markMissingPools(array $existing, array $seenNames, CarbonInterface $now): void
    {
        foreach ($existing as $name => $pool) {
            if (isset($seenNames[$name])) {
                continue;
            }

            if ($pool->status === StoragePoolStatus::Missing) {
                continue;
            }

            HostStoragePool::withoutAuditing(function () use ($pool, $now): void {
                $pool->fill([
                    'status' => StoragePoolStatus::Missing,
                    'synced_at' => $now,
                ]);
                $pool->save();
            });
        }
    }
}
