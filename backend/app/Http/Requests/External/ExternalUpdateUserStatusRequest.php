<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\Models\User;
use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Override;

/**
 * Form Request validating updating a tenant user's status via external integration API.
 */
final class ExternalUpdateUserStatusRequest extends FormRequest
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
        return [
            'status' => ['required', 'string', Rule::in(['active', 'inactive', 'suspended'])],
        ];
    }

    public function status(): string
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return Cast::string($validated['status'] ?? '');
    }
}
