<?php

declare(strict_types=1);

namespace App\Services\Drift;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VpsPlanChange;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\Services\VmLifecycleService;
use App\States\Host\Ok as HostOk;
use App\States\Host\Unreachable as HostUnreachable;
use App\States\Vm\Deleted as VmDeleted;
use App\States\Vm\Running as VmRunning;
use App\States\Vm\Stopped as VmStopped;
use App\States\Vm\Suspended as VmSuspended;
use App\States\VpsPlanChange\ReconciliationRequired;
use App\ValueObjects\Hypervisor\InstanceProbeResult;
use App\ValueObjects\Hypervisor\InstanceResourceSpec;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Targeted live re-check, state synchronization, and guarded manual dismissal
 * for infrastructure drift reports.
 */
final readonly class DriftManagementService
{
    public function __construct(
        private HypervisorManager $hypervisorManager,
        private VmLifecycleService $vmLifecycleService,
        private AuditLogger $auditLogger,
    ) {}

    /**
     * Re-check a single drift report directly against the target hypervisor host.
     *
     * @return array{outcome: string, message: string, drift: DriftReport}
     */
    public function recheck(DriftReport $drift, User $admin): array
    {
        $drift->loadMissing(['host', 'virtualMachine', 'storageVolume']);
        if ($drift->resolved_at !== null) {
            return $this->response($drift, 'already_resolved', 'Drift report is already resolved.');
        }

        $host = $drift->host;
        $driver = $this->resolveDriver($host);
        if (VolumeDriftRecheck::supports($drift->kind)) {
            $this->stampRecheck($drift, $admin);
            $res = (new VolumeDriftRecheck)->handle($drift, $driver, fn (string $s) => $this->markResolved($drift, 'recheck_resolved', $admin, $s));

            return $this->response($drift, $res['outcome'], $res['message']);
        }

        $probe = $driver !== null
            ? $driver->probeInstance($drift->incus_project, $drift->instance_name)
            : InstanceProbeResult::unreachable('Hypervisor driver could not be initialized.');

        $this->stampRecheck($drift, $admin);

        if ($probe->isUnreachable()) {
            $this->transitionHostState($host, HostUnreachable::class);

            return $this->response($drift, 'host_unreachable', 'Host is unreachable. Drift remains open and held resources were not changed.');
        }

        if ($probe->isError()) {
            return $this->response($drift, 'hypervisor_error', 'Hypervisor returned an error. Drift remains open and held resources were not changed.');
        }

        $this->transitionHostState($host, HostOk::class);

        $vm = $drift->virtualMachine;
        if ($probe->isNotFound() && $vm !== null && $vm->status->equals(VmDeleted::class) && in_array($drift->kind, ['missing_on_host', 'state_mismatch', 'resource_mismatch'], true)) {
            $this->markResolved($drift, 'recheck_vm_deleted', $admin, 'not_found');

            return $this->response($drift, 'resolved', 'Virtual machine is already deleted and absent on the hypervisor. Drift resolved.');
        }

        $result = match ($drift->kind) {
            'orphan_instance', 'cleanup_failed' => $this->recheckOrphanOrCleanup($drift, $probe, $admin),
            'missing_in_db' => $this->recheckMissingInDb($drift, $probe, $admin),
            'missing_on_host' => $this->recheckMissingOnHost($drift, $probe, $admin),
            'state_mismatch' => $this->recheckStateMismatch($drift, $probe, $admin),
            'resource_mismatch' => $this->recheckResourceMismatch($drift, $driver, $admin),
            'pool_mismatch' => (new PoolMismatchRecheck)->handle($drift, $driver, fn (string $s) => $this->markResolved($drift, 'recheck_resolved', $admin, $s)),
            default => ['outcome' => 'unchanged', 'message' => 'Drift kind does not support automated re-check resolution.'],
        };

        return $this->response($drift, $result['outcome'], $result['message']);
    }

    /**
     * Synchronize a VM's database status from the live hypervisor state for an open state_mismatch drift.
     *
     * @return array{outcome: string, message: string, drift: DriftReport}
     */
    public function syncState(DriftReport $drift, User $admin): array
    {
        if ($drift->resolved_at !== null || $drift->kind !== 'state_mismatch') {
            abort(409, 'State synchronization is only permitted for open state_mismatch drift reports.');
        }

        $drift->loadMissing(['host', 'virtualMachine']);
        $vm = $drift->virtualMachine;
        if ($vm === null || $vm->status->equals(VmDeleted::class)) {
            abort(409, 'No active virtual machine is linked to this drift report.');
        }

        $driver = $this->resolveDriver($drift->host);
        if ($driver === null) {
            abort(422, 'Hypervisor host driver is unavailable.');
        }

        $probe = $driver->probeInstance($drift->incus_project, $drift->instance_name);
        $targetClass = $probe->isFound() ? $this->mapLiveStatusToStateClass($probe->status) : null;
        if ($targetClass === null) {
            abort(422, 'Live hypervisor status could not be mapped to a supported VM state.');
        }

        $syncedStatus = $probe->status ?? 'Unknown';
        $lease = VmOperationLease::forVm($vm->id);
        $deadline = microtime(true) + 10.0;

        while (! $lease->acquire()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException(sprintf('Could not acquire VM operation lease for VM #%d.', $vm->id));
            }

            usleep(100_000);
        }

        try {
            DB::transaction(function () use ($vm, $drift, $admin, $targetClass, $syncedStatus): void {
                $vm->refresh();
                $previous = $vm->status->getValue();
                if (! $vm->status->equals($targetClass)) {
                    if (! $vm->status->canTransitionTo($targetClass)) {
                        abort(409, 'Virtual machine cannot transition to the observed hypervisor state from its current status.');
                    }
                    $vm->status->transitionTo($targetClass);
                    $vm->save();
                }

                $this->markResolved($drift, 'synced_from_hypervisor', $admin, $syncedStatus);
                $this->auditLogger->record(new AuditEntry(
                    action: AuditAction::DriftStateSynced,
                    outcome: AuditOutcome::Success,
                    subject: $vm,
                    tenantUserId: $vm->user_id,
                    visibility: 'tenant',
                    context: [
                        'drift_id' => $drift->id,
                        'hypervisor_status' => $syncedStatus,
                        'previous_status' => $previous,
                        'new_status' => $vm->status->getValue(),
                    ],
                ));
            });
        } finally {
            $lease->release();
        }

        return $this->response($drift, 'state_synced', 'Virtual machine state synchronized from hypervisor.');
    }

    /**
     * Manually dismiss a drift report with a mandatory reason and audit entry.
     */
    public function resolveManually(DriftReport $drift, User $admin, string $reason): DriftReport
    {
        $drift->loadMissing(['host', 'virtualMachine', 'storageVolume']);
        if ($drift->resolved_at !== null) {
            return $drift;
        }

        if ((in_array($drift->kind, ['orphan_instance', 'cleanup_failed'], true) && $drift->virtualMachine?->resources_held === true) || VolumeDriftRecheck::isVolumeHoldActive($drift)) {
            abort(409, 'This drift cannot be manually dismissed while resources are held. Use Re-check or Confirm Deletion.');
        }

        DB::transaction(function () use ($drift, $admin, $reason): void {
            /** @var array<string, mixed> $details */
            $details = is_array($drift->details) ? $drift->details : [];
            $drift->update([
                'resolved_at' => now(),
                'details' => array_merge($details, [
                    'resolved_by_admin_id' => $admin->id,
                    'resolution_reason' => $reason,
                    'resolution_action' => 'manual_dismiss',
                ]),
            ]);

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::DriftResolved,
                outcome: AuditOutcome::Success,
                subject: $drift,
                tenantUserId: $drift->virtualMachine !== null ? $drift->virtualMachine->user_id : $drift->storageVolume?->user_id,
                visibility: 'admin',
                context: ['drift_id' => $drift->id, 'kind' => $drift->kind, 'reason' => $reason, 'resolution_action' => 'manual_dismiss'],
            ));
        });

        return $drift->fresh(['host', 'virtualMachine', 'storageVolume']) ?? $drift;
    }

    /** @return array{outcome: string, message: string} */
    private function recheckOrphanOrCleanup(DriftReport $drift, InstanceProbeResult $probe, User $admin): array
    {
        if ($probe->isNotFound()) {
            $vm = $drift->virtualMachine;
            if ($vm !== null && ! $vm->status->equals(VmDeleted::class)) {
                $this->vmLifecycleService->finalizeConfirmedNotFoundFromRecheck($vm, $admin);

                return ['outcome' => 'deletion_confirmed', 'message' => 'Hypervisor confirmed instance absence (404). Held resources have been released.'];
            }

            $this->markResolved($drift, 'recheck_resolved', $admin, 'not_found');

            return ['outcome' => 'deletion_confirmed', 'message' => 'Hypervisor confirmed instance absence (404). Held resources have been released.'];
        }

        $drift->update(['actual_state' => $probe->status]);

        return ['outcome' => 'still_present', 'message' => 'Instance is still present on the hypervisor. Resources remain held.'];
    }

    /** @return array{outcome: string, message: string} */
    private function recheckMissingInDb(DriftReport $drift, InstanceProbeResult $probe, User $admin): array
    {
        $existsInDb = VirtualMachine::query()
            ->where('host_id', $drift->host_id)
            ->where('incus_project', $drift->incus_project)
            ->where('name', $drift->instance_name)
            ->where('status', '!=', VmDeleted::$name)
            ->exists();

        if ($probe->isNotFound() || $existsInDb) {
            $this->markResolved($drift, 'recheck_resolved', $admin, $probe->isNotFound() ? 'not_found' : $probe->status);

            return ['outcome' => 'resolved', 'message' => 'Drift resolved after live re-check.'];
        }

        $drift->update(['actual_state' => $probe->status]);

        return ['outcome' => 'still_present', 'message' => 'Unmanaged instance is still present on the hypervisor.'];
    }

    /** @return array{outcome: string, message: string} */
    private function recheckMissingOnHost(DriftReport $drift, InstanceProbeResult $probe, User $admin): array
    {
        if ($probe->isFound()) {
            $this->markResolved($drift, 'recheck_resolved', $admin, $probe->status);

            return ['outcome' => 'resolved', 'message' => 'Instance is now present on the hypervisor. Drift resolved.'];
        }

        $drift->update(['actual_state' => 'not_found']);

        return ['outcome' => 'still_missing', 'message' => 'Instance is still missing on the hypervisor.'];
    }

    /** @return array{outcome: string, message: string} */
    private function recheckStateMismatch(DriftReport $drift, InstanceProbeResult $probe, User $admin): array
    {
        $vm = $drift->virtualMachine;
        if ($probe->isFound() && $vm !== null && $this->normalizeStatus($probe->status) === $vm->status->getValue()) {
            $this->markResolved($drift, 'recheck_resolved', $admin, $probe->status);

            return ['outcome' => 'resolved', 'message' => 'Hypervisor state now matches database state. Drift resolved.'];
        }

        $drift->update(['actual_state' => $probe->isFound() ? $probe->status : 'not_found']);

        return ['outcome' => $probe->isFound() ? 'still_mismatched' : 'still_missing', 'message' => $probe->isFound() ? 'Hypervisor state still differs from database state.' : 'Instance is missing on the hypervisor.'];
    }

    /** @return array{outcome: string, message: string} */
    private function recheckResourceMismatch(DriftReport $drift, ?HypervisorDriverInterface $driver, User $admin): array
    {
        $vm = $drift->virtualMachine;
        if ($vm === null || $driver === null) {
            return ['outcome' => 'still_mismatched', 'message' => 'Unable to inspect VM resource specification.'];
        }

        try {
            $observed = $driver->getInstanceResourceSpec($vm);
        } catch (Throwable) {
            return ['outcome' => 'hypervisor_error', 'message' => 'Failed to read live resource specification from hypervisor.'];
        }

        $hasActiveReconciliation = VpsPlanChange::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('status', ReconciliationRequired::$name)
            ->exists();

        if (! $hasActiveReconciliation && $this->resourcesMatch($vm, $observed)) {
            $this->markResolved($drift, 'recheck_resolved', $admin, 'matched');

            return ['outcome' => 'resolved', 'message' => 'Hypervisor resources now match database specification. Drift resolved.'];
        }

        return ['outcome' => 'still_mismatched', 'message' => 'Resource mismatch or active plan reconciliation still exists.'];
    }

    private function resourcesMatch(VirtualMachine $vm, InstanceResourceSpec $observed): bool
    {
        /** @var IpAllocation|null $primaryAllocation */
        $primaryAllocation = $vm->primaryAllocation()->with('pool')->first();
        /** @var IpPool|null $pool */
        $pool = $primaryAllocation?->pool;
        $isManualPool = $pool !== null && $pool->network_mode->isManual();
        $expectedDownload = $vm->net_download_mbps !== null ? (int) $vm->net_download_mbps : null;
        $expectedUpload = $vm->net_upload_mbps !== null ? (int) $vm->net_upload_mbps : null;
        $networkMatches = $isManualPool
            || ($observed->network?->downloadMbps === $expectedDownload && $observed->network?->uploadMbps === $expectedUpload);

        return $observed->cpuCores === (int) $vm->cpu_cores && $observed->ramMb === (int) $vm->ram_mb && $observed->diskGb === (int) $vm->disk_gb && $networkMatches;
    }

    /** @return array{outcome: string, message: string, drift: DriftReport} */
    private function response(DriftReport $drift, string $outcome, string $message): array
    {
        return ['outcome' => $outcome, 'message' => $message, 'drift' => $drift->fresh(['host', 'virtualMachine', 'storageVolume']) ?? $drift];
    }

    private function resolveDriver(Host $host): ?HypervisorDriverInterface
    {
        try {
            return $this->hypervisorManager->driverForHost($host);
        } catch (Throwable) {
            return null;
        }
    }

    private function stampRecheck(DriftReport $drift, User $admin): void
    {
        /** @var array<string, mixed> $details */
        $details = is_array($drift->details) ? $drift->details : [];
        $drift->update(['details' => array_merge($details, [
            'last_rechecked_at' => now()->toIso8601String(),
            'last_rechecked_by_admin_id' => $admin->id,
        ])]);
    }

    private function markResolved(DriftReport $drift, string $action, User $admin, ?string $actualState): void
    {
        /** @var array<string, mixed> $details */
        $details = is_array($drift->details) ? $drift->details : [];
        $drift->update([
            'resolved_at' => now(),
            'actual_state' => $actualState,
            'details' => array_merge($details, ['resolution_action' => $action, 'resolved_by_admin_id' => $admin->id]),
        ]);
    }

    /** @param class-string<HostOk|HostUnreachable> $stateClass */
    private function transitionHostState(Host $host, string $stateClass): void
    {
        if (! $host->status->equals($stateClass) && $host->status->canTransitionTo($stateClass)) {
            $host->status->transitionTo($stateClass);
            $host->save();
        }
    }

    /** @return class-string<VmRunning|VmStopped|VmSuspended>|null */
    private function mapLiveStatusToStateClass(?string $status): ?string
    {
        return match ($this->normalizeStatus($status)) {
            'running' => VmRunning::class,
            'stopped' => VmStopped::class,
            'suspended' => VmSuspended::class,
            default => null,
        };
    }

    private function normalizeStatus(?string $status): string
    {
        return match (strtolower((string) $status)) {
            'running' => 'running',
            'stopped' => 'stopped',
            'frozen', 'suspended' => 'suspended',
            default => strtolower((string) $status),
        };
    }
}
