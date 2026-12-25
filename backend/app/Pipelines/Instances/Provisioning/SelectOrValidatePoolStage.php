<?php

declare(strict_types=1);

namespace App\Pipelines\Instances\Provisioning;

use App\Models\Host;
use App\Services\Storage\StoragePoolPlacementSelector;
use Closure;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Selects the optimal eligible root storage pool (or validates an admin-specified override)
 * before acquiring DB reservation locks.
 */
final readonly class SelectOrValidatePoolStage
{
    public function __construct(
        private StoragePoolPlacementSelector $placementSelector,
    ) {}

    public function handle(ProvisioningContext $context, Closure $next): mixed
    {
        $hostId = $context->hostId ?? throw new LogicException('Host ID must be resolved before selecting a storage pool.');
        $host = Host::with('storagePools')->findOrFail($hostId);

        if ($context->dto->hostStoragePoolId !== null) {
            $pool = $this->placementSelector->validateExplicitPool(
                host: $host,
                poolId: $context->dto->hostStoragePoolId,
                instanceType: $context->instanceType,
                diskGb: $context->diskGb,
                lock: false,
            );

            return $next($context->withHostStoragePoolId($pool->id));
        }

        $pool = $this->placementSelector->selectForHost(
            host: $host,
            instanceType: $context->instanceType,
            diskGb: $context->diskGb,
            lock: false,
        );

        if ($pool === null) {
            throw ValidationException::withMessages([
                'host_id' => [__('messages.host.insufficient_capacity')],
            ]);
        }

        return $next($context->withHostStoragePoolId($pool->id));
    }
}
