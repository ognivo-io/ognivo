<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class ConfirmVolumeDeletionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'confirm_volume_absent' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
