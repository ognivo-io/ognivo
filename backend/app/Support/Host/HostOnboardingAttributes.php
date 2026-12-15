<?php

declare(strict_types=1);

namespace App\Support\Host;

use App\DTO\Host\HostOnboardingDTO;
use App\Enums\Hypervisor\CapacitySource;

/**
 * Builds Host model attributes from onboarding input without injecting placeholder capacity totals.
 */
final class HostOnboardingAttributes
{
    /**
     * @return array<string, mixed>
     */
    public static function fromDTO(HostOnboardingDTO $dto): array
    {
        $attributes = [
            'driver' => $dto->driver,
            'region' => $dto->region,
            'is_active' => $dto->isActive,
            'auto_attach_images' => $dto->autoAttachImages,
            'cpu_overcommit' => $dto->cpuOvercommit,
            'ram_overcommit' => $dto->ramOvercommit,
            'disk_overcommit' => $dto->diskOvercommit,
            'settings' => $dto->settings,
        ];

        $manualTotals = [
            'total_cpu_cores' => $dto->totalCpuCores,
            'total_ram_mb' => $dto->totalRamMb,
            'total_storage_gb' => $dto->totalStorageGb,
        ];

        foreach ($manualTotals as $column => $value) {
            if ($value !== null) {
                $attributes[$column] = $value;
                $attributes['capacity_source'] = CapacitySource::Manual->value;
            }
        }

        return $attributes;
    }
}
