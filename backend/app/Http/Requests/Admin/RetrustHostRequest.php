<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Form Request validating re-trusting an existing host node with a new trust token.
 */
final class RetrustHostRequest extends FormRequest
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
            'token' => ['required', 'string'],
        ];
    }

    public function token(): string
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return Cast::string($validated['token'] ?? '');
    }
}
