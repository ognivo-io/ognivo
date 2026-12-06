<?php

declare(strict_types=1);

namespace App\Services\Network\PoolValidation;

use App\Enums\Network\NetworkMode;
use App\Support\Cast;
use App\Support\Network\Cidr;
use App\Support\Network\IpAddress;

/**
 * Shared validation context passed through IP pool configuration rules.
 */
final class PoolValidationContext
{
    public ?Cidr $parsedCidr = null;

    public bool $stopped = false;

    /**
     * @var array<string, list<string>>
     */
    private array $errors = [];

    /**
     * @param  array<array-key, mixed>  $excludedIps
     */
    public function __construct(
        public readonly NetworkMode $networkMode,
        public readonly string $cidr,
        public readonly ?string $gateway,
        public readonly array $excludedIps,
        public readonly ?string $firstUsable,
        public readonly ?string $lastUsable,
        public readonly int $ipVersion,
    ) {}

    public function addError(string $field, string $message): void
    {
        $this->errors[$field] ??= [];
        $this->errors[$field][] = $message;
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @param  array<string, string>  $replace
     */
    public function translate(string $key, string $fallback, array $replace = []): string
    {
        if (function_exists('app') && app()->bound('translator')) {
            $translated = __($key, $replace);
            if (is_string($translated) && $translated !== $key) {
                return $translated;
            }
        }

        return $fallback;
    }

    public function maxExcludedIps(): int
    {
        if (function_exists('app') && app()->bound('config')) {
            return max(1, Cast::int(config('network.max_excluded_ips', 1024), 1024));
        }

        return 1024;
    }

    public function isForbiddenIpv6Address(IpAddress $addr): bool
    {
        return $addr->isUnspecified()
            || $addr->isLoopback()
            || $addr->isMulticast()
            || $addr->isLinkLocal()
            || $addr->isIpv4Mapped();
    }
}
