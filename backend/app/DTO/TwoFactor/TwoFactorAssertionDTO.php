<?php

declare(strict_types=1);

namespace App\DTO\TwoFactor;

use SensitiveParameter;

/**
 * Method-agnostic second-factor assertion payload.
 *
 * Extensible for future WebAuthn/passkey assertions without redesigning verification actions.
 */
final readonly class TwoFactorAssertionDTO
{
    public function __construct(
        #[SensitiveParameter]
        public ?string $code = null,
        #[SensitiveParameter]
        public ?string $recoveryCode = null,
    ) {}

    public function usesRecoveryCode(): bool
    {
        return $this->recoveryCode !== null && trim($this->recoveryCode) !== '';
    }

    /**
     * @return array<string, string|bool>
     */
    public function __debugInfo(): array
    {
        return [
            'hasCode' => $this->code !== null && trim($this->code) !== '',
            'hasRecoveryCode' => $this->usesRecoveryCode(),
            'code' => '[REDACTED]',
            'recoveryCode' => '[REDACTED]',
        ];
    }
}
