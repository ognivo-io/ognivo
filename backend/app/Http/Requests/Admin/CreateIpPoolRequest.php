<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\DTO\Network\CreateIpPoolDTO;
use App\Enums\Network\NetworkMode;
use App\Queries\Ipam\CheckPoolOverlapQuery;
use App\Services\Network\IpPoolConfigValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Form Request validating IP subnet pool creation payload.
 */
final class CreateIpPoolRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'host_id' => ['required', 'integer', 'exists:hosts,id'],
            'cidr' => ['required_without:subnet', 'nullable', 'string', 'max:64'],
            'subnet' => ['required_without:cidr', 'nullable', 'string', 'max:64'],
            'first_usable' => ['nullable', 'ip'],
            'last_usable' => ['nullable', 'ip'],
            'parent_interface' => ['required_unless:network_mode,manual', 'nullable', 'string', 'max:32'],
            'network_mode' => ['nullable', 'string', Rule::in(NetworkMode::values())],
            'gateway' => ['nullable', 'ip'],
            'dns_servers' => ['nullable', 'array'],
            'dns_servers.*' => ['ip'],
            'excluded_ips' => ['nullable', 'array'],
            'excluded_ips.*' => ['ip'],
            'cooldown_seconds' => ['nullable', 'integer', 'min:60', 'max:86400'],
            'ip_version' => ['sometimes', 'nullable', 'integer', 'in:4,6'],
            'is_public' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $ipVersion = 4;
            if ($this->has('ip_version') && $this->input('ip_version') !== null && $this->input('ip_version') !== '') {
                if ($v->errors()->has('ip_version')) {
                    return;
                }

                $ipVersion = (int) $this->input('ip_version');
            }

            if ($ipVersion !== 4 && $ipVersion !== 6) {
                return;
            }

            $cidr = (string) ($this->input('cidr') ?: $this->input('subnet'));
            if ($cidr === '') {
                return;
            }

            $rawMode = $this->input('network_mode');
            $networkMode = is_string($rawMode) && $rawMode !== ''
                ? NetworkMode::tryFrom($rawMode)
                : NetworkMode::Routed;
            if ($networkMode === null) {
                return;
            }

            $rawGateway = $this->input('gateway');
            $gateway = is_string($rawGateway) && trim($rawGateway) !== '' ? $rawGateway : null;
            $excludedIps = is_array($this->input('excluded_ips')) ? $this->input('excluded_ips') : [];
            $rawFirst = $this->input('first_usable');
            $firstUsable = is_string($rawFirst) && trim($rawFirst) !== '' ? $rawFirst : null;
            $rawLast = $this->input('last_usable');
            $lastUsable = is_string($rawLast) && trim($rawLast) !== '' ? $rawLast : null;

            $errors = IpPoolConfigValidator::validate(
                $networkMode,
                $cidr,
                $gateway,
                $excludedIps,
                $firstUsable,
                $lastUsable,
                $ipVersion,
            );
            foreach ($errors as $field => $messages) {
                foreach ($messages as $msg) {
                    $v->errors()->add($field, $msg);
                }
            }

            if (! $v->errors()->has('cidr')) {
                // Overlap detection
                $hostId = (int) $this->input('host_id');
                $isPublic = $this->has('is_public') ? (bool) $this->input('is_public') : true;

                $conflictingPool = app(CheckPoolOverlapQuery::class)->findConflict($cidr, $hostId, $isPublic);
                if ($conflictingPool !== null) {
                    $v->errors()->add('cidr', sprintf(
                        "Subnet '%s' overlaps with existing pool '%s' (ID #%d, CIDR %s).",
                        $cidr,
                        $conflictingPool->name,
                        $conflictingPool->id,
                        $conflictingPool->cidr
                    ));
                }
            }
        });
    }

    public function toDTO(): CreateIpPoolDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        if (empty($validated['cidr']) && ! empty($validated['subnet'])) {
            $validated['cidr'] = $validated['subnet'];
        }

        return CreateIpPoolDTO::fromArray($validated);
    }
}
