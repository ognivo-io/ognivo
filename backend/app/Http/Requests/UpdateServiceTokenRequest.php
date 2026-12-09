<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\Auth\TokenAbility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating partial updates to an existing service token.
 */
final class UpdateServiceTokenRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'abilities' => ['sometimes', 'required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', Rule::enum(TokenAbility::class)],
            'rate_limit_per_minute' => ['sometimes', 'required', 'integer', 'min:10', 'max:6000'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ];
    }
}
