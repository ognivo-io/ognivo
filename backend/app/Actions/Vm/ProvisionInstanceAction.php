<?php

declare(strict_types=1);

namespace App\Actions\Vm;

use App\DTO\Vm\CreateVmDTO;
use App\Models\User;
use App\Pipelines\Instances\Provisioning\AuthorizePlanProvisioningStage;
use App\Pipelines\Instances\Provisioning\EnsureUserIsActiveStage;
use App\Pipelines\Instances\Provisioning\ProvisioningContext;
use App\Pipelines\Instances\Provisioning\ResolvePlanOrCustomSpecStage;
use App\Pipelines\Instances\Provisioning\SelectOrValidateHostStage;
use App\Pipelines\Instances\Provisioning\SelectOrValidatePoolStage;
use App\Pipelines\Instances\Provisioning\ValidateImageAndAccessPlanStage;
use App\Pipelines\Instances\Provisioning\ValidateIpFamiliesStage;
use App\ValueObjects\Vm\ProvisionedInstance;
use Illuminate\Pipeline\Pipeline;

/**
 * Orchestrates instance provisioning through the pre-lock validation pipeline
 * followed by atomic quota reservation, persistence, IP allocation, and job dispatch.
 */
final readonly class ProvisionInstanceAction
{
    public function __construct(
        private Pipeline $pipeline,
        private ReserveAndPersistInstanceAction $reserveAndPersist,
    ) {}

    public function handle(User $user, CreateVmDTO $dto): ProvisionedInstance
    {
        /** @var ProvisioningContext $context */
        $context = $this->pipeline
            ->send(new ProvisioningContext(user: $user, dto: $dto))
            ->through([
                EnsureUserIsActiveStage::class,
                ValidateIpFamiliesStage::class,
                ResolvePlanOrCustomSpecStage::class,
                ValidateImageAndAccessPlanStage::class,
                SelectOrValidateHostStage::class,
                SelectOrValidatePoolStage::class,
                AuthorizePlanProvisioningStage::class,
            ])
            ->thenReturn();

        return $this->reserveAndPersist->handle($context);
    }
}
