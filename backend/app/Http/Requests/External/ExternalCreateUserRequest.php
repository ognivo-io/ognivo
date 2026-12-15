<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\User\CreateUserDTO;
use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Override;

/**
 * Form Request validating creation of a tenant user via external integration API.
 */
final class ExternalCreateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $requestedRole = strtolower(trim(Cast::string($this->input('role', 'customer'))));

        return $requestedRole !== 'admin';
    }

    #[Override]
    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'External integrations cannot create administrator accounts.',
        ], 403));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['nullable', 'string', 'min:12', 'max:128'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive', 'pending'])],
            'quota_group_id' => ['nullable', 'integer', 'exists:quota_groups,id'],
        ];
    }

    public function toDTO(): CreateUserDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();
        $password = Cast::stringOrNull($validated['password'] ?? null) ?? Str::password(24);

        return CreateUserDTO::fromArray([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $password,
            'role' => 'customer',
            'status' => $validated['status'] ?? 'active',
            'quota_group_id' => $validated['quota_group_id'] ?? null,
        ]);
    }
}
