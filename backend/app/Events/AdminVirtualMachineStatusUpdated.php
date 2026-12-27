<?php

declare(strict_types=1);

namespace App\Events;

use App\Http\Resources\HostNodeResource;
use App\Http\Resources\VirtualMachineResource;
use App\Models\Host;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Real-time WebSocket event broadcast to admin cluster monitoring channel.
 */
final class AdminVirtualMachineStatusUpdated implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * @var array<string, mixed>
     */
    public array $vm;

    public int $userId;

    public bool $isDelta;

    public function __construct(VirtualMachine $virtualMachine, bool $isDelta = false)
    {
        $this->userId = $virtualMachine->user_id;
        $this->isDelta = $isDelta;

        $virtualMachine->loadMissing('locks');
        $primaryLock = $virtualMachine->primaryLock();
        $adminLocks = $virtualMachine->locks
            ->sortBy(static fn (VmLock $lock): int => $lock->scope->priority())
            ->values()
            ->toBase()
            ->map(static fn (VmLock $lock): array => [
                'scope' => $lock->scope->value,
                'reason' => $lock->reason->value,
                'note' => $lock->note,
                'created_by_id' => $lock->created_by_id,
                'created_by_source' => $lock->created_by_source->value,
                'created_at' => $lock->created_at?->toISOString(),
            ])
            ->all();

        if ($isDelta) {
            $failureReason = is_array($virtualMachine->metadata) && isset($virtualMachine->metadata['failure_reason']) && is_string($virtualMachine->metadata['failure_reason'])
                ? $virtualMachine->metadata['failure_reason']
                : null;

            $deltaHost = null;
            if ($virtualMachine->host instanceof Host) {
                $deltaHost = clone $virtualMachine->host;
                $deltaHost->setAttribute('lightweight_resource', true);
            }

            $this->vm = [
                'id' => $virtualMachine->id,
                'status' => (string) $virtualMachine->status,
                'is_suspended' => $primaryLock !== null,
                'suspended_at' => $primaryLock?->created_at?->toISOString(),
                'suspension_reason' => $primaryLock?->reason->value,
                'suspension_note' => $primaryLock?->note,
                'suspended_by_id' => $primaryLock?->created_by_id,
                'suspended_by_source' => $primaryLock?->created_by_source->value,
                'locks' => $adminLocks,
                'failure_reason' => $failureReason,
                'network_status' => $virtualMachine->network_status?->value,
                'ipv4' => $virtualMachine->ipv4_address,
                'ipv4_address' => $virtualMachine->ipv4_address,
                'ipv6' => $virtualMachine->ipv6_address,
                'ipv6_address' => $virtualMachine->ipv6_address,
                'ipv6_network_status' => $virtualMachine->ipv6_network_status?->value,
                'host' => $deltaHost !== null ? new HostNodeResource($deltaHost)->resolve() : null,
                'updated_at' => $virtualMachine->updated_at?->toISOString() ?? now()->toISOString(),
                'is_delta' => true,
            ];

            return;
        }

        $vmToResolve = clone $virtualMachine;
        $vmToResolve->loadMissing(['host', 'primaryAllocation.pool', 'ipv4Allocation.pool', 'ipv6Allocation.pool', 'user']);

        /** @var array<string, mixed> $resolved */
        $resolved = new VirtualMachineResource($vmToResolve)->resolve();
        if ($vmToResolve->host !== null) {
            $resolved['host'] = new HostNodeResource($vmToResolve->host)->resolve();
        }

        $resolved['suspension_note'] = $primaryLock?->note;
        $resolved['suspended_by_id'] = $primaryLock?->created_by_id;
        $resolved['suspended_by_source'] = $primaryLock?->created_by_source->value;
        $resolved['locks'] = $adminLocks;

        $resolved['is_delta'] = false;
        $this->vm = $resolved;
    }

    /**
     * Channels where the event should broadcast.
     *
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('admin.workloads'),
        ];
    }

    /**
     * Broadcast event alias for frontend listener.
     */
    public function broadcastAs(): string
    {
        return 'VirtualMachineStatusUpdated';
    }
}
