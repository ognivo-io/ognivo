<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\Ipam\ReleaseIpAction;
use App\Enums\NetworkStatus;
use App\Models\DriftReport;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\HypervisorDeletionClassifier;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Failed;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ProvisioningCompensator
{
    /**
     * Best-effort, idempotent compensation for a failed VM provisioning.
     *
     * (a) Deletes the instance from the hypervisor if it exists.
     * (b) If deletion is confirmed (or 404/not found), releases the IP allocation and resets network status.
     * (c) If deletion fails/is unconfirmed, keeps IP allocated and records a DriftReport.
     * (d) Persists raw_failure_reason and sanitized failure_reason in metadata, and transitions status to Failed.
     */
    public static function compensate(VirtualMachine $vm, string $reason): void
    {
        Log::warning(sprintf(
            'ProvisioningCompensator: Compensating VM #%d (%s), reason: %s',
            $vm->id,
            $vm->name,
            $reason
        ));

        $deleteConfirmed = false;
        $deleteError = null;

        // (a) Delete instance from hypervisor if it exists (ignore 404 / missing)
        try {
            $manager = app(HypervisorManager::class);
            $driver = $manager->driverForVm($vm);
            $deleted = $driver->deleteInstance($vm);
            if ($deleted) {
                $deleteConfirmed = true;
            } else {
                $deleteError = 'Hypervisor driver deleteInstance returned false';
                Log::error(sprintf(
                    'ProvisioningCompensator: deleteInstance returned false for VM #%d (%s)',
                    $vm->id,
                    $vm->name
                ));
            }
        } catch (Throwable $e) {
            $deleteError = $e->getMessage();
            if ((new HypervisorDeletionClassifier)->isConfirmedNotFound($e)) {
                $deleteConfirmed = true;
            } else {
                Log::error(sprintf(
                    'ProvisioningCompensator: Best-effort deleteInstance failed for VM #%d (%s): %s',
                    $vm->id,
                    $vm->name,
                    $e->getMessage()
                ));
            }
        }

        // (b) Release IP allocation ONLY if deletion confirmed; otherwise retain and create DriftReport
        if ($deleteConfirmed) {
            try {
                app(ReleaseIpAction::class)->handle($vm);
            } catch (Throwable $e) {
                Log::warning(sprintf(
                    'ProvisioningCompensator: Best-effort releaseIp failed for VM #%d (%s): %s',
                    $vm->id,
                    $vm->name,
                    $e->getMessage()
                ));
            }
        } else {
            Log::error(sprintf(
                'ProvisioningCompensator: Instance deletion not confirmed for VM #%d (%s); retaining IP allocation and logging drift report.',
                $vm->id,
                $vm->name
            ));

            try {
                if ($vm->host_id !== null) {
                    DriftReport::updateOrCreate(
                        [
                            'host_id' => $vm->host_id,
                            'virtual_machine_id' => $vm->id,
                            'kind' => 'cleanup_failed',
                            'resolved_at' => null,
                        ],
                        [
                            'instance_name' => $vm->name,
                            'incus_project' => $vm->incus_project !== '' ? $vm->incus_project : 'default',
                            'expected_state' => 'deleted',
                            'actual_state' => null,
                            'details' => [
                                'reason' => $reason,
                                'delete_error' => $deleteError ?? 'Hypervisor instance deletion could not be confirmed',
                                'resources_held' => true,
                            ],
                        ],
                    );
                }
            } catch (Throwable $e) {
                Log::error(sprintf(
                    'ProvisioningCompensator: Failed to create DriftReport for VM #%d (%s): %s',
                    $vm->id,
                    $vm->name,
                    $e->getMessage()
                ));
            }
        }

        // (c) Set network_status 'unassigned' if deleted, persist failure reasons, and transition status to Failed
        try {
            $vm->refresh();
            if ($deleteConfirmed) {
                $vm->network_status = NetworkStatus::Unassigned;
                $vm->ipv6_network_status = NetworkStatus::Unassigned;
                $vm->ipv4_address = null;
                $vm->ipv6_address = null;

                $openDrifts = DriftReport::query()
                    ->where('virtual_machine_id', $vm->id)
                    ->whereIn('kind', ['cleanup_failed', 'orphan_instance'])
                    ->whereNull('resolved_at')
                    ->get();

                foreach ($openDrifts as $drift) {
                    /** @var array<string, mixed> $details */
                    $details = is_array($drift->details) ? $drift->details : [];
                    $drift->update([
                        'resolved_at' => now(),
                        'details' => array_merge($details, [
                            'resolution_action' => 'provisioning_cleanup_confirmed',
                        ]),
                    ]);
                }
            }
            $vm->resources_held = ! $deleteConfirmed;
            /** @var array<string, mixed> $existingMeta */
            $existingMeta = is_array($vm->metadata) ? $vm->metadata : [];
            if ($deleteConfirmed) {
                unset($existingMeta['observed_ips']);
            }
            $vm->metadata = array_merge($existingMeta, [
                'raw_failure_reason' => $reason,
                'failure_reason' => self::sanitizeFailureReason($reason),
                'failed_at' => now()->toIso8601String(),
            ]);
            if (! $vm->status->equals(Failed::class)) {
                $vm->status->transitionTo(Failed::class);
            }
            $vm->save();
        } catch (Throwable $e) {
            Log::error(sprintf(
                'ProvisioningCompensator: Failed to persist Failed state for VM #%d (%s): %s',
                $vm->id,
                $vm->name,
                $e->getMessage()
            ));
        }
    }

    /**
     * Sanitize an internal or hypervisor error reason into a safe, user-facing message.
     */
    public static function sanitizeFailureReason(string $reason): string
    {
        if ($reason === 'ACCESS_MATERIAL_EXPIRED') {
            $translated = __('messages.vm.access_material_expired');

            return is_string($translated) ? $translated : 'The initial access password material has expired or was already cleared.';
        }

        $lower = strtolower($reason);

        if (str_contains($lower, 'timeout') || str_contains($lower, 'timed out')) {
            return 'Instance provisioning timed out while awaiting network or hypervisor response. Please retry or contact support.';
        }

        if (
            str_contains($lower, 'capacity')
            || str_contains($lower, 'quota')
            || str_contains($lower, 'insufficient')
            || str_contains($lower, 'not enough')
        ) {
            return 'Instance provisioning failed due to insufficient host capacity or quota limit. Please contact support.';
        }

        if (str_contains($reason, 'Hypervisor rejected instance creation')) {
            return 'Hypervisor rejected instance creation. Please retry or contact support.';
        }

        if (str_contains($reason, 'Hypervisor rejected instance startup')) {
            return 'Hypervisor rejected instance startup. Please retry or contact support.';
        }

        if (str_contains($lower, 'image') || str_contains($lower, 'simplestreams')) {
            return 'Instance provisioning failed while retrieving or unpacking the OS image. Please retry or contact support.';
        }

        return 'Instance provisioning failed. Please retry or contact support.';
    }
}
