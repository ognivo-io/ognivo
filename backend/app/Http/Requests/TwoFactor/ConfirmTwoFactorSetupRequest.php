<?php

declare(strict_types=1);

namespace App\Http\Requests\TwoFactor;

use App\DTO\TwoFactor\ConfirmTwoFactorSetupDTO;
use Illuminate\Foundation\Http\FormRequest;

final class ConfirmTwoFactorSetupRequest extends FormRequest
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
            'code' => ['required', 'string', 'max:16'],
        ];
    }

    public function toDTO(): ConfirmTwoFactorSetupDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return ConfirmTwoFactorSetupDTO::fromArray($validated);
    }
}
