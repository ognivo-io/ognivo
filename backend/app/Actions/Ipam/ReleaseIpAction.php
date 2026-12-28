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
 * Release all allocated IPs for a virtual machine into cooling quarantine.
 */
final readonly class ReleaseIpAction
{
    public function __construct(
        private ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * @throws \Throwable
     */
    public function handle(VirtualMachine $vm): void
    {
        DB::transaction(function () use ($vm): void {
            $allocations = IpAllocation::where('virtual_machine_id', $vm->id)
                ->where('status', IpAllocationStatus::Allocated->value)
                ->get();

            $logger = $this->auditLogger ?? app(AuditLogger::class);
            foreach ($allocations as $alloc) {
                $logger->record(new AuditEntry(
                    action: AuditAction::IpReleased,
                    outcome: AuditOutcome::Success,
                    subject: $alloc,
                    tenantUserId: $alloc->user_id,
                    visibility: 'tenant',
                    context: [
                        'ip' => $alloc->ip_string,
                        'pool_id' => $alloc->pool_id,
                    ],
                ));
            }

            IpAllocation::where('virtual_machine_id', $vm->id)
                ->where('status', IpAllocationStatus::Allocated->value)
                ->update([
                    'virtual_machine_id' => null,
                    'status' => IpAllocationStatus::Cooling->value,
                    'released_at' => now(),
                ]);

            $vm->ipv4_address = null;
            $vm->ipv6_address = null;
            $vm->network_status = NetworkStatus::Unassigned;
            $vm->ipv6_network_status = NetworkStatus::Unassigned;
            if (is_array($vm->metadata) && array_key_exists('observed_ips', $vm->metadata)) {
                $metadata = $vm->metadata;
                unset($metadata['observed_ips']);
                $vm->metadata = $metadata;
            }
            $vm->save();
        });
    }
}
