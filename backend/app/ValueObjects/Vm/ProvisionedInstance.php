<?php

declare(strict_types=1);

namespace App\ValueObjects\Vm;

use App\Models\VirtualMachine;
use LogicException;
use SensitiveParameter;

/**
 * Immutable result of provisioning an instance, carrying the persisted model
 * and any ephemeral generated password without exposing secrets in dumps or JSON.
 */
final readonly class ProvisionedInstance
{
    public function __construct(
        public VirtualMachine $instance,
        #[SensitiveParameter]
        public ?string $generatedPassword = null,
    ) {}

    /**
     * Redact the generated password from var_dump / debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'instance_id' => $this->instance->id,
            'instance_name' => $this->instance->name,
            'generatedPassword' => $this->generatedPassword !== null ? '[REDACTED]' : null,
        ];
    }

    /**
     * Prevent accidental serialization of plaintext generated passwords.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('ProvisionedInstance contains sensitive access material and cannot be serialized.');
    }
}
