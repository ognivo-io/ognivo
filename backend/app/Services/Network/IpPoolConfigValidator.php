<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Enums\Network\NetworkMode;
use App\Services\Network\PoolValidation\PoolValidationContext;
use App\Services\Network\PoolValidation\PoolValidationRuleInterface;
use App\Services\Network\PoolValidation\Rules\IpVersionAndMaxExcludedRule;
use App\Services\Network\PoolValidation\Rules\PoolCidrAndPrefixRule;
use App\Services\Network\PoolValidation\Rules\PoolUsableRangeAndGatewayRule;
use InvalidArgumentException;

/**
 * Validates IP pool configuration across all supported network modes and address families (IPv4/IPv6).
 */
final class IpPoolConfigValidator
{
    /**
     * Validate IP pool configuration for a given network mode and IP family.
     *
     * @param  array<array-key, mixed>  $excludedIps
     * @return array<string, list<string>>
     */
    public static function validate(
        NetworkMode|string $networkMode,
        string $cidr,
        ?string $gateway = null,
        array $excludedIps = [],
        ?string $firstUsable = null,
        ?string $lastUsable = null,
        int $ipVersion = 4,
    ): array {
        $resolvedMode = self::resolveNetworkMode($networkMode);

        $context = new PoolValidationContext(
            networkMode: $resolvedMode,
            cidr: $cidr,
            gateway: $gateway,
            excludedIps: $excludedIps,
            firstUsable: $firstUsable,
            lastUsable: $lastUsable,
            ipVersion: $ipVersion,
        );

        /** @var list<PoolValidationRuleInterface> $rules */
        $rules = [
            new IpVersionAndMaxExcludedRule,
            new PoolCidrAndPrefixRule,
            new PoolUsableRangeAndGatewayRule,
        ];

        foreach ($rules as $rule) {
            $rule->validate($context);
            if ($context->stopped) {
                return $context->errors();
            }
        }

        return $context->errors();
    }

    private static function resolveNetworkMode(NetworkMode|string $networkMode): NetworkMode
    {
        if ($networkMode instanceof NetworkMode) {
            return $networkMode;
        }

        $resolved = NetworkMode::tryFrom($networkMode);
        if ($resolved === null) {
            throw new InvalidArgumentException("Unsupported network mode: {$networkMode}");
        }

        return $resolved;
    }
}
