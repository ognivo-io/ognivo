<?php

declare(strict_types=1);

namespace App\DTO\TwoFactor;

use App\Support\Cast;
use SensitiveParameter;

final readonly class StartTotpSetupDTO
{
    public function __construct(
        #[SensitiveParameter]
        public string $currentPassword,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            currentPassword: Cast::string($data['current_password'] ?? ''),
        );
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'currentPassword' => '[REDACTED]',
        ];
    }
}
