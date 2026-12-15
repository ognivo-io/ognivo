<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\User\UpdateUserDTO;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Override;

/**
 * Form Request validating updating a tenant user via external integration API.
 */
final class ExternalUpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $targetUser = $this->route('user');

        return ! ($targetUser instanceof User && $targetUser->hasRole('admin'));
    }

    #[Override]
    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'External integrations cannot modify administrator accounts.',
        ], 403));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $targetUser = $this->route('user');
        $userId = $targetUser instanceof User ? $targetUser->id : null;

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'quota_group_id' => ['sometimes', 'nullable', 'integer', 'exists:quota_groups,id'],
        ];
    }

    public function toDTO(): UpdateUserDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return UpdateUserDTO::fromArray($validated);
    }
}
