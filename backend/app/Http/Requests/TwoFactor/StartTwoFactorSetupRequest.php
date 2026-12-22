<?php

declare(strict_types=1);

namespace App\Http\Requests\TwoFactor;

use App\DTO\TwoFactor\StartTotpSetupDTO;
use Illuminate\Foundation\Http\FormRequest;

final class StartTwoFactorSetupRequest extends FormRequest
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
            'current_password' => ['required', 'string'],
        ];
    }

    public function toDTO(): StartTotpSetupDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return StartTotpSetupDTO::fromArray($validated);
    }
}
