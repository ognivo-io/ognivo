<?php

declare(strict_types=1);

namespace App\DTO\Vm;

use App\Enums\Vm\InstanceType;
use App\Support\Cast;
use SensitiveParameter;

/**
 * Immutable Data Transfer Object for provisioning a virtual machine or container.
 */
final readonly class CreateVmDTO
{
    /**
     * @param  array<string, mixed>|null  $cloudInit
     * @param  list<int>|null  $ipFamilies
     * @param  list<int>  $sshKeyIds
     */
    public function __construct(
        public string $name,
        public ?int $cpuCores = null,
        public ?int $ramMb = null,
        public ?int $diskGb = null,
        public string $osImage = '',
        public ?InstanceType $instanceType = null,
        public ?int $hostId = null,
        public ?array $cloudInit = null,
        public ?int $vpsPlanId = null,
        public ?array $ipFamilies = null,
        public array $sshKeyIds = [],
        public string $passwordMode = 'generate',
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
            'name' => $this->name,
            'cpuCores' => $this->cpuCores,
            'ramMb' => $this->ramMb,
            'diskGb' => $this->diskGb,
            'osImage' => $this->osImage,
            'instanceType' => $this->instanceType?->value,
            'hostId' => $this->hostId,
            'cloudInit' => $this->cloudInit !== null ? '[PRESENT]' : null,
            'vpsPlanId' => $this->vpsPlanId,
            'ipFamilies' => $this->ipFamilies,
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
        /** @var array<string, mixed>|null $cloudInit */
        $cloudInit = isset($data['cloud_init']) && is_array($data['cloud_init']) ? $data['cloud_init'] : null;

        $instanceType = isset($data['instance_type']) && is_string($data['instance_type']) && $data['instance_type'] !== ''
            ? InstanceType::tryFrom($data['instance_type'])
            : null;

        $ipFamilies = null;
        if (array_key_exists('ip_families', $data) && $data['ip_families'] !== null) {
            $ipFamilies = is_array($data['ip_families'])
                ? array_values(array_map(
                    static fn (mixed $value): int => Cast::int($value),
                    $data['ip_families'],
                ))
                : [];
        }

        $sshKeyIds = [];
        if (array_key_exists('ssh_key_ids', $data) && is_array($data['ssh_key_ids'])) {
            $sshKeyIds = array_values(array_unique(array_map(
                static fn (mixed $value): int => Cast::int($value),
                $data['ssh_key_ids'],
            )));
        }

        $passwordMode = isset($data['password_mode']) && is_string($data['password_mode']) && $data['password_mode'] !== ''
            ? $data['password_mode']
            : 'generate';

        $password = isset($data['password']) && is_string($data['password']) && $data['password'] !== ''
            ? $data['password']
            : null;

        return new self(
            name: Cast::string($data['name'] ?? ''),
            cpuCores: Cast::intOrNull($data['cpu_cores'] ?? null),
            ramMb: Cast::intOrNull($data['ram_mb'] ?? null),
            diskGb: Cast::intOrNull($data['disk_gb'] ?? null),
            osImage: Cast::string($data['os_image'] ?? ''),
            instanceType: $instanceType,
            hostId: Cast::intOrNull($data['host_id'] ?? null),
            cloudInit: $cloudInit,
            vpsPlanId: Cast::intOrNull($data['vps_plan_id'] ?? null),
            ipFamilies: $ipFamilies,
            sshKeyIds: $sshKeyIds,
            passwordMode: $passwordMode,
            password: $password,
        );
    }
}
