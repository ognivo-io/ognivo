<?php

declare(strict_types=1);

namespace App\DTO\TwoFactor;

use SensitiveParameter;

/**
 * Input DTO for completing a pending login 2FA challenge.
 */
final readonly class CompleteTwoFactorLoginDTO
{
    public function __construct(
        public string $challengeId,
        #[SensitiveParameter]
        public ?string $code = null,
        #[SensitiveParameter]
        public ?string $recoveryCode = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(string $challengeId, array $data): self
    {
        $code = isset($data['code']) && is_string($data['code']) ? $data['code'] : null;
        $recoveryCode = isset($data['recovery_code']) && is_string($data['recovery_code']) ? $data['recovery_code'] : null;

        return new self(
            challengeId: $challengeId,
            code: $code,
            recoveryCode: $recoveryCode,
        );
    }

    public function toAssertion(): TwoFactorAssertionDTO
    {
        return new TwoFactorAssertionDTO(
            code: $this->code,
            recoveryCode: $this->recoveryCode,
        );
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'challengeId' => '[REDACTED]',
            'code' => '[REDACTED]',
            'recoveryCode' => '[REDACTED]',
        ];
    }
}
