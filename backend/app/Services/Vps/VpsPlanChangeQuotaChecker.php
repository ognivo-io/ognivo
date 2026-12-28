<?php

declare(strict_types=1);

namespace App\Services\Vps;

use App\DTO\Vps\PlanChangeTargetDTO;
use App\Enums\Hypervisor\ResourceKind;
use App\Models\SystemSetting;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Support\Cast;

/**
 * Evaluates per-resource user quota limits for increasing resources, including active reservations.
 */
final readonly class VpsPlanChangeQuotaChecker
{
    public function __construct(
        private ResourceReservationService $reservationService = new ResourceReservationService,
    ) {}

    /**
     * @param  list<array{code: string, message: string, kind?: string}>  $blockingReasons
     */
    public function check(
        VirtualMachine $vm,
        PlanChangeTargetDTO $target,
        ?int $excludeChangeId,
        array &$blockingReasons,
        bool $useLocks = false,
    ): void {
        $cpuDelta = max(0, $target->cpuCores - (int) $vm->cpu_cores);
        $ramDelta = max(0, $target->ramMb - (int) $vm->ram_mb);
        $diskDelta = max(0, $target->diskGb - (int) $vm->disk_gb);

        if ($cpuDelta === 0 && $ramDelta === 0 && $diskDelta === 0) {
            return;
        }

        /** @var object{cpu: int|float|string|null, ram: int|float|string|null, disk: int|float|string|null}|null $usage */
        $usage = VirtualMachine::query()
            ->where('user_id', $vm->user_id)
            ->consumingResources()
            ->selectRaw('COALESCE(SUM(cpu_cores), 0) as cpu, COALESCE(SUM(ram_mb), 0) as ram, COALESCE(SUM(disk_gb), 0) as disk')
            ->first();

        $reservations = $this->reservationService->getUserReservations($vm->user_id, $excludeChangeId, lock: $useLocks);

        /** @var UserQuota|null $userQuota */
        $userQuota = UserQuota::query()->where('user_id', $vm->user_id)->first();
        $defaults = SystemSetting::getDefaultQuota();

        $checks = [
            [
                'kind' => ResourceKind::Cpu->value,
                'delta' => $cpuDelta,
                'used' => (int) ($usage->cpu ?? 0) + $reservations['cpu'],
                'max' => $userQuota !== null ? (int) $userQuota->max_cpu_cores : $defaults['max_cpu_cores'],
                'message' => Cast::string(__('messages.quota.cpu_exceeded')),
            ],
            [
                'kind' => ResourceKind::Ram->value,
                'delta' => $ramDelta,
                'used' => (int) ($usage->ram ?? 0) + $reservations['ram'],
                'max' => $userQuota !== null ? (int) $userQuota->max_ram_mb : $defaults['max_ram_mb'],
                'message' => Cast::string(__('messages.quota.ram_exceeded')),
            ],
            [
                'kind' => ResourceKind::Disk->value,
                'delta' => $diskDelta,
                'used' => (int) ($usage->disk ?? 0) + $reservations['disk'],
                'max' => $userQuota !== null ? (int) $userQuota->max_storage_gb : $defaults['max_storage_gb'],
                'message' => Cast::string(__('messages.quota.storage_exceeded')),
            ],
        ];

        foreach ($checks as $check) {
            if ($check['delta'] > 0 && $check['max'] !== -1 && ($check['used'] + $check['delta']) > $check['max']) {
                $blockingReasons[] = [
                    'code' => 'QUOTA_EXCEEDED',
                    'kind' => $check['kind'],
                    'message' => $check['message'],
                ];
            }
        }
    }
}
