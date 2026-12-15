<?php

declare(strict_types=1);

namespace App\Actions\Vm;

use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanChange;
use App\Services\Vps\VpsPlanChangeService;

/**
 * Request a VPS plan upgrade or downgrade on behalf of a VM owner via external API.
 */
final readonly class RequestExternalVmPlanChangeAction
{
    public function __construct(
        private VpsPlanChangeService $planChangeService,
    ) {}

    public function handle(VirtualMachine $virtualMachine, int $vpsPlanId): ?VpsPlanChange
    {
        /** @var VpsPlan $plan */
        $plan = VpsPlan::with('currentVersion')->findOrFail($vpsPlanId);
        $targetVersion = $plan->currentVersion;

        if ($targetVersion === null) {
            return null;
        }

        /** @var User $owner */
        $owner = $virtualMachine->user;

        return $this->planChangeService->request($virtualMachine, $targetVersion, $owner, isAdmin: true);
    }
}
