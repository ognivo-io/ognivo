<?php

declare(strict_types=1);

namespace App\DTO\Vm;

use App\Support\Cast;
use App\Support\Vm\VmAccessInput;
use SensitiveParameter;

/**
 * Immutable DTO for resetting a virtual machine's guest OS password.
 */
final readonly class ResetVmPasswordDTO
{
    public function __construct(
        public string $passwordMode = 'generate',
        #[SensitiveParameter]
        public ?string $password = null,
    ) {}

    /**
     * Redact sensitive password material from debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'passwordMode' => $this->passwordMode,
            'password' => $this->password !== null ? '[REDACTED]' : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            passwordMode: Cast::string($data['password_mode'] ?? 'generate', 'generate'),
            password: VmAccessInput::nonEmptyString($data, 'password'),
        );
    }
}
