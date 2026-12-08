<?php

declare(strict_types=1);

namespace App\Pipelines\Instances\Provisioning;

use App\Models\Image;
use App\Services\Access\InitialAccessPlanner;
use App\Services\ImageProfileValidator;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * Enforces the image allowlist, container Linux-only rule, image capability profile,
 * and builds the initial guest access plan.
 */
final readonly class ValidateImageAndAccessPlanStage
{
    public function __construct(
        private ImageProfileValidator $profileValidator,
        private InitialAccessPlanner $initialAccessPlanner,
    ) {}

    /**
     * @param  Closure(ProvisioningContext): mixed  $next
     */
    public function handle(ProvisioningContext $context, Closure $next): mixed
    {
        $allowedImage = Image::where('name', $context->dto->osImage)->where('enabled', true)->first();
        if ($allowedImage === null) {
            throw ValidationException::withMessages([
                'os_image' => ['The selected image is not in the allowlist or is disabled.'],
            ]);
        }

        if ($context->instanceType->isContainer() && ! $allowedImage->os_type->isLinux()) {
            throw ValidationException::withMessages([
                'instance_type' => ['Containers (LXC) can only run Linux operating system images.'],
            ]);
        }

        $cloudInit = $context->dto->cloudInit;
        $hasTenantCloudInit = is_array($cloudInit) && array_filter(
            $cloudInit,
            static fn (mixed $value): bool => $value !== null && $value !== ''
        ) !== [];
        $tenantUserData = is_array($cloudInit)
            && isset($cloudInit['user-data'])
            && is_string($cloudInit['user-data'])
            && $cloudInit['user-data'] !== ''
                ? $cloudInit['user-data']
                : null;

        $profile = $this->profileValidator->validateProfileForCreation(
            $allowedImage,
            $context->instanceType,
            hasTenantCloudInit: $hasTenantCloudInit,
        );

        $accessPlan = $this->initialAccessPlanner->plan(
            image: $allowedImage,
            profile: $profile,
            instanceType: $context->instanceType,
            ownerUserId: $context->user->id,
            rawPasswordMode: $context->dto->passwordMode,
            rawPassword: $context->dto->password,
            sshKeyIds: $context->dto->sshKeyIds,
            tenantUserData: $tenantUserData,
            sshKeyOwnershipErrorMessage: 'One or more selected SSH keys do not belong to the authenticated user.',
        );

        return $next($context->withImageAndAccessPlan($allowedImage, $profile, $accessPlan));
    }
}
