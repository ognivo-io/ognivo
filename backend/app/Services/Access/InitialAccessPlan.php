<?php

declare(strict_types=1);

namespace App\Services\Access;

use LogicException;

/**
 * Immutable plan of initial guest access credentials, keys, and derived SSH policy.
 */
final readonly class InitialAccessPlan
{
    /**
     * @param  list<int>  $sshKeyIds
     * @param  list<string>  $sshPublicKeys
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $passwordMode,
        public ?string $generatedPassword,
        public ?string $hashedPassword,
        public array $sshKeyIds,
        public array $sshPublicKeys,
        public string $accessMethod,
        public ?string $defaultUser,
        public array $warnings,
        public bool $guestPasswordSet,
        public bool $sshPasswordAuth,
    ) {}

    /**
     * Redact sensitive password material from var_dump / debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'passwordMode' => $this->passwordMode,
            'generatedPassword' => $this->generatedPassword !== null ? '[REDACTED]' : null,
            'hashedPassword' => $this->hashedPassword !== null ? '[REDACTED]' : null,
            'sshKeyIds' => $this->sshKeyIds,
            'sshPublicKeysCount' => count($this->sshPublicKeys),
            'accessMethod' => $this->accessMethod,
            'defaultUser' => $this->defaultUser,
            'warnings' => $this->warnings,
            'guestPasswordSet' => $this->guestPasswordSet,
            'sshPasswordAuth' => $this->sshPasswordAuth,
        ];
    }

    /**
     * Prevent accidental serialization of plaintext or hashed passwords.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('InitialAccessPlan contains sensitive access material and cannot be serialized.');
    }

    /**
     * Prevent unserialization of InitialAccessPlan.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('InitialAccessPlan cannot be unserialized.');
    }
}
