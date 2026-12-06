<?php

declare(strict_types=1);

namespace App\Pipelines\Instances\Provisioning;

use App\Exceptions\Ipv6PoolUnavailableException;
use App\Models\Host;
use App\Services\HostSelector;
use App\States\Host\Ok as HostOk;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * Optimistically selects an eligible host or validates an explicitly requested host
 * before entering the quota lock and database transaction.
 */
final readonly class SelectOrValidateHostStage
{
    public function __construct(
        private HostSelector $hostSelector,
    ) {}

    /**
     * @param  Closure(ProvisioningContext): mixed  $next
     */
    public function handle(ProvisioningContext $context, Closure $next): mixed
    {
        $hostId = $context->dto->hostId !== null
            ? $this->validateExplicitHost($context, $context->dto->hostId)
            : $this->selectEligibleHost($context);

        return $next($context->withHostId($hostId));
    }

    private function validateExplicitHost(ProvisioningContext $context, int $hostId): int
    {
        $chosenHost = Host::find($hostId);
        if ($chosenHost === null) {
            throw ValidationException::withMessages([
                'host_id' => [__('messages.host.not_active_or_available')],
            ]);
        }

        $this->hostSelector->validateHost(
            $chosenHost,
            $this->buildRequirements($context, $context->requiresNetworkLimits),
            $context->ipFamilies,
        );

        return $chosenHost->id;
    }

    private function selectEligibleHost(ProvisioningContext $context): int
    {
        $chosenHost = $this->hostSelector->select(
            $this->buildRequirements($context, $context->requiresNetworkLimits),
            $context->ipFamilies,
        );

        if ($chosenHost !== null) {
            return $chosenHost->id;
        }

        $this->throwHostSelectionFailure($context);
    }

    private function throwHostSelectionFailure(ProvisioningContext $context): never
    {
        if ($context->requiresNetworkLimits && $this->hasHostWithoutNetworkLimits($context)) {
            throw $this->validationExceptionWithCode(
                'ip_pool',
                'Network bandwidth limits are not supported on hosts with only manual or macvlan IP pools.',
                'NETWORK_LIMIT_NOT_SUPPORTED_MODE',
            );
        }

        if (in_array(6, $context->ipFamilies, true) && $this->hasHostWithIpv4Only($context)) {
            throw new Ipv6PoolUnavailableException;
        }

        $hasAnyActiveHost = Host::where('is_active', true)->where('status', HostOk::$name)->exists();
        $errorMsg = $hasAnyActiveHost
            ? __('messages.host.no_capacity')
            : __('messages.host.no_active_host');

        throw ValidationException::withMessages(['host_id' => [$errorMsg]]);
    }

    private function hasHostWithoutNetworkLimits(ProvisioningContext $context): bool
    {
        return $this->hostSelector->select(
            $this->buildRequirements($context, false),
            $context->ipFamilies,
        ) !== null;
    }

    private function hasHostWithIpv4Only(ProvisioningContext $context): bool
    {
        return $this->hostSelector->select(
            $this->buildRequirements($context, $context->requiresNetworkLimits),
            [4],
        ) !== null;
    }

    /**
     * @return array{os_image: string, instance_type: string, cpu_cores: int, ram_mb: int, disk_gb: int, requires_network_limits: bool}
     */
    private function buildRequirements(ProvisioningContext $context, bool $requiresNetworkLimits): array
    {
        return [
            'os_image' => $context->dto->osImage,
            'instance_type' => $context->instanceType->value,
            'cpu_cores' => $context->cpuCores,
            'ram_mb' => $context->ramMb,
            'disk_gb' => $context->diskGb,
            'requires_network_limits' => $requiresNetworkLimits,
        ];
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
