<?php

declare(strict_types=1);

namespace App\DTO\TwoFactor;

use App\Support\Cast;
use SensitiveParameter;

final readonly class ConfirmTwoFactorSetupDTO
{
    public function __construct(
        #[SensitiveParameter]
        public string $code,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            code: Cast::string($data['code'] ?? ''),
        );
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'code' => '[REDACTED]',
        ];
    }
}
