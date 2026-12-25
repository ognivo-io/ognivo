<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\Storage\CreateStorageVolumeDTO;
use App\Enums\Storage\VolumeContentType;
use App\Support\Cast;
use App\Support\Vps\ResourceBounds;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates external integration custom storage volume creation (no pool or storage_class field accepted).
 */
final class ExternalCreateVolumeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('service_token') !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'label' => ['required', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9][a-z0-9\-]*[a-z0-9]$/'],
            'content_type' => ['required', 'string', Rule::in(array_column(VolumeContentType::cases(), 'value'))],
            'size_gb' => ['required', 'integer', 'min:'.ResourceBounds::VOLUME_SIZE_GB_MIN, 'max:'.ResourceBounds::VOLUME_SIZE_GB_MAX],
            'host_id' => ['nullable', 'integer', 'exists:hosts,id', 'required_without:virtual_machine_id'],
            'virtual_machine_id' => ['nullable', 'integer', 'exists:virtual_machines,id'],
            'mount_path' => ['nullable', 'string', 'max:255'],
            'readonly' => ['sometimes', 'boolean'],
        ];
    }

    public function toDTO(): CreateStorageVolumeDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return CreateStorageVolumeDTO::fromArray($validated, Cast::int($validated['user_id'] ?? 0));
    }
}
