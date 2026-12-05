<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Image\SshServerMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpsertImageTypeProfileRequest extends FormRequest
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
            'has_cloud_init' => ['required', 'boolean'],
            'cloud_init_alias_override' => ['nullable', 'string', 'max:255'],
            'has_agent' => ['sometimes', 'boolean'],
            'agent_requires_cdrom' => ['sometimes', 'boolean'],
            'ssh_server' => [
                'required',
                'string',
                Rule::in(array_map(static fn (SshServerMode $mode): string => $mode->value, SshServerMode::cases())),
            ],
            'default_user' => ['nullable', 'string', 'max:64'],
            'capabilities_source' => ['sometimes', 'string', Rule::in(['declared', 'discovered'])],
            'discovered_metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
