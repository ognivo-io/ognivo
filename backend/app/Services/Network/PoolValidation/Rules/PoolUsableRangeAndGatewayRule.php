<?php

declare(strict_types=1);

namespace App\Services\Network\PoolValidation\Rules;

use App\Services\Network\PoolValidation\PoolValidationContext;
use App\Services\Network\PoolValidation\PoolValidationRuleInterface;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use Override;

/**
 * Validates usable range bounds, gateway requirements, and IPv6 excluded IP membership.
 */
final readonly class PoolUsableRangeAndGatewayRule implements PoolValidationRuleInterface
{
    #[Override]
    public function validate(PoolValidationContext $context): void
    {
        $parsedCidr = $context->parsedCidr;
        if ($parsedCidr === null) {
            return;
        }

        $usableRange = $parsedCidr->defaultUsableRange();
        $expectedFamily = $context->ipVersion === 6 ? 6 : 4;

        $this->validateUsableRange(
            $context,
            $usableRange['first'],
            $usableRange['last'],
            $expectedFamily,
        );

        if ($expectedFamily === 4) {
            $this->validateIpv4Gateway($context, $parsedCidr);

            return;
        }

        $this->validateIpv6Gateway($context, $parsedCidr);
        $this->validateIpv6ExcludedIps($context, $parsedCidr);
    }

    /**
     * @param  4|6  $expectedFamily
     */
    private function validateUsableRange(
        PoolValidationContext $context,
        IpAddress $minAllowed,
        IpAddress $maxAllowed,
        int $expectedFamily,
    ): void {
        /** @var array{first_usable: IpAddress|null, last_usable: IpAddress|null} $resolved */
        $resolved = [
            'first_usable' => null,
            'last_usable' => null,
        ];

        $familyLabel = $expectedFamily === 4 ? 'IPv4' : 'IPv6';
        $specs = [
            'first_usable' => ['value' => $context->firstUsable, 'label' => 'First usable IP'],
            'last_usable' => ['value' => $context->lastUsable, 'label' => 'Last usable IP'],
        ];

        foreach ($specs as $field => $spec) {
            $resolved[$field] = $this->validateSingleUsableBound(
                $context,
                $field,
                $spec['value'],
                $spec['label'],
                $familyLabel,
                $expectedFamily,
                $minAllowed,
                $maxAllowed,
            );
        }

        if (
            $resolved['first_usable'] !== null
            && $resolved['last_usable'] !== null
            && $resolved['first_usable']->compare($resolved['last_usable']) > 0
        ) {
            $context->addError('first_usable', 'First usable IP cannot be greater than last usable IP.');
        }
    }

    /**
     * @param  4|6  $expectedFamily
     */
    private function validateSingleUsableBound(
        PoolValidationContext $context,
        string $field,
        ?string $rawValue,
        string $label,
        string $familyLabel,
        int $expectedFamily,
        IpAddress $minAllowed,
        IpAddress $maxAllowed,
    ): ?IpAddress {
        $trimmed = $rawValue !== null ? trim($rawValue) : '';
        if ($trimmed === '') {
            return null;
        }

        try {
            $addr = IpAddress::fromString($trimmed);
        } catch (InvalidIpAddressException) {
            $context->addError($field, "{$label} must be a valid {$familyLabel} address.");

            return null;
        }

        if ($addr->family() !== $expectedFamily) {
            $context->addError($field, "{$label} must be a valid {$familyLabel} address.");

            return null;
        }

        if ($expectedFamily === 6 && $context->isForbiddenIpv6Address($addr)) {
            $context->addError(
                $field,
                $context->translate(
                    'messages.ip.forbidden_ipv6_range',
                    'Reserved or special-purpose IPv6 addresses (unspecified, loopback, multicast, link-local, or IPv4-mapped) cannot be used here.',
                ),
            );

            return null;
        }

        if ($addr->compare($minAllowed) < 0 || $addr->compare($maxAllowed) > 0) {
            $context->addError($field, "{$label} is outside the CIDR subnet.");
        }

        return $addr;
    }

    private function validateIpv4Gateway(PoolValidationContext $context, Cidr $poolCidr): void
    {
        $trimmedGateway = $context->gateway !== null ? trim($context->gateway) : '';
        $hasGateway = $trimmedGateway !== '';

        if ($context->networkMode->isLayer2() && ! $hasGateway) {
            $context->addError('gateway', 'Gateway is required for bridged and macvlan pool modes.');

            return;
        }

        if ($context->networkMode->isManual() && $poolCidr->prefix() <= 30 && ! $hasGateway) {
            $context->addError('gateway', 'Gateway is required for subnets /16 to /30.');

            return;
        }

        if ($hasGateway) {
            $this->validateIpv4GatewayFormatAndRange($context, $trimmedGateway, $poolCidr);
        }
    }

    private function validateIpv4GatewayFormatAndRange(
        PoolValidationContext $context,
        string $gateway,
        Cidr $poolCidr,
    ): void {
        try {
            $addr = IpAddress::fromString($gateway);
        } catch (InvalidIpAddressException) {
            $context->addError('gateway', 'Gateway must be a valid IPv4 address.');

            return;
        }

        if ($addr->family() !== 4) {
            $context->addError('gateway', 'Gateway must be a valid IPv4 address.');

            return;
        }

        if ($addr->isLinkLocal()) {
            return;
        }

        if (! $poolCidr->contains($addr)) {
            $context->addError('gateway', 'Gateway IP is outside the CIDR subnet.');

            return;
        }

        if ($poolCidr->prefix() <= 30 && ($addr->equals($poolCidr->network()) || $addr->equals($poolCidr->last()))) {
            $context->addError('gateway', 'Gateway IP cannot be the network or broadcast address.');
        }
    }

    private function validateIpv6Gateway(PoolValidationContext $context, Cidr $poolCidr): void
    {
        $trimmedGateway = $context->gateway !== null ? trim($context->gateway) : '';
        $hasGateway = $trimmedGateway !== '';

        if ($context->networkMode->isLayer2() && ! $hasGateway) {
            $context->addError('gateway', 'Gateway is required for bridged and macvlan pool modes.');

            return;
        }

        if (! $hasGateway) {
            return;
        }

        try {
            $addr = IpAddress::fromString($trimmedGateway);
        } catch (InvalidIpAddressException) {
            $context->addError('gateway', 'Gateway must be a valid IPv6 address.');

            return;
        }

        if ($addr->family() !== 6) {
            $context->addError('gateway', 'Gateway must be a valid IPv6 address.');

            return;
        }

        if ($context->networkMode->allowsIpv6LinkLocalGateway() && $addr->isLinkLocal()) {
            return;
        }

        if ($context->isForbiddenIpv6Address($addr)) {
            $context->addError(
                'gateway',
                $context->translate(
                    'messages.ip.forbidden_ipv6_range',
                    'Reserved or special-purpose IPv6 addresses (unspecified, loopback, multicast, link-local, or IPv4-mapped) cannot be used here.',
                ),
            );

            return;
        }

        if (! $poolCidr->contains($addr)) {
            $context->addError('gateway', 'Gateway IP is outside the CIDR subnet.');

            return;
        }

        if ($poolCidr->prefix() < 127 && $addr->equals($poolCidr->network())) {
            $context->addError('gateway', 'Gateway IP cannot be the network address.');
        }
    }

    private function validateIpv6ExcludedIps(PoolValidationContext $context, Cidr $poolCidr): void
    {
        foreach ($context->excludedIps as $entry) {
            if (! $this->validateSingleIpv6ExcludedIp($context, $poolCidr, $entry)) {
                return;
            }
        }
    }

    private function validateSingleIpv6ExcludedIp(
        PoolValidationContext $context,
        Cidr $poolCidr,
        mixed $entry,
    ): bool {
        if (! is_string($entry) || trim($entry) === '') {
            $context->addError('excluded_ips', 'Each excluded IP must be a valid IPv6 address.');

            return false;
        }

        try {
            $addr = IpAddress::fromString($entry);
        } catch (InvalidIpAddressException) {
            $context->addError('excluded_ips', 'Each excluded IP must be a valid IPv6 address.');

            return false;
        }

        if ($addr->family() !== 6) {
            $context->addError('excluded_ips', 'Excluded IPs must match the pool family (IPv6).');

            return false;
        }

        if ($context->isForbiddenIpv6Address($addr)) {
            $context->addError(
                'excluded_ips',
                $context->translate(
                    'messages.ip.forbidden_ipv6_range',
                    'Reserved or special-purpose IPv6 addresses (unspecified, loopback, multicast, link-local, or IPv4-mapped) cannot be used here.',
                ),
            );

            return false;
        }

        if (! $poolCidr->contains($addr)) {
            $context->addError('excluded_ips', "Excluded IP {$addr->toString()} is outside the CIDR subnet.");

            return false;
        }

        return true;
    }
}
