<?php

declare(strict_types=1);

namespace App\Services\Drift;

use App\Models\DriftReport;
use App\Models\User;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use Closure;
use Throwable;

/**
 * Stateless helper checking whether an open pool_mismatch drift report is resolved on the hypervisor.
 */
final class PoolMismatchRecheck
{
    /**
     * @param  Closure(string): void  $markResolved
     * @return array{outcome: string, message: string}
     */
    public function handle(
        DriftReport $drift,
        ?HypervisorDriverInterface $driver,
        User $admin,
        Closure $markResolved,
    ): array {
        $result = $this->evaluate($drift, $driver);
        if ($result['resolved']) {
            $markResolved($result['actual_state'] ?? '');

            return ['outcome' => $result['outcome'], 'message' => $result['message']];
        }

        if ($result['outcome'] === 'still_mismatched' && $result['actual_state'] !== null) {
            $drift->update(['actual_state' => $result['actual_state']]);
        }

        unset($admin);

        return ['outcome' => $result['outcome'], 'message' => $result['message']];
    }

    /**
     * @return array{outcome: string, message: string, resolved: bool, actual_state: string|null}
     */
    public function evaluate(DriftReport $drift, ?HypervisorDriverInterface $driver): array
    {
        $vm = $drift->virtualMachine;
        if ($vm === null || $driver === null) {
            return [
                'outcome' => 'still_mismatched',
                'message' => 'Unable to inspect VM storage pool layout.',
                'resolved' => false,
                'actual_state' => null,
            ];
        }

        try {
            $layout = $driver->getInstanceStorageLayout($vm);
        } catch (Throwable) {
            return [
                'outcome' => 'hypervisor_error',
                'message' => 'Failed to read live storage layout from hypervisor.',
                'resolved' => false,
                'actual_state' => null,
            ];
        }

        $vm->loadMissing('storagePool');
        $pool = $vm->storagePool;
        if ($pool !== null && $layout->rootPool !== null && $layout->rootPool === $pool->name) {
            return [
                'outcome' => 'resolved',
                'message' => 'Instance root pool now matches database record. Drift resolved.',
                'resolved' => true,
                'actual_state' => $layout->rootPool,
            ];
        }

        return [
            'outcome' => 'still_mismatched',
            'message' => 'Instance root pool still differs from database record.',
            'resolved' => false,
            'actual_state' => $layout->rootPool,
        ];
    }
}
