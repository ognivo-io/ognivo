<?php

declare(strict_types=1);

namespace App\Actions\Ipam;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Models\IpAllocation;
use App\Models\VirtualMachine;
use Illuminate\Support\Facades\DB;

/**
 * Emergency admin release of an IP allocation (cooling or immediate deletion).
 */
final readonly class EmergencyReleaseAction
{
    public function __construct(
        private ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * @throws \Throwable
     */
    public function handle(IpAllocation $allocation, bool $forceDelete = false): void
    {
        DB::transaction(function () use ($allocation, $forceDelete): void {
            $this->detachFromVm($allocation);

            ($this->auditLogger ?? app(AuditLogger::class))->record(new AuditEntry(
                action: AuditAction::IpReleased,
                outcome: AuditOutcome::Success,
                subject: $allocation,
                tenantUserId: $allocation->user_id,
                visibility: 'tenant',
                context: [
                    'ip' => $allocation->ip_string,
                    'pool_id' => $allocation->pool_id,
                ],
            ));

            if ($forceDelete || $allocation->status === IpAllocationStatus::Cooling) {
                $allocation->delete();

                return;
            }

            $allocation->update([
                'virtual_machine_id' => null,
                'status' => IpAllocationStatus::Cooling,
                'released_at' => now(),
            ]);
        });
    }

    private function detachFromVm(IpAllocation $allocation): void
    {
        if ($allocation->virtual_machine_id === null) {
            return;
        }

        $vm = VirtualMachine::query()->find($allocation->virtual_machine_id);
        if ($vm === null) {
            return;
        }

        if ($allocation->ip_version === 6) {
            $vm->ipv6_address = null;
            $vm->ipv6_network_status = NetworkStatus::Unassigned;
        }

        if ($allocation->ip_version !== 6) {
            $vm->ipv4_address = null;
            $vm->network_status = NetworkStatus::Unassigned;
        }

        $this->clearObservedIpForFamily($vm, (string) $allocation->ip_version);
        $vm->save();
    }

    private function clearObservedIpForFamily(VirtualMachine $vm, string $familyKey): void
    {
        if (! is_array($vm->metadata) || ! isset($vm->metadata['observed_ips']) || ! is_array($vm->metadata['observed_ips'])) {
            return;
        }

        $metadata = $vm->metadata;
        unset($metadata['observed_ips'][$familyKey]);
        if ($metadata['observed_ips'] === []) {
            unset($metadata['observed_ips']);
        }
        $vm->metadata = $metadata;
    }
}
