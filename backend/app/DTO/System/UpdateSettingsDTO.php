<?php

declare(strict_types=1);

namespace App\DTO\System;

use App\Support\Cast;

/**
 * Immutable Data Transfer Object for updating system platform configuration.
 */
final readonly class UpdateSettingsDTO
{
    /**
     * @param array{
     *     enabled?: bool,
     *     host?: string|null,
     *     port?: int|null,
     *     encryption?: string|null,
     *     username?: string|null,
     *     password?: string|null,
     *     from_address?: string|null,
     *     from_name?: string|null
     * }|null $smtp
     */
    public function __construct(
        public ?bool $registrationEnabled = null,
        public ?bool $registrationVerificationEnabled = null,
        public ?bool $allowVirtualMachines = null,
        public ?bool $allowContainers = null,
        public ?bool $allowTenantCloudInit = null,
        public ?bool $allowTenantCustomResources = null,
        public ?array $smtp = null,
        public ?string $frontendUrl = null,
        public ?bool $metricsEnabled = null,
        public ?int $metricsIntervalSeconds = null,
        public bool $confirmDisableSmtpWithEmail2fa = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array{
         *     enabled?: bool,
         *     host?: string|null,
         *     port?: int|null,
         *     encryption?: string|null,
         *     username?: string|null,
         *     password?: string|null,
         *     from_address?: string|null,
         *     from_name?: string|null
         * }|null $smtp
         */
        $smtp = isset($data['smtp']) && is_array($data['smtp']) ? $data['smtp'] : null;

        return new self(
            registrationEnabled: isset($data['registration_enabled']) ? Cast::bool($data['registration_enabled']) : null,
            registrationVerificationEnabled: isset($data['registration_verification_enabled']) ? Cast::bool($data['registration_verification_enabled']) : null,
            allowVirtualMachines: isset($data['allow_virtual_machines']) ? Cast::bool($data['allow_virtual_machines']) : null,
            allowContainers: isset($data['allow_containers']) ? Cast::bool($data['allow_containers']) : null,
            allowTenantCloudInit: isset($data['allow_tenant_cloud_init']) ? Cast::bool($data['allow_tenant_cloud_init']) : null,
            allowTenantCustomResources: isset($data['allow_tenant_custom_resources']) ? Cast::bool($data['allow_tenant_custom_resources']) : null,
            smtp: $smtp,
            frontendUrl: isset($data['frontend_url']) ? Cast::string($data['frontend_url']) : null,
            metricsEnabled: isset($data['metrics_enabled']) ? Cast::bool($data['metrics_enabled']) : null,
            metricsIntervalSeconds: isset($data['metrics_interval_seconds']) ? Cast::int($data['metrics_interval_seconds']) : null,
            confirmDisableSmtpWithEmail2fa: isset($data['confirm_disable_smtp_with_email_2fa']) && Cast::bool($data['confirm_disable_smtp_with_email_2fa']),
        );
    }
}
