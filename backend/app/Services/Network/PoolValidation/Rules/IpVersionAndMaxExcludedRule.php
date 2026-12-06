<?php

declare(strict_types=1);

namespace App\Services\Network\PoolValidation\Rules;

use App\Services\Network\PoolValidation\PoolValidationContext;
use App\Services\Network\PoolValidation\PoolValidationRuleInterface;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use Override;

/**
 * Validates IP version, max excluded IP count, and pre-CIDR IPv4 link-local/excluded constraints.
 */
final readonly class IpVersionAndMaxExcludedRule implements PoolValidationRuleInterface
{
    private const string LINK_LOCAL_ERROR = 'Link-local addresses (169.254.0.0/16) cannot be used as pool CIDR, gateway, or excluded IPs.';

    #[Override]
    public function validate(PoolValidationContext $context): void
    {
        if ($context->ipVersion !== 4 && $context->ipVersion !== 6) {
            $context->addError(
                'ip_version',
                $context->translate('messages.ip.unsupported_ip_version', 'IP version must be 4 or 6.'),
            );
            $context->stop();

            return;
        }

        $maxExcluded = $context->maxExcludedIps();
        if (count($context->excludedIps) > $maxExcluded) {
            $context->addError(
                'excluded_ips',
                $context->translate(
                    'messages.ip.max_excluded_ips_exceeded',
                    "Excluded IPs cannot exceed {$maxExcluded} entries.",
                    ['max' => (string) $maxExcluded],
                ),
            );
        }

        if ($context->ipVersion === 4) {
            $this->validateIpv4LinkLocalGateway($context);
            $this->validateIpv4ExcludedIps($context);
        }
    }

    private function validateIpv4LinkLocalGateway(PoolValidationContext $context): void
    {
        if ($context->gateway === null) {
            return;
        }

        $trimmed = trim($context->gateway);
        if ($trimmed === '') {
            return;
        }

        try {
            $addr = IpAddress::fromString($trimmed);
        } catch (InvalidIpAddressException) {
            return;
        }

        if ($addr->family() === 4 && $addr->isLinkLocal()) {
            $context->addError('gateway', self::LINK_LOCAL_ERROR);
        }
    }

    private function validateIpv4ExcludedIps(PoolValidationContext $context): void
    {
        foreach ($context->excludedIps as $entry) {
            if (! $this->validateSingleIpv4ExcludedIp($context, $entry)) {
                return;
            }
        }
    }

    private function validateSingleIpv4ExcludedIp(PoolValidationContext $context, mixed $entry): bool
    {
        if (! is_string($entry) || trim($entry) === '') {
            $context->addError('excluded_ips', 'Each excluded IP must be a valid IPv4 address.');

            return false;
        }

        try {
            $addr = IpAddress::fromString($entry);
        } catch (InvalidIpAddressException) {
            $context->addError('excluded_ips', 'Each excluded IP must be a valid IPv4 address.');

            return false;
        }

        if ($addr->family() !== 4) {
            $context->addError('excluded_ips', 'Excluded IPs must match the pool family (IPv4).');

            return false;
        }

        if ($addr->isLinkLocal()) {
            $context->addError('excluded_ips', self::LINK_LOCAL_ERROR);

            return false;
        }

        return true;
    }
}
