<?php

declare(strict_types=1);

namespace App\Http\Requests\TwoFactor;

use App\DTO\TwoFactor\StartTwoFactorSwitchDTO;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StartTwoFactorSwitchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'target_method' => ['required', 'string', Rule::in(array_column(TwoFactorMethod::cases(), 'value'))],
            'current_password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $code = trim(Cast::string($this->input('code', ''), ''));
            $recoveryCode = trim(Cast::string($this->input('recovery_code', ''), ''));

            if ($code === '' && $recoveryCode === '') {
                $v->errors()->add('code', 'Please enter a verification code or recovery code.');
            }
        });
    }

    public function toDTO(): StartTwoFactorSwitchDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return StartTwoFactorSwitchDTO::fromArray($validated);
    }
}
