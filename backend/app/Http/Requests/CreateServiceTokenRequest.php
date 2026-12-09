<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\Auth\TokenAbility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating service token creation payload.
 */
final class CreateServiceTokenRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', Rule::enum(TokenAbility::class)],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:10', 'max:6000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }
}
