<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Vm\VmLockScope;
use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating administrative unsuspend scope selection (admin, external, or all).
 */
final class AdminUnsuspendVmRequest extends FormRequest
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
            'scope' => ['sometimes', 'nullable', 'string', Rule::in(VmLockScope::adminRemovableValues())],
        ];
    }

    public function scope(): string
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return Cast::string($validated['scope'] ?? VmLockScope::Admin->value, VmLockScope::Admin->value);
    }
}
