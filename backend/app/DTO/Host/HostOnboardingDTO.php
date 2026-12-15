<?php

declare(strict_types=1);

namespace App\DTO\Host;

use App\Support\Cast;
use App\ValueObjects\Image\ImageSelection;
use SensitiveParameter;

/**
 * Immutable DTO for onboarding a host node via trust token, certificate pinning, or direct creation.
 */
final readonly class HostOnboardingDTO
{
    /**
     * @param  array<string, mixed>|null  $settings
     */
    public function __construct(
        public string $name,
        public ?string $address = null,
        #[SensitiveParameter]
        public ?string $token = null,
        public ?string $expectedFingerprint = null,
        public string $driver = 'incus',
        public ?string $region = null,
        public bool $isActive = true,
        public bool $autoAttachImages = true,
        public ?int $totalCpuCores = null,
        public ?int $totalRamMb = null,
        public ?int $totalStorageGb = null,
        public float $cpuOvercommit = 1.0,
        public float $ramOvercommit = 1.0,
        public float $diskOvercommit = 1.0,
        public ?array $settings = null,
        public ?ImageSelection $images = null,
        public ?CreateHostDTO $directCreateDto = null,
    ) {}

    /**
     * Redact sensitive trust token from debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'name' => $this->name,
            'address' => $this->address,
            'token' => $this->token !== null ? '[REDACTED]' : null,
            'expectedFingerprint' => $this->expectedFingerprint,
            'driver' => $this->driver,
            'region' => $this->region,
            'isActive' => $this->isActive,
            'autoAttachImages' => $this->autoAttachImages,
            'totalCpuCores' => $this->totalCpuCores,
            'totalRamMb' => $this->totalRamMb,
            'totalStorageGb' => $this->totalStorageGb,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, ?CreateHostDTO $directCreateDto = null): self
    {
        $rawAddress = $data['endpoint_url'] ?? $data['address'] ?? null;
        $rawToken = $data['token'] ?? null;
        $rawFingerprint = $data['expected_fingerprint'] ?? null;
        $rawDriver = $data['driver'] ?? null;
        $rawRegion = $data['region'] ?? null;
        $images = Cast::arrayOrNull($data['images'] ?? null);

        return new self(
            name: Cast::string($data['name'] ?? ''),
            address: is_string($rawAddress) ? $rawAddress : null,
            token: is_string($rawToken) ? trim($rawToken) : null,
            expectedFingerprint: is_string($rawFingerprint) ? trim($rawFingerprint) : null,
            driver: is_string($rawDriver) && $rawDriver !== '' ? $rawDriver : 'incus',
            region: is_string($rawRegion) ? $rawRegion : null,
            isActive: (bool) ($data['is_active'] ?? true),
            autoAttachImages: (bool) ($data['auto_attach_images'] ?? true),
            totalCpuCores: isset($data['total_cpu_cores']) && is_numeric($data['total_cpu_cores']) ? (int) $data['total_cpu_cores'] : null,
            totalRamMb: isset($data['total_ram_mb']) && is_numeric($data['total_ram_mb']) ? (int) $data['total_ram_mb'] : null,
            totalStorageGb: isset($data['total_storage_gb']) && is_numeric($data['total_storage_gb']) ? (int) $data['total_storage_gb'] : null,
            cpuOvercommit: isset($data['cpu_overcommit']) && is_numeric($data['cpu_overcommit']) ? (float) $data['cpu_overcommit'] : 1.0,
            ramOvercommit: isset($data['ram_overcommit']) && is_numeric($data['ram_overcommit']) ? (float) $data['ram_overcommit'] : 1.0,
            diskOvercommit: isset($data['disk_overcommit']) && is_numeric($data['disk_overcommit']) ? (float) $data['disk_overcommit'] : 1.0,
            settings: Cast::arrayOrNull($data['settings'] ?? null),
            images: $images !== null ? ImageSelection::fromArray($images) : null,
            directCreateDto: $directCreateDto,
        );
    }
}
