<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\Vm\ResetVmPasswordDTO;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating guest OS password reset via external API.
 */
final class ExternalResetVmPasswordRequest extends FormRequest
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
            'password_mode' => ['sometimes', 'nullable', 'string', Rule::in(['generate', 'custom'])],
            'password' => ['required_if:password_mode,custom', 'nullable', 'string', 'min:12', 'max:128'],
        ];
    }

    public function toDTO(): ResetVmPasswordDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return ResetVmPasswordDTO::fromArray($validated);
    }
}
