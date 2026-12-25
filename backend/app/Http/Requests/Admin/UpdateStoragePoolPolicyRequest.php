<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\DTO\Storage\UpdateStoragePoolPolicyDTO;
use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StoragePoolUsage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating administrative policy updates on a discovered storage pool.
 */
final class UpdateStoragePoolPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'usage' => ['sometimes', 'string', Rule::in(StoragePoolUsage::values())],
            'allowed_instance_types' => ['sometimes', 'string', Rule::in(InstanceTypeScope::values())],
            'is_active' => ['sometimes', 'boolean'],
            'allow_snapshots' => ['sometimes', 'boolean'],
            'manual_total_gb' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'disk_reserve_gb' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'disk_overcommit' => ['sometimes', 'numeric', 'min:1', 'max:4'],
            'max_physical_usage_percent' => ['sometimes', 'integer', 'min:1', 'max:99'],
            'max_volume_size_gb' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function toDTO(): UpdateStoragePoolPolicyDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return UpdateStoragePoolPolicyDTO::fromArray($validated);
    }
}
