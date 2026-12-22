<?php

declare(strict_types=1);

namespace App\DTO\TwoFactor;

use App\Support\Cast;
use SensitiveParameter;

final readonly class RegenerateRecoveryCodesDTO
{
    public function __construct(
        #[SensitiveParameter]
        public string $currentPassword,
        #[SensitiveParameter]
        public ?string $code = null,
        #[SensitiveParameter]
        public ?string $recoveryCode = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            currentPassword: Cast::string($data['current_password'] ?? ''),
            code: Cast::stringOrNull($data['code'] ?? null),
            recoveryCode: Cast::stringOrNull($data['recovery_code'] ?? null),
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
            'currentPassword' => '[REDACTED]',
            'code' => '[REDACTED]',
            'recoveryCode' => '[REDACTED]',
        ];
    }
}
