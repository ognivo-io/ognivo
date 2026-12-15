<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\Vm\VmActionDTO;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating lifecycle actions on a virtual machine via external API.
 */
final class ExternalVmActionRequest extends FormRequest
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
            'action' => ['required', 'string', Rule::in(['start', 'stop', 'restart', 'suspend', 'delete', 'reinstall'])],
            'force' => ['nullable', 'boolean'],
            'os_image' => ['nullable', 'string', 'max:255', Rule::exists('images', 'name')->where('enabled', true)],
            'password_mode' => ['sometimes', 'nullable', 'string', Rule::in(['generate', 'custom', 'none'])],
            'password' => ['required_if:password_mode,custom', 'nullable', 'string', 'min:12', 'max:128'],
        ];
    }

    public function toDTO(): VmActionDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return VmActionDTO::fromArray($validated);
    }
}
