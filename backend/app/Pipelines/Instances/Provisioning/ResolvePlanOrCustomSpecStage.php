<?php

declare(strict_types=1);

namespace App\Pipelines\Instances\Provisioning;

use App\Enums\Vm\InstanceType;
use App\Models\SystemSetting;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\States\VpsPlan\Published as PlanPublished;
use App\States\VpsPlanVersion\Published as VersionPublished;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * Resolves resource specs from a published VPS plan version or custom DTO parameters,
 * and enforces platform virtualization mode availability.
 */
final readonly class ResolvePlanOrCustomSpecStage
{
    /**
     * @param  Closure(ProvisioningContext): mixed  $next
     */
    public function handle(ProvisioningContext $context, Closure $next): mixed
    {
        $updated = $context->dto->vpsPlanId !== null
            ? $this->resolveFromPlan($context, $context->dto->vpsPlanId)
            : $this->resolveFromCustomSpec($context);

        $this->ensureVirtualizationModeEnabled($updated->instanceType);

        return $next($updated);
    }

    private function resolveFromPlan(ProvisioningContext $context, int $vpsPlanId): ProvisioningContext
    {
        /** @var VpsPlan|null $plan */
        $plan = VpsPlan::with('currentVersion')->find($vpsPlanId);
        if ($plan === null || ! $plan->status->equals(PlanPublished::class)) {
            throw $this->validationExceptionWithCode(
                'vps_plan_id',
                'The selected VPS plan is not available.',
                'PLAN_NOT_AVAILABLE',
            );
        }

        /** @var VpsPlanVersion|null $version */
        $version = $plan->currentVersion;
        if ($version === null || ! $version->status->equals(VersionPublished::class)) {
            throw $this->validationExceptionWithCode(
                'vps_plan_id',
                'The selected VPS plan does not have a published version available.',
                'VERSION_NOT_AVAILABLE',
            );
        }

        $netDownloadMbps = $version->net_download_mbps;
        $netUploadMbps = $version->net_upload_mbps;

        return $context->withResolvedSpec(
            cpuCores: (int) $version->cpu_cores,
            ramMb: (int) $version->ram_mb,
            diskGb: (int) $version->disk_gb,
            instanceType: $version->instance_type,
            netDownloadMbps: $netDownloadMbps,
            netUploadMbps: $netUploadMbps,
            requiresNetworkLimits: $netDownloadMbps !== null || $netUploadMbps !== null,
            vpsPlanVersion: $version,
            vpsPlanVersionId: $version->id,
        );
    }

    private function resolveFromCustomSpec(ProvisioningContext $context): ProvisioningContext
    {
        $defaultType = SystemSetting::isVmEnabled()
            ? InstanceType::VirtualMachine
            : InstanceType::Container;

        return $context->withResolvedSpec(
            cpuCores: $context->dto->cpuCores ?? 0,
            ramMb: $context->dto->ramMb ?? 0,
            diskGb: $context->dto->diskGb ?? 0,
            instanceType: $context->dto->instanceType ?? $defaultType,
            netDownloadMbps: null,
            netUploadMbps: null,
            requiresNetworkLimits: false,
            vpsPlanVersion: null,
            vpsPlanVersionId: null,
        );
    }

    private function ensureVirtualizationModeEnabled(InstanceType $instanceType): void
    {
        if ($instanceType->isVirtualMachine() && ! SystemSetting::isVmEnabled()) {
            /** @var string $msg */
            $msg = __('messages.vm.vm_mode_disabled');
            throw ValidationException::withMessages(['instance_type' => [$msg]]);
        }

        if ($instanceType->isContainer() && ! SystemSetting::isContainerEnabled()) {
            /** @var string $msg */
            $msg = __('messages.vm.container_mode_disabled');
            throw ValidationException::withMessages(['instance_type' => [$msg]]);
        }
    }

    private function validationExceptionWithCode(string $field, string $message, string $code): ValidationException
    {
        $exception = ValidationException::withMessages([$field => [$message]]);
        $exception->response = response()->json([
            'message' => $message,
            'code' => $code,
            'errors' => $exception->errors(),
        ], 422);

        return $exception;
    }
}
