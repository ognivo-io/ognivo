<?php

declare(strict_types=1);

namespace App\DTO\Vm;

use App\Support\Cast;
use App\Support\Vm\VmAccessInput;
use SensitiveParameter;

/**
 * Immutable Data Transfer Object for virtual machine lifecycle actions.
 */
final readonly class VmActionDTO
{
    /**
     * @param  array<string, mixed>|null  $cloudInit
     * @param  list<int>  $sshKeyIds
     */
    public function __construct(
        public string $action,
        public bool $force = false,
        public ?string $osImage = null,
        public ?array $cloudInit = null,
        public array $sshKeyIds = [],
        public ?string $passwordMode = null,
        #[SensitiveParameter]
        public ?string $password = null,
    ) {}

    /**
     * Redact sensitive password material from var_dump / debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'action' => $this->action,
            'force' => $this->force,
            'osImage' => $this->osImage,
            'cloudInit' => $this->cloudInit !== null ? '[PRESENT]' : null,
            'sshKeyIds' => $this->sshKeyIds,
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
            action: Cast::string($data['action'] ?? ''),
            force: Cast::bool($data['force'] ?? false),
            osImage: Cast::stringOrNull($data['os_image'] ?? null),
            cloudInit: Cast::arrayOrNull($data['cloud_init'] ?? null),
            sshKeyIds: VmAccessInput::parseSshKeyIds($data),
            passwordMode: VmAccessInput::nonEmptyString($data, 'password_mode'),
            password: VmAccessInput::nonEmptyString($data, 'password'),
        );
    }
}
