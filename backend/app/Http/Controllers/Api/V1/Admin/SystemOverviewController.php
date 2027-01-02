<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSettingsRequest;
use App\Models\User;
use App\Services\SystemOverviewService;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\Put;

/**
 * Controller managing cluster-wide infrastructure telemetry, resource usage overviews, and system settings.
 */
#[Prefix('admin')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class SystemOverviewController extends Controller
{
    public function __construct(
        private readonly SystemOverviewService $overviewService,
    ) {}

    /**
     * Get global cluster resource statistics across all tenants with optional filters.
     */
    #[Get('stats', name: 'admin.stats')]
    public function stats(Request $request): JsonResponse
    {
        /** @var array{user_id?: int|null, host_id?: int|null, status?: string|null, search?: string|null} $filters */
        $filters = [
            'user_id' => $request->filled('user_id') ? $request->integer('user_id') : null,
            'host_id' => $request->filled('host_id') ? $request->integer('host_id') : null,
            'status' => $request->filled('status') ? $request->string('status')->value() : null,
            'search' => $request->filled('search') ? $request->string('search')->value() : null,
        ];

        return response()->json([
            'overview' => $this->overviewService->getStats($filters),
        ]);
    }

    /**
     * Retrieve system-wide platform settings.
     */
    #[Get('settings', name: 'admin.settings.get')]
    public function getSettings(): JsonResponse
    {
        return response()->json([
            'settings' => $this->settingsPayload(),
        ]);
    }

    /**
     * Update system-wide platform settings.
     */
    #[Put('settings', name: 'admin.settings.update')]
    public function updateSettings(UpdateSettingsRequest $request): JsonResponse
    {
        $dto = $request->toDTO();
        $affectedEmail2faCount = $this->overviewService->countActiveEmailTwoFactorUsers();
        $disablingSmtp = false;

        if ($dto->smtp !== null && $affectedEmail2faCount > 0) {
            $currentSmtp = $this->overviewService->getSmtpSettings();
            $nextEnabled = array_key_exists('enabled', $dto->smtp) ? (bool) $dto->smtp['enabled'] : $currentSmtp['enabled'];
            $nextHost = array_key_exists('host', $dto->smtp) ? trim(Cast::string($dto->smtp['host'] ?? '', '')) : trim(Cast::string($currentSmtp['host'] ?? '', ''));
            $wasActive = $currentSmtp['enabled'] && trim(Cast::string($currentSmtp['host'] ?? '', '')) !== '';
            $disablingSmtp = $wasActive && (! $nextEnabled || $nextHost === '');

            if ($disablingSmtp && ! $dto->confirmDisableSmtpWithEmail2fa) {
                return response()->json([
                    'message' => __('messages.admin.smtp_disable_requires_confirmation', ['count' => $affectedEmail2faCount]),
                    'code' => 'smtp_disable_requires_confirmation',
                    'affected_users_count' => $affectedEmail2faCount,
                ], 409);
            }
        }

        if ($dto->registrationEnabled !== null) {
            $this->overviewService->setRegistrationEnabled($dto->registrationEnabled);
        }
        if ($dto->registrationVerificationEnabled !== null) {
            $this->overviewService->setRegistrationVerificationEnabled($dto->registrationVerificationEnabled);
        }
        if ($dto->allowVirtualMachines !== null) {
            $this->overviewService->setVmEnabled($dto->allowVirtualMachines);
        }
        if ($dto->allowContainers !== null) {
            $this->overviewService->setContainerEnabled($dto->allowContainers);
        }
        if ($dto->allowTenantCloudInit !== null) {
            $this->overviewService->setTenantCloudInitAllowed($dto->allowTenantCloudInit);
        }
        if ($dto->allowTenantCustomResources !== null) {
            $this->overviewService->setTenantCustomResourcesAllowed($dto->allowTenantCustomResources);
        }
        if ($dto->frontendUrl !== null) {
            $this->overviewService->setFrontendUrl($dto->frontendUrl);
        }
        if ($dto->smtp !== null) {
            $this->overviewService->setSmtpSettings($dto->smtp);
        }
        if ($dto->metricsEnabled !== null) {
            $this->overviewService->setMetricsEnabled($dto->metricsEnabled);
        }
        if ($dto->metricsIntervalSeconds !== null) {
            $this->overviewService->setMetricsIntervalSeconds($dto->metricsIntervalSeconds);
        }

        if ($disablingSmtp) {
            app(AuditLogger::class)->record(new AuditEntry(
                action: AuditAction::SettingsUpdated,
                outcome: AuditOutcome::Success,
                visibility: 'admin',
                context: [
                    'smtp_disabled' => true,
                    'affected_email_2fa_users_count' => $affectedEmail2faCount,
                ],
            ));
        }

        return response()->json([
            'message' => __('messages.admin.settings_updated'),
            'settings' => $this->settingsPayload(),
        ]);
    }

    /**
     * Build the standardized admin settings response payload.
     *
     * @return array{
     *     registration_enabled: bool,
     *     registration_verification_enabled: bool,
     *     allow_virtual_machines: bool,
     *     allow_containers: bool,
     *     allow_tenant_cloud_init: bool,
     *     allow_tenant_custom_resources: bool,
     *     frontend_url: string,
     *     smtp: array{
     *         enabled: bool,
     *         host: string|null,
     *         port: int,
     *         encryption: string,
     *         username: string|null,
     *         has_password: bool,
     *         from_address: string|null,
     *         from_name: string|null
     *     },
     *     metrics_enabled: bool,
     *     metrics_interval_seconds: int,
     *     metrics_retention_days: int,
     *     metrics_available_ranges: list<string>,
     *     email_two_factor_users_count: int
     * }
     */
    private function settingsPayload(): array
    {
        return [
            'registration_enabled' => $this->overviewService->isRegistrationEnabled(),
            'registration_verification_enabled' => $this->overviewService->isRegistrationVerificationEnabled(),
            'allow_virtual_machines' => $this->overviewService->isVmEnabled(),
            'allow_containers' => $this->overviewService->isContainerEnabled(),
            'allow_tenant_cloud_init' => $this->overviewService->isTenantCloudInitAllowed(),
            'allow_tenant_custom_resources' => $this->overviewService->isTenantCustomResourcesAllowed(),
            'frontend_url' => $this->overviewService->getFrontendUrl(),
            'smtp' => $this->overviewService->getSmtpSettings(),
            'metrics_enabled' => $this->overviewService->isMetricsEnabled(),
            'metrics_interval_seconds' => $this->overviewService->getMetricsIntervalSeconds(),
            'metrics_retention_days' => $this->overviewService->getMetricsRetentionDays(),
            'metrics_available_ranges' => $this->overviewService->getMetricsAvailableRanges(),
            'email_two_factor_users_count' => $this->overviewService->countActiveEmailTwoFactorUsers(),
        ];
    }

    /**
     * Send a verification email using the configured SMTP settings.
     */
    #[Post('settings/test-smtp', name: 'admin.settings.test_smtp')]
    public function testSmtp(Request $request): JsonResponse
    {
        $request->validate([
            'recipient_email' => ['nullable', 'email', 'max:255'],
        ]);

        /** @var User $admin */
        $admin = $request->user();
        /** @var string|null $recipientInput */
        $recipientInput = $request->input('recipient_email');
        $recipient = ! empty($recipientInput) ? $recipientInput : $admin->email;

        try {
            $this->overviewService->sendTestEmail($recipient);

            return response()->json([
                'success' => true,
                'message' => __('messages.admin.smtp_test_success', ['email' => $recipient]),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => __('messages.admin.smtp_test_failed', ['error' => $e->getMessage()]),
            ], 422);
        }
    }
}
