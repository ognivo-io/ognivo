<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\Storage\ResizeStorageVolumeDTO;
use App\Support\Vps\ResourceBounds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates external integration scale-up resize of a custom storage volume.
 */
final class ExternalResizeVolumeRequest extends FormRequest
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
            'size_gb' => ['required', 'integer', 'min:'.ResourceBounds::VOLUME_SIZE_GB_MIN, 'max:'.ResourceBounds::VOLUME_SIZE_GB_MAX],
        ];
    }

    public function toDTO(): ResizeStorageVolumeDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return ResizeStorageVolumeDTO::fromArray($validated);
    }
}
