<?php

declare(strict_types=1);

namespace App\Services\Network\PoolValidation\Rules;

use App\Services\Network\PoolValidation\PoolValidationContext;
use App\Services\Network\PoolValidation\PoolValidationRuleInterface;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\NetworkConstants;
use Override;

/**
 * Validates pool CIDR format, address family, reserved ranges, and prefix bounds.
 */
final readonly class PoolCidrAndPrefixRule implements PoolValidationRuleInterface
{
    private const string LINK_LOCAL_ERROR = 'Link-local addresses (169.254.0.0/16) cannot be used as pool CIDR, gateway, or excluded IPs.';

    /**
     * Reserved IPv6 CIDRs disallowed as pool subnets or pool addresses (except link-local L2/manual gateways).
     *
     * @var list<string>
     */
    private const array FORBIDDEN_IPV6_CIDRS = [
        '::/128',
        '::1/128',
        'ff00::/8',
        'fe80::/10',
        '::ffff:0:0/96',
    ];

    #[Override]
    public function validate(PoolValidationContext $context): void
    {
        if ($context->ipVersion === 4) {
            $this->validateIpv4Cidr($context);

            return;
        }

        $this->validateIpv6Cidr($context);
    }

    private function validateIpv4Cidr(PoolValidationContext $context): void
    {
        try {
            $parsedCidr = Cidr::fromString($context->cidr);
        } catch (InvalidCidrException) {
            $context->addError('cidr', 'CIDR must be in format IPv4/prefix (e.g. 192.168.1.0/24).');
            $context->stop();

            return;
        }

        if ($parsedCidr->family() !== 4) {
            $context->addError('cidr', 'CIDR must be in format IPv4/prefix (e.g. 192.168.1.0/24).');
            $context->stop();

            return;
        }

        if ($parsedCidr->overlaps(Cidr::fromString(NetworkConstants::LINK_LOCAL_CIDR))) {
            $context->addError('cidr', self::LINK_LOCAL_ERROR);
        }

        $prefix = $parsedCidr->prefix();
        if ($prefix < 16 || $prefix > 32) {
            $context->addError('cidr', 'CIDR prefix length must be between 16 and 32.');
            $context->stop();

            return;
        }

        if ($context->networkMode->isLayer2() && $prefix > 30) {
            $context->addError('cidr', 'Bridged and macvlan modes only support /16 to /30 subnets.');
        }

        $context->parsedCidr = $parsedCidr;
    }

    private function validateIpv6Cidr(PoolValidationContext $context): void
    {
        try {
            $parsedCidr = Cidr::fromString($context->cidr);
        } catch (InvalidCidrException) {
            $context->addError(
                'cidr',
                $context->translate(
                    'messages.ip.invalid_ipv6_cidr',
                    'CIDR must be in format IPv6/prefix (e.g. 2001:db8::/64).',
                ),
            );
            $context->stop();

            return;
        }

        if ($parsedCidr->family() !== 6) {
            $context->addError(
                'cidr',
                $context->translate(
                    'messages.ip.invalid_ipv6_cidr',
                    'CIDR must be in format IPv6/prefix (e.g. 2001:db8::/64).',
                ),
            );
            $context->stop();

            return;
        }

        if ($this->overlapsForbiddenIpv6Cidr($parsedCidr)) {
            $context->addError(
                'cidr',
                $context->translate(
                    'messages.ip.forbidden_ipv6_range',
                    'Reserved or special-purpose IPv6 addresses (unspecified, loopback, multicast, link-local, or IPv4-mapped) cannot be used here.',
                ),
            );
        }

        $prefix = $parsedCidr->prefix();
        if ($prefix < 48 || $prefix > 128) {
            $context->addError(
                'cidr',
                $context->translate(
                    'messages.ip.invalid_ipv6_prefix',
                    'IPv6 CIDR prefix length must be between 48 and 128.',
                ),
            );
            $context->stop();

            return;
        }

        if ($context->networkMode->isLayer2() && $prefix > 126) {
            $context->addError(
                'cidr',
                $context->translate(
                    'messages.ip.bridged_macvlan_ipv6_prefix',
                    'Bridged and macvlan modes only support /48 to /126 IPv6 subnets.',
                ),
            );
        }

        $context->parsedCidr = $parsedCidr;
    }

    private function overlapsForbiddenIpv6Cidr(Cidr $cidr): bool
    {
        foreach (self::FORBIDDEN_IPV6_CIDRS as $forbidden) {
            if ($cidr->overlaps(Cidr::fromString($forbidden))) {
                return true;
            }
        }

        return false;
    }
}
