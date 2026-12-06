<?php

declare(strict_types=1);

namespace App\Pipelines\Instances\Provisioning;

use App\Exceptions\Ipv6OnlyNotSupportedException;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * Validates and normalizes requested IP families ([4] or [4, 6]).
 */
final readonly class ValidateIpFamiliesStage
{
    /**
     * @param  Closure(ProvisioningContext): mixed  $next
     *
     * @throws ValidationException
     * @throws Ipv6OnlyNotSupportedException
     */
    public function handle(ProvisioningContext $context, Closure $next): mixed
    {
        $raw = $context->dto->ipFamilies;
        if ($raw === null) {
            return $next($context->withIpFamilies([4]));
        }

        if ($raw === []) {
            throw ValidationException::withMessages([
                'ip_families' => ['The ip_families field must be a non-empty list containing 4 or [4, 6].'],
            ]);
        }

        $families = $this->normalizeFamilies($raw);

        if ($families === [6]) {
            throw new Ipv6OnlyNotSupportedException;
        }

        return $next($context->withIpFamilies($families));
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return list<int>
     */
    private function normalizeFamilies(array $raw): array
    {
        $families = [];

        foreach ($raw as $family) {
            if (! is_int($family) || ! in_array($family, [4, 6], true)) {
                throw ValidationException::withMessages([
                    'ip_families' => ['The ip_families field only supports IP versions 4 and 6.'],
                ]);
            }

            if (in_array($family, $families, true)) {
                throw ValidationException::withMessages([
                    'ip_families' => ['Duplicate IP families are not allowed in ip_families.'],
                ]);
            }

            $families[] = $family;
        }

        sort($families);

        return $families;
    }
}
