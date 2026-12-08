<?php

declare(strict_types=1);

namespace App\ValueObjects\Network;

/**
 * Immutable result of IP pool preflight readiness checks.
 */
final readonly class PoolPreflightResult
{
    /**
     * @param  list<array{name: string, ok: bool, hint: string, advisory: bool}>  $checks
     */
    public function __construct(
        public bool $ok,
        public array $checks,
    ) {}

    /**
     * @return array{ok: bool, checks: list<array{name: string, ok: bool, hint: string, advisory: bool}>}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'checks' => $this->checks,
        ];
    }
}
