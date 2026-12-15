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
            if ($allocation->virtual_machine_id !== null) {
                $vmUpdates = $allocation->ip_version === 6
                    ? [
                        'ipv6_address' => null,
                        'ipv6_network_status' => NetworkStatus::Unassigned->value,
                    ]
                    : [
                        'ipv4_address' => null,
                        'network_status' => NetworkStatus::Unassigned->value,
                    ];

                VirtualMachine::where('id', $allocation->virtual_machine_id)->update($vmUpdates);
            }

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
}
