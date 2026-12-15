<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

/**
 * Shared validation rules for host onboarding endpoints (trust token and certificate pinning).
 */
final class HostOnboardingRules
{
    /**
     * @param  array<string, mixed>  $specificRules
     * @return array<string, mixed>
     */
    public static function rules(array $specificRules = []): array
    {
        return array_merge(
            $specificRules,
            [
                'driver' => ['nullable', 'string', Rule::in(['fake', 'incus', 'lxd'])],
                'region' => ['nullable', 'string', 'max:255'],
                'is_active' => ['nullable', 'boolean'],
                'total_cpu_cores' => ['nullable', 'integer', 'min:1'],
                'total_ram_mb' => ['nullable', 'integer', 'min:1024'],
                'total_storage_gb' => ['nullable', 'integer', 'min:10'],
                'cpu_overcommit' => ['nullable', 'numeric', 'min:1', 'max:16'],
                'ram_overcommit' => ['nullable', 'numeric', 'min:1', 'max:4'],
                'disk_overcommit' => ['nullable', 'numeric', 'min:1', 'max:4'],
                'settings' => ['nullable', 'array'],
            ],
            ImageSelectionRules::rules(),
        );
    }
}
