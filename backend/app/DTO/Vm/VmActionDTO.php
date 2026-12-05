<?php

declare(strict_types=1);

namespace App\DTO\Vm;

use App\Support\Cast;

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
        public ?string $password = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $sshKeyIds = [];
        if (array_key_exists('ssh_key_ids', $data) && is_array($data['ssh_key_ids'])) {
            $sshKeyIds = array_values(array_unique(array_map(
                static fn (mixed $value): int => Cast::int($value),
                $data['ssh_key_ids'],
            )));
        }

        $rawPasswordMode = $data['password_mode'] ?? null;
        $passwordMode = is_string($rawPasswordMode) && $rawPasswordMode !== ''
            ? $rawPasswordMode
            : null;

        $rawPassword = $data['password'] ?? null;
        $password = is_string($rawPassword) && $rawPassword !== ''
            ? $rawPassword
            : null;

        return new self(
            action: Cast::string($data['action'] ?? ''),
            force: Cast::bool($data['force'] ?? false),
            osImage: Cast::stringOrNull($data['os_image'] ?? null),
            cloudInit: Cast::arrayOrNull($data['cloud_init'] ?? null),
            sshKeyIds: $sshKeyIds,
            passwordMode: $passwordMode,
            password: $password,
        );
    }
}
