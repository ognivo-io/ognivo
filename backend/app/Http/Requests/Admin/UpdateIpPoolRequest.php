<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\IpAllocationStatus;
use App\Models\IpPool;
use App\Services\IpManagementService;
use App\Services\Network\IpPoolConfigValidator;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Form Request validating IP subnet pool updates.
 */
final class UpdateIpPoolRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'dns_servers' => ['nullable', 'array'],
            'dns_servers.*' => ['ip'],
            'excluded_ips' => ['nullable', 'array'],
            'excluded_ips.*' => ['ip'],
            'cooldown_seconds' => ['nullable', 'integer', 'min:60', 'max:86400'],
            'ip_version' => ['sometimes', 'nullable', 'integer', 'in:4,6'],
            'active' => ['nullable', 'boolean'],
            'is_public' => ['nullable', 'boolean'],
            'gateway' => ['nullable', 'ip'],
            'first_usable' => ['nullable', 'ip'],
            'last_usable' => ['nullable', 'ip'],
            'cidr' => ['nullable', 'string', 'max:64'],
            'host_id' => ['nullable', 'integer', 'exists:hosts,id'],
            'network_mode' => ['nullable', 'string', Rule::in(['routed', 'bridged', 'macvlan', 'manual'])],
            'parent_interface' => ['nullable', 'string', 'max:32'],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            /** @var IpPool|null $pool */
            $pool = $this->route('ipPool');
            if (! $pool instanceof IpPool) {
                return;
            }

            if ($this->has('ip_version') && $this->input('ip_version') !== null && $this->input('ip_version') !== '') {
                $rawVersion = $this->input('ip_version');
                if ((is_int($rawVersion) || (is_string($rawVersion) && ctype_digit($rawVersion))) && (int) $rawVersion !== $pool->ip_version) {
                    $translated = __('messages.ip.ip_version_immutable');
                    $v->errors()->add(
                        'ip_version',
                        is_string($translated) ? $translated : 'IP version cannot be changed after the pool is created.'
                    );
                }
            }

            $cooldownLimit = now()->subSeconds($pool->cooldown_seconds);
            $activeOrCoolingQuery = $pool->allocations()
                ->where(function (Builder $query) use ($cooldownLimit): void {
                    $query->where('status', IpAllocationStatus::Allocated->value)
                        ->orWhere(function (Builder $sub) use ($cooldownLimit): void {
                            $sub->where('status', IpAllocationStatus::Cooling->value)
                                ->where('released_at', '>', $cooldownLimit);
                        });
                });

            $hasAllocations = (clone $activeOrCoolingQuery)->count() > 0;

            $rawGateway = $this->input('gateway');
            $effectiveGateway = $this->has('gateway')
                ? (is_string($rawGateway) && trim($rawGateway) !== '' ? $rawGateway : null)
                : $pool->gateway;

            // Enforce immutability of cidr, host_id, network_mode, and L2 gateway when allocations exist
            if ($hasAllocations) {
                if ($this->has('cidr') && $this->input('cidr') !== null && $this->input('cidr') !== $pool->cidr) {
                    $v->errors()->add('cidr', 'CIDR cannot be modified when allocations exist in the pool.');
                }
                if ($this->has('host_id') && $this->input('host_id') !== null && (int) $this->input('host_id') !== $pool->host_id) {
                    $v->errors()->add('host_id', 'Host node cannot be modified when allocations exist in the pool.');
                }
                if ($this->has('network_mode') && $this->input('network_mode') !== null && $this->input('network_mode') !== $pool->network_mode) {
                    $v->errors()->add('network_mode', 'Network mode cannot be modified when allocations exist in the pool.');
                }
                if ($this->has('gateway') && $effectiveGateway !== $pool->gateway && ($pool->network_mode === 'bridged' || $pool->network_mode === 'macvlan')) {
                    $v->errors()->add('gateway', 'Gateway cannot be modified when allocations exist in bridged or macvlan pools.');
                }
            }

            $inputMode = $this->input('network_mode');
            $effectiveMode = is_string($inputMode) && $inputMode !== '' ? $inputMode : $pool->network_mode;
            $resultingInterface = $this->exists('parent_interface')
                ? $this->input('parent_interface')
                : $pool->parent_interface;

            if ($effectiveMode !== 'manual' && trim(is_string($resultingInterface) ? $resultingInterface : '') === '') {
                $v->errors()->add('parent_interface', 'Parent interface is required when network mode is not manual.');
            }

            $effectiveCidr = (string) ($this->input('cidr') ?: $pool->cidr);
            $effectiveExcluded = $this->has('excluded_ips')
                ? (is_array($this->input('excluded_ips')) ? $this->input('excluded_ips') : [])
                : ($pool->excluded_ips ?? []);
            $cidrChanged = $effectiveCidr !== $pool->cidr;
            $calculatedRange = null;
            if ($cidrChanged) {
                try {
                    $parsed = Cidr::fromString($effectiveCidr);
                    if ($parsed->family() === $pool->ip_version) {
                        $usable = $parsed->defaultUsableRange();
                        $calculatedRange = [
                            'first' => $usable['first']->toString(),
                            'last' => $usable['last']->toString(),
                        ];
                    }
                } catch (InvalidCidrException) {
                    // Reported below by IpPoolConfigValidator::validate().
                }
            }
            $effectiveFirst = (string) ($this->input('first_usable') ?: ($calculatedRange !== null ? $calculatedRange['first'] : $pool->first_usable));
            $effectiveLast = (string) ($this->input('last_usable') ?: ($calculatedRange !== null ? $calculatedRange['last'] : $pool->last_usable));

            if (in_array($effectiveMode, ['routed', 'bridged', 'macvlan', 'manual'], true)) {
                $errors = IpPoolConfigValidator::validate(
                    $effectiveMode,
                    $effectiveCidr,
                    $effectiveGateway,
                    $effectiveExcluded,
                    $effectiveFirst,
                    $effectiveLast,
                    $pool->ip_version,
                );
                foreach ($errors as $field => $messages) {
                    foreach ($messages as $msg) {
                        $v->errors()->add($field, $msg);
                    }
                }
            }

            // Verify that no active or cooling allocation falls outside the new range
            try {
                $firstAddr = IpAddress::fromString($effectiveFirst);
                $lastAddr = IpAddress::fromString($effectiveLast);

                if ($firstAddr->family() === $lastAddr->family()) {
                    $allocations = $activeOrCoolingQuery->get(['ip_string']);

                    foreach ($allocations as $alloc) {
                        try {
                            $allocAddr = IpAddress::fromString($alloc->ip_string);
                        } catch (InvalidIpAddressException) {
                            continue;
                        }

                        if (
                            $allocAddr->family() === $firstAddr->family()
                            && ($allocAddr->compare($firstAddr) < 0 || $allocAddr->compare($lastAddr) > 0)
                        ) {
                            $v->errors()->add('first_usable', sprintf(
                                'Cannot adjust IP range: existing allocation %s falls outside the new range (%s - %s).',
                                $alloc->ip_string,
                                $effectiveFirst,
                                $effectiveLast
                            ));
                            break;
                        }
                    }
                }
            } catch (InvalidIpAddressException) {
                // Reported above by IpPoolConfigValidator::validate().
            }

            if (in_array($effectiveMode, ['routed', 'bridged', 'macvlan', 'manual'], true) && ! $v->errors()->has('cidr')) {
                // Overlap check
                $effectiveHostId = (int) ($this->input('host_id') ?: $pool->host_id);
                $effectiveIsPublic = $this->has('is_public') ? (bool) $this->input('is_public') : $pool->is_public;

                $conflictingPool = app(IpManagementService::class)->checkPoolOverlap($effectiveCidr, $effectiveHostId, $effectiveIsPublic, $pool->id);
                if ($conflictingPool !== null) {
                    $v->errors()->add('cidr', sprintf(
                        "Subnet '%s' overlaps with existing pool '%s' (ID #%d, CIDR %s).",
                        $effectiveCidr,
                        $conflictingPool->name,
                        $conflictingPool->id,
                        $conflictingPool->cidr
                    ));
                }
            }
        });
    }
}
