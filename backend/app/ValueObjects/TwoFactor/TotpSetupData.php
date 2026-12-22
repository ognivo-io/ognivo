<?php

declare(strict_types=1);

namespace App\ValueObjects\TwoFactor;

use SensitiveParameter;

/**
 * Immutable holder for newly generated TOTP setup material.
 *
 * Intentionally does NOT implement JsonSerializable and masks secret fields in __debugInfo().
 */
final readonly class TotpSetupData
{
    public function __construct(
        #[SensitiveParameter]
        public string $secret,
        #[SensitiveParameter]
        public string $manualKey,
        #[SensitiveParameter]
        public string $otpauthUri,
        #[SensitiveParameter]
        public string $qrSvgDataUri,
    ) {}

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'secret' => '[REDACTED]',
            'manualKey' => '[REDACTED]',
            'otpauthUri' => '[REDACTED]',
            'qrSvgDataUri' => '[REDACTED]',
        ];
    }
}
