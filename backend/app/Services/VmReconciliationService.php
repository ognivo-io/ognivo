<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Vm\AccessStatus;
use App\Exceptions\DriverUnavailableException;
use App\Jobs\AccessProvisionJob;
use App\Jobs\EnforceVmSuspensionJob;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VpsPlanChange;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Host\Ok;
use App\States\Host\Unreachable;
use App\States\Vm\Running as VmRunning;
use App\States\Vm\Stopped as VmStopped;
use App\States\Vm\Suspended as VmSuspended;
use App\Support\Cast;
use App\Support\Vps\ResourceBounds;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Service to reconcile Virtual Machines between the database and Incus hosts.
 */
class VmReconciliationService
{
    public static bool $isReconciling = false;

    public static function isReconciling(): bool
    {
        return self::$isReconciling;
    }

    public static function setReconciling(bool $reconciling): void
    {
        self::$isReconciling = $reconciling;
    }

    public function __construct(
        protected readonly HypervisorManager $hypervisorManager,
    ) {}

    /**
     * Reconcile instances for all active hosts or a specific host.
     *
     * @return array{hosts_checked: int, drifts_detected: int, drifts_resolved: int}
     */
    public function reconcile(?Host $targetHost = null): array
    {
        self::$isReconciling = true;
        try {
            $hosts = $targetHost !== null
                ? collect([$targetHost])
                : Host::query()->where('is_active', true)->whereIn('driver', ['incus', 'lxd', 'fake'])->get();

            $stats = [
                'hosts_checked' => 0,
                'drifts_detected' => 0,
                'drifts_resolved' => 0,
            ];

            foreach ($hosts as $host) {
                $stats['hosts_checked']++;
                $hostStats = $this->reconcileHost($host);
                $stats['drifts_detected'] += $hostStats['drifts_detected'];
                $stats['drifts_resolved'] += $hostStats['drifts_resolved'];
            }

            $this->sweepStalePendingAccess($targetHost?->id);

            return $stats;
        } finally {
            self::$isReconciling = false;
        }
    }

    /**
     * Sweep Running instances stuck in pending guest access provisioning beyond the configured threshold
     * and re-dispatch AccessProvisionJob using scalar identifiers.
     */
    public function sweepStalePendingAccess(?int $hostId = null): int
    {
        $sweepSeconds = max(30, Cast::int(config('provisioning.access_provision_sweep_seconds', 120), 120));
        $cutoff = now()->subSeconds($sweepSeconds);
        $dispatched = 0;

        $query = VirtualMachine::query()
            ->where('status', VmRunning::$name)
            ->where('access_status', AccessStatus::Pending->value)
            ->whereDoesntHave('locks')
            ->where('updated_at', '<=', $cutoff);

        if ($hostId !== null) {
            $query->where('host_id', $hostId);
        }

        $query->chunkById(100, function (Collection $vms) use (&$dispatched): void {
            /** @var VirtualMachine $vm */
            foreach ($vms as $vm) {
                $provisionId = $vm->latestAccessProvision()->value('id');
                $credentialRevision = $vm->credential_revision > 0 ? $vm->credential_revision : 1;

                AccessProvisionJob::dispatch(
                    $vm->id,
                    $provisionId !== null ? Cast::int($provisionId) : null,
                    $credentialRevision,
                );
                $dispatched++;

                Log::info(sprintf('Re-dispatched AccessProvisionJob for stale pending VM #%d.', $vm->id));
            }
        });

        return $dispatched;
    }

    /**
     * Reconcile instances for a single host.
     *
     * @return array{drifts_detected: int, drifts_resolved: int}
     */
    public function reconcileHost(Host $host): array
    {
        $detected = 0;
        $resolved = 0;

        $driver = $this->hypervisorManager->driverForHost($host);

        // Host Health Guard: verify host reachability before inspecting instances
        try {
            $hostProjects = $driver->listProjects();
        } catch (\Throwable $e) {
            Log::warning(sprintf('Host node [%s] is unreachable during reconciliation: %s', $host->name, $e->getMessage()));
            $host->status->transitionIfAllowed(Unreachable::class);

            // Do not report false missing_on_host when the host is down
            return ['drifts_detected' => 0, 'drifts_resolved' => 0];
        }

        if ($host->status->equals(Unreachable::class)) {
            $host->status->transitionIfAllowed(Ok::class);
        }

        // Distinct projects from host and from database
        $dbProjects = VirtualMachine::query()
            ->where('host_id', $host->id)
            ->whereNotIn('status', ['deleted'])
            ->pluck('incus_project')
            ->all();

        $allProjects = array_values(array_unique(array_merge($hostProjects, $dbProjects)));

        // 1. Gather all live instances from host across projects
        /** @var array<string, array{name: string, project: string, status: string}> $hostInstances */
        $hostInstances = [];
        /** @var list<string> $failedProjects */
        $failedProjects = [];

        foreach ($allProjects as $project) {
            try {
                $instances = $driver->listInstances($project);
                foreach ($instances as $inst) {
                    $key = sprintf('%s/%s', $inst['project'], $inst['name']);
                    $hostInstances[$key] = $inst;
                }
            } catch (\Throwable $e) {
                $failedProjects[] = $project;
                Log::error(sprintf('Failed to list instances for host [%s] project [%s]: %s', $host->name, $project, $e->getMessage()));
            }
        }

        // 2. Gather all active VMs from database
        $dbVms = VirtualMachine::query()
            ->with(['primaryAllocation.pool', 'locks'])
            ->where('host_id', $host->id)
            ->whereNotIn('status', ['deleted'])
            ->get();

        /** @var array<string, VirtualMachine> $dbVmMap */
        $dbVmMap = [];
        foreach ($dbVms as $vm) {
            $key = sprintf('%s/%s', $vm->incus_project, $vm->name);
            $dbVmMap[$key] = $vm;
        }

        /** @var list<string> $userProjects */
        $userProjects = User::query()
            ->whereNotNull('project_name')
            ->where('project_name', '!=', '')
            ->pluck('project_name')
            ->all();

        /** @var array<string, true> $managedProjectMap */
        $managedProjectMap = array_fill_keys(array_merge(
            array_filter($dbProjects, 'is_string'),
            $userProjects
        ), true);

        // 3. Detect "missing_in_db": instance exists on host but not in database
        foreach ($hostInstances as $key => $hostInst) {
            if (! $this->isManagedProject($hostInst['project'], $managedProjectMap)) {
                continue;
            }

            if (! isset($dbVmMap[$key])) {
                DriftReport::updateOrCreate([
                    'host_id' => $host->id,
                    'instance_name' => $hostInst['name'],
                    'incus_project' => $hostInst['project'],
                    'kind' => 'missing_in_db',
                    'resolved_at' => null,
                ], [
                    'virtual_machine_id' => null,
                    'expected_state' => null,
                    'actual_state' => $hostInst['status'],
                    'details' => ['detected_by' => 'reconcile'],
                ]);
                $detected++;
            }
        }

        // Auto-resolve open "missing_in_db" drifts if the instance is no longer on host or is now in db
        $openMissingInDbDrifts = DriftReport::query()
            ->where('host_id', $host->id)
            ->where('kind', 'missing_in_db')
            ->whereNull('resolved_at')
            ->get();

        foreach ($openMissingInDbDrifts as $drift) {
            $driftKey = sprintf('%s/%s', $drift->incus_project, $drift->instance_name);
            $noLongerOnHost = ! isset($hostInstances[$driftKey]) && ! in_array($drift->incus_project, $failedProjects, true);
            $nowInDb = isset($dbVmMap[$driftKey]);

            if ($noLongerOnHost || $nowInDb) {
                $drift->update(['resolved_at' => now()]);
                $resolved++;
            }
        }

        // Auto-resolve open "missing_on_host" drifts if the VM is now present in $hostInstances (when project did not fail)
        $openMissingOnHostDrifts = DriftReport::query()
            ->where('host_id', $host->id)
            ->where('kind', 'missing_on_host')
            ->whereNull('resolved_at')
            ->get();

        foreach ($openMissingOnHostDrifts as $drift) {
            if (in_array($drift->incus_project, $failedProjects, true)) {
                continue;
            }

            $driftKey = sprintf('%s/%s', $drift->incus_project, $drift->instance_name);
            if (isset($hostInstances[$driftKey])) {
                $drift->update(['resolved_at' => now()]);
                $resolved++;
            }
        }

        // 4. Detect "missing_on_host": VM exists in database but not on host
        foreach ($dbVmMap as $key => $vm) {
            $status = $vm->status->getValue();
            if ($status === 'failed' && $vm->resources_held) {
                if (! in_array($vm->incus_project, $failedProjects, true)) {
                    $actualState = isset($hostInstances[$key]) ? $hostInstances[$key]['status'] : 'not_found';
                    DriftReport::query()
                        ->where('host_id', $host->id)
                        ->where('virtual_machine_id', $vm->id)
                        ->whereIn('kind', ['orphan_instance', 'cleanup_failed'])
                        ->whereNull('resolved_at')
                        ->update(['actual_state' => $actualState]);
                }

                continue;
            }

            if (in_array($status, ['provisioning', 'failed'], true)) {
                continue;
            }

            // Skip VMs with an active VPS plan change so mid-flight state/drift is not overwritten
            if (VpsPlanChange::query()->where('virtual_machine_id', $vm->id)->active()->exists()) {
                continue;
            }

            if (! isset($hostInstances[$key])) {
                if (in_array($vm->incus_project, $failedProjects, true)) {
                    continue;
                }

                DriftReport::updateOrCreate([
                    'host_id' => $host->id,
                    'virtual_machine_id' => $vm->id,
                    'instance_name' => $vm->name,
                    'incus_project' => $vm->incus_project,
                    'kind' => 'missing_on_host',
                    'resolved_at' => null,
                ], [
                    'expected_state' => $vm->status->getValue(),
                    'actual_state' => null,
                    'details' => ['detected_by' => 'reconcile'],
                ]);
                $detected++;
            } else {
                // 5. Instance exists on both: verify live status from gathered host instances
                $actualStatus = $hostInstances[$key]['status'];
                $normalizedActual = $this->normalizeStatus($actualStatus);
                $normalizedExpected = $this->normalizeStatus($vm->status->getValue());

                if ($vm->isSuspended() && in_array($normalizedActual, ['running', 'suspended'], true)) {
                    $targetState = $normalizedActual === 'running' ? VmRunning::class : VmSuspended::class;
                    if ($normalizedExpected !== $normalizedActual && $vm->status->canTransitionTo($targetState)) {
                        $vm->status->transitionTo($targetState);
                        $vm->save();
                    }

                    if (Cache::add("vm:enforce-suspension:{$vm->id}", 1, 60)) {
                        EnforceVmSuspensionJob::dispatch($vm->id, false);
                        Log::warning(sprintf(
                            'Reconcile: Administratively suspended VM [%s] (#%d) observed as [%s] on host [%s]; dispatched EnforceVmSuspensionJob.',
                            $vm->name,
                            $vm->id,
                            $normalizedActual,
                            $host->name,
                        ));
                    }
                } elseif ($normalizedActual !== $normalizedExpected) {
                    DriftReport::updateOrCreate([
                        'host_id' => $host->id,
                        'virtual_machine_id' => $vm->id,
                        'instance_name' => $vm->name,
                        'incus_project' => $vm->incus_project,
                        'kind' => 'state_mismatch',
                        'resolved_at' => null,
                    ], [
                        'expected_state' => $vm->status->getValue(),
                        'actual_state' => $actualStatus,
                        'details' => ['detected_by' => 'reconcile'],
                    ]);
                    $detected++;
                } else {
                    // State matches and instance is present: resolve previous open non-resource/non-pool drifts if any
                    $updated = DriftReport::query()
                        ->where('host_id', $host->id)
                        ->where('instance_name', $vm->name)
                        ->where('incus_project', $vm->incus_project)
                        ->whereNotIn('kind', ['resource_mismatch', 'pool_mismatch'])
                        ->whereNull('resolved_at')
                        ->update(['resolved_at' => now()]);

                    if ($updated > 0) {
                        $resolved += $updated;
                    }
                }

                // 6. Verify observed hypervisor resource specification and root pool against DB columns for active VMs
                if ($vm->status->equals(VmRunning::class) || $vm->status->equals(VmStopped::class)) {
                    $resourceStats = $this->reconcileVmResources($host, $vm, $driver);
                    $detected += $resourceStats['detected'];
                    $resolved += $resourceStats['resolved'];

                    $poolStats = $this->reconcileVmRootPool($host, $vm, $driver);
                    $detected += $poolStats['detected'];
                    $resolved += $poolStats['resolved'];
                }
            }
        }

        return [
            'drifts_detected' => $detected,
            'drifts_resolved' => $resolved,
        ];
    }

    /**
     * Compare observed hypervisor root pool against virtual_machines.host_storage_pool_id.
     *
     * @return array{detected: int, resolved: int}
     */
    private function reconcileVmRootPool(Host $host, VirtualMachine $vm, HypervisorDriverInterface $driver): array
    {
        try {
            $layout = $driver->getInstanceStorageLayout($vm);
        } catch (\Throwable) {
            return ['detected' => 0, 'resolved' => 0];
        }

        if ($layout->rootPool === null || $layout->rootPool === '') {
            return ['detected' => 0, 'resolved' => 0];
        }

        $vm->loadMissing('storagePool');
        $storagePool = $vm->storagePool;
        if ($storagePool === null) {
            return ['detected' => 0, 'resolved' => 0];
        }
        $expectedPool = $storagePool->name;

        if ($layout->rootPool !== $expectedPool) {
            DriftReport::updateOrCreate([
                'host_id' => $host->id,
                'virtual_machine_id' => $vm->id,
                'instance_name' => $vm->name,
                'incus_project' => $vm->incus_project,
                'kind' => 'pool_mismatch',
                'resolved_at' => null,
            ], [
                'expected_state' => $expectedPool,
                'actual_state' => $layout->rootPool,
                'details' => [
                    'detected_by' => 'reconcile',
                    'severity' => 'warning',
                ],
            ]);

            return ['detected' => 1, 'resolved' => 0];
        }

        $resolved = DriftReport::query()
            ->where('host_id', $host->id)
            ->where('virtual_machine_id', $vm->id)
            ->where('kind', 'pool_mismatch')
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);

        return ['detected' => 0, 'resolved' => $resolved];
    }

    /**
     * Compare observed hypervisor resources against VM DB columns and record or resolve resource_mismatch drift.
     *
     * @return array{detected: int, resolved: int}
     */
    protected function reconcileVmResources(Host $host, VirtualMachine $vm, HypervisorDriverInterface $driver): array
    {
        try {
            $observed = $driver->getInstanceResourceSpec($vm);
        } catch (DriverUnavailableException $e) {
            Log::warning(sprintf('Host [%s] unavailable while reading resource spec for VM [%s]: %s', $host->name, $vm->name, $e->getMessage()));

            return ['detected' => 0, 'resolved' => 0];
        } catch (\Throwable $e) {
            Log::warning(sprintf('Failed to inspect resource spec for VM [%s] on host [%s]: %s', $vm->name, $host->name, $e->getMessage()));

            return ['detected' => 0, 'resolved' => 0];
        }

        /** @var IpAllocation|null $primaryAllocation */
        $primaryAllocation = $vm->relationLoaded('primaryAllocation')
            ? $vm->getRelation('primaryAllocation')
            : $vm->primaryAllocation()->with('pool')->first();

        /** @var IpPool|null $pool */
        $pool = $primaryAllocation !== null
            ? ($primaryAllocation->relationLoaded('pool')
                ? $primaryAllocation->getRelation('pool')
                : $primaryAllocation->pool()->first())
            : null;

        $isManualPool = $pool !== null && $pool->network_mode->isManual();

        $expectedCpu = (int) $vm->cpu_cores;
        $expectedRamMb = (int) $vm->ram_mb;
        $expectedDiskGb = (int) $vm->disk_gb;
        $expectedDownload = $vm->net_download_mbps !== null ? (int) $vm->net_download_mbps : null;
        $expectedUpload = $vm->net_upload_mbps !== null ? (int) $vm->net_upload_mbps : null;

        $observedDownload = $observed->network?->downloadMbps;
        $observedUpload = $observed->network?->uploadMbps;

        $cpuMatches = $observed->cpuCores === $expectedCpu;
        $ramMatches = $observed->ramMb === $expectedRamMb;
        $diskMatches = $observed->diskGb === $expectedDiskGb;
        $networkMatches = $isManualPool
            || ($observedDownload === $expectedDownload && $observedUpload === $expectedUpload);

        if ($cpuMatches && $ramMatches && $diskMatches && $networkMatches) {
            $updated = DriftReport::query()
                ->where('host_id', $host->id)
                ->where('virtual_machine_id', $vm->id)
                ->where('kind', 'resource_mismatch')
                ->whereNull('resolved_at')
                ->update(['resolved_at' => now()]);

            return ['detected' => 0, 'resolved' => $updated];
        }

        $expected = [
            'cpu_cores' => $expectedCpu,
            'ram_mb' => $expectedRamMb,
            'ram_bytes' => $expectedRamMb * ResourceBounds::BYTES_PER_MIB,
            'disk_gb' => $expectedDiskGb,
            'disk_bytes' => $expectedDiskGb * ResourceBounds::BYTES_PER_GIB,
            'net_download_mbps' => $isManualPool ? null : $expectedDownload,
            'net_upload_mbps' => $isManualPool ? null : $expectedUpload,
        ];

        $actual = [
            'cpu_cores' => $observed->cpuCores,
            'ram_mb' => $observed->ramMb,
            'ram_bytes' => $observed->ramMb * ResourceBounds::BYTES_PER_MIB,
            'disk_gb' => $observed->diskGb,
            'disk_bytes' => $observed->diskGb * ResourceBounds::BYTES_PER_GIB,
            'net_download_mbps' => $observedDownload,
            'net_upload_mbps' => $observedUpload,
        ];

        $expectedJson = json_encode($expected);
        $actualJson = json_encode($actual);

        DriftReport::updateOrCreate([
            'host_id' => $host->id,
            'virtual_machine_id' => $vm->id,
            'kind' => 'resource_mismatch',
            'resolved_at' => null,
        ], [
            'instance_name' => $vm->name,
            'incus_project' => $vm->incus_project !== '' ? $vm->incus_project : 'default',
            'expected_state' => is_string($expectedJson) ? $expectedJson : null,
            'actual_state' => is_string($actualJson) ? $actualJson : null,
            'details' => [
                'detected_by' => 'reconcile',
                'expected' => $expected,
                'actual' => $actual,
            ],
        ]);

        return ['detected' => 1, 'resolved' => 0];
    }

    /**
     * Determine whether an Incus/LXD project is managed by Ognivo.
     *
     * @param  array<string, true>  $managedProjectMap
     */
    protected function isManagedProject(string $project, array $managedProjectMap): bool
    {
        return isset($managedProjectMap[$project]) || str_starts_with($project, 'proj-');
    }

    /**
     * Normalize status strings for comparison.
     */
    protected function normalizeStatus(string $status): string
    {
        $s = strtolower(trim($status));

        return match ($s) {
            'running' => 'running',
            'stopped' => 'stopped',
            'frozen', 'suspended', 'paused' => 'suspended',
            'error', 'failed' => 'failed',
            'provisioning' => 'provisioning',
            'deleting' => 'deleting',
            'deleted' => 'deleted',
            default => $s,
        };
    }
}
