<?php

declare(strict_types=1);

namespace App\Services\TwoFactor;

use App\Enums\TwoFactor\TwoFactorMethod;
use App\Services\TwoFactor\Contracts\TwoFactorMethodDriverInterface;
use InvalidArgumentException;

/**
 * Registry resolving two-factor method enums to their concrete driver implementations.
 */
final class TwoFactorMethodRegistry
{
    /**
     * @var array<string, TwoFactorMethodDriverInterface>
     */
    private array $drivers = [];

    /**
     * @param  iterable<TwoFactorMethodDriverInterface>  $drivers
     */
    public function __construct(iterable $drivers = [])
    {
        foreach ($drivers as $driver) {
            $this->register($driver);
        }
    }

    public function register(TwoFactorMethodDriverInterface $driver): void
    {
        $this->drivers[$driver->method()->value] = $driver;
    }

    public function for(TwoFactorMethod $method): TwoFactorMethodDriverInterface
    {
        if (! isset($this->drivers[$method->value])) {
            throw new InvalidArgumentException(sprintf('No 2FA driver registered for method [%s].', $method->value));
        }

        return $this->drivers[$method->value];
    }

    /**
     * @return list<TwoFactorMethodDriverInterface>
     */
    public function all(): array
    {
        return array_values($this->drivers);
    }
}
