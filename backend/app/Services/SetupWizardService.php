<?php

declare(strict_types=1);

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\Image;
use App\Models\IpPool;
use App\Models\QuotaGroup;
use App\Models\SystemSetting;

/**
 * Computes real-data completion state and persists lifecycle markers for the first-run setup wizard.
 */
final class SetupWizardService
{
    /** @var list<string> */
    private const array PLATFORM_SETTING_KEYS = [
        'registration_enabled',
        'registration_verification_enabled',
        'allow_virtual_machines',
        'allow_containers',
        'frontend_url',
        'metrics.enabled',
    ];

    /**
     * Derive current setup wizard status from real database records.
     *
     * @return array{
     *     completed_at: string|null,
     *     dismissed_at: string|null,
     *     is_finished: bool,
     *     steps: array{
     *         platform_settings: bool,
     *         smtp: bool,
     *         images: bool,
     *         compute_node: bool,
     *         default_quota_group: bool
     *     },
     *     counts: array{
     *         images_count: int,
     *         usable_images_count: int,
     *         hosts_count: int,
     *         ip_pools_count: int,
     *         storage_pools_count: int
     *     },
     *     registration_enabled: bool,
     *     registration_verification_enabled: bool,
     *     smtp_configured: bool,
     *     default_quota_group_id: int|null
     * }
     */
    public function getStatus(): array
    {
        $completedAt = SystemSetting::getSetupCompletedAt();
        $dismissedAt = SystemSetting::getSetupDismissedAt();
        $smtp = SystemSetting::getSmtpSettings();
        $smtpConfigured = is_string($smtp['host']) && trim($smtp['host']) !== '';

        $platformConfigured = SystemSetting::query()
            ->whereIn('key', self::PLATFORM_SETTING_KEYS)
            ->exists();

        $imagesCount = Image::query()->where('enabled', true)->count();
        $usableImagesCount = Image::query()
            ->where('enabled', true)
            ->whereHas('profiles')
            ->count();

        $hostsCount = Host::query()->count();
        $ipPoolsCount = IpPool::query()->count();
        $storagePoolsCount = HostStoragePool::query()->count();
        $defaultQuotaGroup = QuotaGroup::getDefaultGroup();

        return [
            'completed_at' => $completedAt,
            'dismissed_at' => $dismissedAt,
            'is_finished' => $completedAt !== null || $dismissedAt !== null,
            'steps' => [
                'platform_settings' => $platformConfigured,
                'smtp' => $smtpConfigured,
                'images' => $imagesCount > 0,
                'compute_node' => $hostsCount > 0,
                'default_quota_group' => $defaultQuotaGroup !== null,
            ],
            'counts' => [
                'images_count' => $imagesCount,
                'usable_images_count' => $usableImagesCount,
                'hosts_count' => $hostsCount,
                'ip_pools_count' => $ipPoolsCount,
                'storage_pools_count' => $storagePoolsCount,
            ],
            'registration_enabled' => SystemSetting::isRegistrationEnabled(),
            'registration_verification_enabled' => SystemSetting::isRegistrationVerificationEnabled(),
            'smtp_configured' => $smtpConfigured,
            'default_quota_group_id' => $defaultQuotaGroup?->id,
        ];
    }

    /**
     * Mark the first-run setup wizard as completed and record an audit event.
     *
     * @return array<string, mixed>
     */
    public function complete(): array
    {
        if (SystemSetting::getSetupCompletedAt() !== null) {
            abort(409, 'Initial setup has already been completed.');
        }

        SystemSetting::updateOrCreate(
            ['key' => 'setup.completed_at'],
            ['value' => now()->toISOString()]
        );

        $status = $this->getStatus();

        app(AuditLogger::class)->record(new AuditEntry(
            action: AuditAction::SetupCompleted,
            outcome: AuditOutcome::Success,
            visibility: 'admin',
            context: [
                'steps' => $status['steps'],
            ],
        ));

        return $status;
    }

    /**
     * Mark the first-run setup wizard as dismissed and record an audit event.
     *
     * @return array<string, mixed>
     */
    public function dismiss(): array
    {
        if (SystemSetting::getSetupCompletedAt() !== null) {
            abort(409, 'Initial setup has already been completed.');
        }

        SystemSetting::updateOrCreate(
            ['key' => 'setup.dismissed_at'],
            ['value' => now()->toISOString()]
        );

        $status = $this->getStatus();

        app(AuditLogger::class)->record(new AuditEntry(
            action: AuditAction::SetupDismissed,
            outcome: AuditOutcome::Success,
            visibility: 'admin',
            context: [
                'steps' => $status['steps'],
            ],
        ));

        return $status;
    }
}
