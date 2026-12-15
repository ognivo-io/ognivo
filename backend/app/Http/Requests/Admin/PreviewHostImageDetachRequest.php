<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Cast;
use App\ValueObjects\Image\ImageSelection;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Form Request validating previewing image detachment impact on a host node.
 */
final class PreviewHostImageDetachRequest extends FormRequest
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
        return ImageSelectionRules::forPreviewRequest();
    }

    public function toImageSelection(): ImageSelection
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();
        $imagesPayload = Cast::arrayOrNull($validated['images'] ?? null) ?? [];

        return ImageSelection::fromArray($imagesPayload);
    }
}
