<?php

declare(strict_types=1);

namespace App\Http\Requests\TwoFactor;

use App\DTO\TwoFactor\CompleteTwoFactorLoginDTO;
use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Form request validating a pending login 2FA challenge submission.
 */
final class VerifyLoginTwoFactorRequest extends FormRequest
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
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $code = trim(Cast::string($this->input('code', ''), ''));
            $recoveryCode = trim(Cast::string($this->input('recovery_code', ''), ''));

            if ($code === '' && $recoveryCode === '') {
                $validator->errors()->add('code', 'Please enter a verification code or recovery code.');
            }
        });
    }

    public function toDTO(string $challengeId): CompleteTwoFactorLoginDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return CompleteTwoFactorLoginDTO::fromArray($challengeId, $validated);
    }
}
