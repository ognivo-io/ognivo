<?php

declare(strict_types=1);

namespace App\ValueObjects\TwoFactor;

use SensitiveParameter;

/**
 * Immutable holder for a freshly generated batch of plaintext recovery codes.
 *
 * Intentionally does NOT implement JsonSerializable and masks codes in __debugInfo().
 */
final readonly class RecoveryCodesBatch
{
    /**
     * @param  list<string>  $codes
     */
    public function __construct(
        #[SensitiveParameter]
        public array $codes,
    ) {}

    public function count(): int
    {
        return count($this->codes);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'codes' => sprintf('[REDACTED:%d]', count($this->codes)),
        ];
    }
}
