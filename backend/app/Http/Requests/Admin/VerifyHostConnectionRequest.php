<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\DTO\Host\VerifyHostConnectionDTO;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating pre-save or dynamic hypervisor connection verification.
 */
final class VerifyHostConnectionRequest extends FormRequest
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
            'endpoint_url' => ['required', 'string', 'max:255'],
            'driver' => ['nullable', 'string', Rule::in(['fake', 'incus', 'lxd'])],
            'expected_fingerprint' => ['nullable', 'string', 'max:128'],
            'server_certificate' => ['nullable', 'string'],
            'token' => ['nullable', 'string'],
            'host_id' => ['nullable', 'integer', 'exists:hosts,id'],
        ];
    }

    public function toDTO(): VerifyHostConnectionDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return VerifyHostConnectionDTO::fromArray($validated);
    }
}
