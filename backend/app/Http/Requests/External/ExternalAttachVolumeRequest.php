<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\Storage\AttachStorageVolumeDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates external integration attachment of a custom storage volume to an instance.
 */
final class ExternalAttachVolumeRequest extends FormRequest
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
            'virtual_machine_id' => ['required', 'integer', 'exists:virtual_machines,id'],
            'mount_path' => ['nullable', 'string', 'max:255'],
            'readonly' => ['sometimes', 'boolean'],
        ];
    }

    public function toDTO(): AttachStorageVolumeDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return AttachStorageVolumeDTO::fromArray($validated);
    }
}
