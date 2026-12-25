<?php

declare(strict_types=1);

namespace App\Http\Requests\Storage;

use App\DTO\Storage\ResizeStorageVolumeDTO;
use App\Support\Vps\ResourceBounds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates scaling up a custom storage volume.
 */
final class ResizeStorageVolumeRequest extends FormRequest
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
