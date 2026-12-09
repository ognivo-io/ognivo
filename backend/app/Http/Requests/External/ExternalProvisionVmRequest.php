<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\Vm\CreateVmDTO;
use App\Support\Cast;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating external integration VM provisioning on behalf of a tenant user.
 */
final class ExternalProvisionVmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('service_token') !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $userId = Cast::int($this->input('user_id'));
        $hostId = $this->input('host_id');

        $nameRules = [
            'required',
            'string',
            'min:3',
            'max:63',
            'regex:/^[a-z0-9][a-z0-9\-]+[a-z0-9]$/',
        ];

        if ($hostId !== null && $userId > 0) {
            $nameRules[] = Rule::unique('virtual_machines')->where(
                fn (Builder $query): Builder => $query
                    ->where('user_id', $userId)
                    ->where('host_id', $hostId)
                    ->where('status', '!=', 'deleted')
            );
        }

        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'name' => $nameRules,
            'vps_plan_id' => ['required', 'integer', 'exists:vps_plans,id'],
            'os_image' => [
                'required',
                'string',
                'max:255',
                Rule::exists('images', 'name')->where('enabled', true),
            ],
            'host_id' => ['nullable', 'integer', 'exists:hosts,id'],
            'ip_families' => ['sometimes', 'array', 'min:1', 'max:2'],
            'ip_families.*' => ['required', 'integer', 'in:4,6', 'distinct'],
            'ssh_key_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'ssh_key_ids.*' => [
                'required',
                'integer',
                Rule::exists('ssh_keys', 'id')->where('user_id', $userId),
            ],
            'password_mode' => ['sometimes', 'nullable', 'string', Rule::in(['generate', 'custom', 'none'])],
            'password' => ['required_if:password_mode,custom', 'nullable', 'string', 'min:12', 'max:128'],
        ];
    }

    public function toDTO(): CreateVmDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return CreateVmDTO::fromArray($validated);
    }
}
