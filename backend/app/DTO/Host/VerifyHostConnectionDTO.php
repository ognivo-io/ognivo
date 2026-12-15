<?php

declare(strict_types=1);

namespace App\DTO\Host;

use App\Support\Cast;
use SensitiveParameter;

/**
 * Immutable DTO for verifying connection to an existing or draft hypervisor host.
 */
final readonly class VerifyHostConnectionDTO
{
    public function __construct(
        public string $endpointUrl,
        public string $driver = 'incus',
        public ?string $expectedFingerprint = null,
        #[SensitiveParameter]
        public ?string $serverCertificate = null,
        public ?int $hostId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawDriver = $data['driver'] ?? null;
        $rawFingerprint = $data['expected_fingerprint'] ?? null;
        $rawCert = $data['server_certificate'] ?? null;

        return new self(
            endpointUrl: Cast::string($data['endpoint_url'] ?? ''),
            driver: is_string($rawDriver) ? $rawDriver : 'incus',
            expectedFingerprint: is_string($rawFingerprint) ? $rawFingerprint : null,
            serverCertificate: is_string($rawCert) ? $rawCert : null,
            hostId: isset($data['host_id']) && is_numeric($data['host_id']) ? (int) $data['host_id'] : null,
        );
    }
}
