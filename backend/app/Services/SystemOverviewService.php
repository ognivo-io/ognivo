<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\IpAllocationStatus;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Mail\SmtpTestMail;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Queries\Ipam\GetPoolUtilizationQuery;
use App\Services\Metrics\VmMetricsConfigService;
use App\Support\Cast;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\Support\Network\NetworkConstants;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

/**
 * Service managing cluster telemetry, infrastructure metrics, and global system flags.
 */
final class SystemOverviewService
{
    /**
     * Compile global resource statistics across all tenant workloads with optional filters.
     *
     * @param  array{user_id?: int|null, host_id?: int|null, status?: string|null, search?: string|null}  $filters
     * @return array{
     *     total_users: int,
     *     active_hosts: int,
     *     total_vms: int,
     *     running_vms: int,
     *     allocated_cpu_cores: int,
     *     allocated_ram_mb: int,
     *     allocated_disk_gb: int,
     *     total_ips: int,
     *     allocated_ips: int,
     *     total_pools: int,
     *     total_snapshots: int,
     *     ips_by_family: array{
     *         4: array{total_pools: int, total_ips: int, allocated_ips: int, cooling_ips: int, free_ips: int, has_free: bool, capped: bool},
     *         6: array{total_pools: int, total_ips: int, allocated_ips: int, cooling_ips: int, free_ips: int, has_free: bool, capped: bool}
     *     }
     * }
     */
    public function getStats(array $filters = []): array
    {
        /** @var Builder<VirtualMachine> $vmQuery */
        $vmQuery = VirtualMachine::query()->consumingResources();

        if (isset($filters['user_id'])) {
            $vmQuery->where('user_id', $filters['user_id']);
        }
        if (isset($filters['host_id'])) {
            $vmQuery->where('host_id', $filters['host_id']);
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $status = $filters['status'];
            if (in_array($status, ['active', 'inactive', 'pending'], true)) {
                $vmQuery->whereHas('user', fn (Builder $uq): Builder => $uq->where('status', $status));
            } else {
                $vmQuery->where('status', $status);
            }
        }
        if (isset($filters['search']) && $filters['search'] !== '') {
            $search = $filters['search'];
            $canonicalIpv6 = null;
            try {
                $parsedSearch = IpAddress::fromString($search);
                if ($parsedSearch->family() === 6) {
                    $canonicalIpv6 = $parsedSearch->toString();
                }
            } catch (InvalidIpAddressException) {
                $canonicalIpv6 = null;
            }

            $vmQuery->where(function (Builder $q) use ($search, $canonicalIpv6): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('incus_project', 'like', "%{$search}%")
                    ->orWhere('ipv4_address', 'like', "%{$search}%")
                    ->orWhere('ipv6_address', 'like', "%{$search}%");
                if ($canonicalIpv6 !== null) {
                    $q->orWhere('ipv6_address', $canonicalIpv6);
                }
                $q->orWhereHas('user', function (Builder $uq) use ($search): void {
                    $uq->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            });
        }

        /** @var object{total_vms: int|string, total_cpu: int|float|string, total_ram: int|float|string, total_disk: int|float|string} $vmStats */
        $vmStats = (clone $vmQuery)->selectRaw('COUNT(*) as total_vms,
                     COALESCE(SUM(cpu_cores), 0) as total_cpu,
                     COALESCE(SUM(ram_mb), 0) as total_ram,
                     COALESCE(SUM(disk_gb), 0) as total_disk')
            ->firstOrFail();

        $runningVms = (int) (clone $vmQuery)->where('status', 'running')->count();
        $totalUsers = (int) User::count();
        $activeHosts = (int) Host::where('is_active', true)->count();
        $totalIps = (int) IpAllocation::count();
        $allocatedIps = (int) IpAllocation::where('status', IpAllocationStatus::Allocated->value)->count();
        $totalPools = (int) IpPool::count();

        $snapshotQuery = VmSnapshot::whereNotIn('status', [VmSnapshot::STATUS_FAILED, VmSnapshot::STATUS_DELETING]);
        if (isset($filters['user_id'])) {
            $snapshotQuery->where('user_id', $filters['user_id']);
        }
        if (isset($filters['host_id']) || (isset($filters['status']) && $filters['status'] !== '') || (isset($filters['search']) && $filters['search'] !== '')) {
            $snapshotQuery->whereIn('virtual_machine_id', (clone $vmQuery)->select('id'));
        }
        $totalSnapshots = (int) $snapshotQuery->count();

        $ipsByFamily = $this->buildIpsByFamily();

        return [
            'total_users' => $totalUsers,
            'active_hosts' => $activeHosts,
            'total_vms' => (int) $vmStats->total_vms,
            'running_vms' => $runningVms,
            'allocated_cpu_cores' => (int) $vmStats->total_cpu,
            'allocated_ram_mb' => (int) $vmStats->total_ram,
            'allocated_disk_gb' => (int) $vmStats->total_disk,
            'total_ips' => $totalIps,
            'allocated_ips' => $allocatedIps,
            'total_pools' => $totalPools,
            'total_snapshots' => $totalSnapshots,
            'ips_by_family' => $ipsByFamily,
        ];
    }

    /**
     * Aggregate pool counts and overflow-safe capacity/allocation totals per IP family.
     *
     * @return array{
     *     4: array{total_pools: int, total_ips: int, allocated_ips: int, cooling_ips: int, free_ips: int, has_free: bool, capped: bool},
     *     6: array{total_pools: int, total_ips: int, allocated_ips: int, cooling_ips: int, free_ips: int, has_free: bool, capped: bool}
     * }
     */
    private function buildIpsByFamily(): array
    {
        $pools = IpPool::query()->get();
        app(GetPoolUtilizationQuery::class)->attachToPools($pools);

        $cap = NetworkConstants::JS_SAFE_MAX_INT;
        $empty = [
            'total_pools' => 0,
            'total_ips' => 0,
            'allocated_ips' => 0,
            'cooling_ips' => 0,
            'free_ips' => 0,
            'has_free' => false,
            'capped' => false,
        ];

        $byFamily = [
            4 => $empty,
            6 => $empty,
        ];

        foreach ($pools as $pool) {
            $family = $pool->ip_version === 6 ? 6 : 4;
            $util = $pool->utilization ?? [
                'total' => 0,
                'allocated' => 0,
                'cooling' => 0,
                'free' => 0,
                'percent' => 0.0,
                'has_free' => false,
                'capped' => false,
            ];

            $byFamily[$family]['total_pools']++;
            $byFamily[$family]['allocated_ips'] += $util['allocated'];
            $byFamily[$family]['cooling_ips'] += $util['cooling'];
            $byFamily[$family]['has_free'] = $byFamily[$family]['has_free'] || $util['has_free'];

            if ($util['capped'] || $util['total'] > ($cap - $byFamily[$family]['total_ips'])) {
                $byFamily[$family]['total_ips'] = $cap;
                $byFamily[$family]['capped'] = true;
            } else {
                $byFamily[$family]['total_ips'] += $util['total'];
            }

            if ($util['capped'] || $util['free'] > ($cap - $byFamily[$family]['free_ips'])) {
                $byFamily[$family]['free_ips'] = $cap;
                $byFamily[$family]['capped'] = true;
            } else {
                $byFamily[$family]['free_ips'] += $util['free'];
            }
        }

        return $byFamily;
    }

    /**
     * Check if public user registration is enabled.
     */
    public function isRegistrationEnabled(): bool
    {
        return SystemSetting::isRegistrationEnabled();
    }

    /**
     * Update public user registration toggle.
     */
    public function setRegistrationEnabled(bool $enabled): void
    {
        SystemSetting::updateOrCreate(
            ['key' => 'registration_enabled'],
            ['value' => $enabled]
        );
    }

    /**
     * Check if email verification is required for newly registered users.
     */
    public function isRegistrationVerificationEnabled(): bool
    {
        return SystemSetting::isRegistrationVerificationEnabled();
    }

    /**
     * Update email verification requirement toggle.
     */
    public function setRegistrationVerificationEnabled(bool $enabled): void
    {
        SystemSetting::updateOrCreate(
            ['key' => 'registration_verification_enabled'],
            ['value' => $enabled]
        );
    }

    /**
     * Check if full virtual machines are enabled.
     */
    public function isVmEnabled(): bool
    {
        return SystemSetting::isVmEnabled();
    }

    /**
     * Check if LXC containers are enabled.
     */
    public function isContainerEnabled(): bool
    {
        return SystemSetting::isContainerEnabled();
    }

    /**
     * Update full virtual machine toggle.
     */
    public function setVmEnabled(bool $enabled): void
    {
        SystemSetting::updateOrCreate(
            ['key' => 'allow_virtual_machines'],
            ['value' => $enabled]
        );
    }

    /**
     * Update LXC container toggle.
     */
    public function setContainerEnabled(bool $enabled): void
    {
        SystemSetting::updateOrCreate(
            ['key' => 'allow_containers'],
            ['value' => $enabled]
        );
    }

    /**
     * Check if non-admin tenants are allowed to supply custom cloud-init user-data.
     */
    public function isTenantCloudInitAllowed(): bool
    {
        return SystemSetting::isTenantCloudInitAllowed();
    }

    /**
     * Update the non-admin tenant cloud-init user-data toggle.
     */
    public function setTenantCloudInitAllowed(bool $allowed): void
    {
        $this->setBooleanSettingWithBaseline('allow_tenant_cloud_init', $allowed);
    }

    /**
     * Check if non-admin tenants are allowed to provision or resize custom resources.
     */
    public function isTenantCustomResourcesAllowed(): bool
    {
        return SystemSetting::isTenantCustomResourcesAllowed();
    }

    /**
     * Update the non-admin tenant custom resources toggle.
     */
    public function setTenantCustomResourcesAllowed(bool $allowed): void
    {
        $this->setBooleanSettingWithBaseline('allow_tenant_custom_resources', $allowed);
    }

    private function setBooleanSettingWithBaseline(string $key, bool $allowed): void
    {
        /** @var SystemSetting|null $setting */
        $setting = SystemSetting::where(['key' => $key])->first();
        if ($setting === null) {
            // Seed the baseline default (false) before updating so Auditable records the initial change.
            /** @var SystemSetting $setting */
            $setting = SystemSetting::create([
                'key' => $key,
                'value' => false,
            ]);

            if (! $allowed) {
                return;
            }
        }

        $setting->update(['value' => $allowed]);
    }

    /**
     * Retrieve the public web panel URL.
     */
    public function getFrontendUrl(): string
    {
        return SystemSetting::getFrontendUrl();
    }

    /**
     * Update the public web panel URL.
     */
    public function setFrontendUrl(?string $url): void
    {
        $normalized = ! empty($url) ? rtrim(trim($url), '/') : null;
        SystemSetting::updateOrCreate(
            ['key' => 'frontend_url'],
            ['value' => $normalized]
        );
    }

    /**
     * Retrieve configured SMTP mail server settings (without exposing plain password).
     *
     * @return array{
     *     enabled: bool,
     *     host: string|null,
     *     port: int,
     *     encryption: string,
     *     username: string|null,
     *     has_password: bool,
     *     from_address: string|null,
     *     from_name: string|null
     * }
     */
    public function getSmtpSettings(): array
    {
        $smtp = SystemSetting::getSmtpSettings();

        return [
            'enabled' => $smtp['enabled'],
            'host' => $smtp['host'],
            'port' => $smtp['port'],
            'encryption' => $smtp['encryption'],
            'username' => $smtp['username'],
            'has_password' => ! empty($smtp['password']),
            'from_address' => $smtp['from_address'],
            'from_name' => $smtp['from_name'],
        ];
    }

    /**
     * Update SMTP mail server settings and apply to runtime mail configuration.
     *
     * @param array{
     *     enabled?: bool,
     *     host?: string|null,
     *     port?: int|null,
     *     encryption?: string|null,
     *     username?: string|null,
     *     password?: string|null,
     *     from_address?: string|null,
     *     from_name?: string|null
     * } $data
     */
    public function setSmtpSettings(array $data): void
    {
        $current = SystemSetting::getSmtpSettings();

        $merged = [
            'enabled' => isset($data['enabled']) ? (bool) $data['enabled'] : $current['enabled'],
            'host' => array_key_exists('host', $data) ? $data['host'] : $current['host'],
            'port' => isset($data['port']) ? (int) $data['port'] : $current['port'],
            'encryption' => array_key_exists('encryption', $data) && is_string($data['encryption']) ? $data['encryption'] : $current['encryption'],
            'username' => array_key_exists('username', $data) ? $data['username'] : $current['username'],
            'password' => ! empty($data['password']) ? $data['password'] : $current['password'],
            'from_address' => array_key_exists('from_address', $data) ? $data['from_address'] : $current['from_address'],
            'from_name' => array_key_exists('from_name', $data) ? $data['from_name'] : $current['from_name'],
        ];

        $stored = $merged;
        if (is_string($stored['password']) && $stored['password'] !== '') {
            $stored['password'] = Crypt::encryptString($stored['password']);
        }

        SystemSetting::updateOrCreate(
            ['key' => 'smtp_settings'],
            ['value' => $stored]
        );

        $this->applyMailConfig($merged);

        try {
            Artisan::call('queue:restart');
        } catch (\Throwable) {
            // Silently ignore if cache store or artisan is unavailable
        }
    }

    /**
     * Dynamically inject SMTP parameters into Laravel runtime configuration and purge cached mailers.
     *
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
    public function applyMailConfig(?array $smtp = null): void
    {
        $current = SystemSetting::getSmtpSettings();
        $enabled = isset($smtp['enabled']) ? (bool) $smtp['enabled'] : $current['enabled'];
        $host = array_key_exists('host', $smtp ?? []) ? $smtp['host'] : $current['host'];
        $port = isset($smtp['port']) ? (int) $smtp['port'] : $current['port'];
        $encryption = isset($smtp['encryption']) ? $smtp['encryption'] : $current['encryption'];
        $username = array_key_exists('username', $smtp ?? []) ? $smtp['username'] : $current['username'];
        $password = array_key_exists('password', $smtp ?? []) ? $smtp['password'] : $current['password'];
        $fromAddress = array_key_exists('from_address', $smtp ?? []) ? $smtp['from_address'] : $current['from_address'];
        $fromName = array_key_exists('from_name', $smtp ?? []) ? $smtp['from_name'] : $current['from_name'];

        if (empty($host)) {
            return;
        }

        $scheme = (strtolower($encryption) === 'ssl' || $port === 465) ? 'smtps' : null;

        $timeout = max(1, Cast::int(config('two_factor.smtp_timeout_seconds', 10), 10));

        config([
            'mail.default' => $enabled ? 'smtp' : 'log',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.scheme' => $scheme,
            'mail.mailers.smtp.username' => $username,
            'mail.mailers.smtp.password' => $password,
            'mail.mailers.smtp.timeout' => $timeout,
        ]);

        if (! empty($fromAddress)) {
            config(['mail.from.address' => $fromAddress]);
        }
        if (! empty($fromName)) {
            config(['mail.from.name' => $fromName]);
        }

        Mail::purge('smtp');
    }

    /**
     * Send a test verification email through configured SMTP transport.
     *
     * @throws \RuntimeException
     */
    public function sendTestEmail(string $recipientEmail): void
    {
        $smtp = SystemSetting::getSmtpSettings();
        if (empty($smtp['host'])) {
            throw new \RuntimeException((string) __('messages.admin.smtp_disabled'));
        }

        $this->applyMailConfig($smtp);

        $defaultAddress = config('mail.from.address');
        $fromAddress = ! empty($smtp['from_address'])
            ? $smtp['from_address']
            : (is_string($defaultAddress) ? $defaultAddress : 'noreply@ognivo.local');

        $defaultName = config('mail.from.name');
        $fromName = ! empty($smtp['from_name'])
            ? $smtp['from_name']
            : (is_string($defaultName) ? $defaultName : Cast::string(config('app.name', 'Ognivo'), 'Ognivo'));
        Mail::mailer('smtp')
            ->to($recipientEmail)
            ->send(new SmtpTestMail($smtp['host'], $smtp['port'], $fromAddress, $fromName));
    }

    /**
     * Check if instance metrics collection and query API are enabled.
     */
    public function isMetricsEnabled(): bool
    {
        return app(VmMetricsConfigService::class)->isEnabled();
    }

    /**
     * Update instance metrics enabled toggle.
     */
    public function setMetricsEnabled(bool $enabled): void
    {
        SystemSetting::updateOrCreate(
            ['key' => 'metrics.enabled'],
            ['value' => $enabled]
        );
    }

    /**
     * Retrieve the configured metrics collection interval in seconds.
     */
    public function getMetricsIntervalSeconds(): int
    {
        return app(VmMetricsConfigService::class)->intervalSeconds();
    }

    /**
     * Update the metrics collection interval in seconds, clamped to [30, 300].
     */
    public function setMetricsIntervalSeconds(int $seconds): void
    {
        SystemSetting::updateOrCreate(
            ['key' => 'metrics.interval_seconds'],
            ['value' => max(30, min(300, $seconds))]
        );
    }

    /**
     * Retrieve configured VictoriaMetrics retention period in days.
     */
    public function getMetricsRetentionDays(): int
    {
        return app(VmMetricsConfigService::class)->retentionDays();
    }

    /**
     * Count users who currently have active Email two-factor authentication enabled.
     */
    public function countActiveEmailTwoFactorUsers(): int
    {
        return UserTwoFactorMethod::query()
            ->where('method', TwoFactorMethod::Email->value)
            ->where('status', TwoFactorMethodStatus::Active->value)
            ->count();
    }

    /**
     * Retrieve the list of metrics UI ranges supported under current retention settings.
     *
     * @return list<string>
     */
    public function getMetricsAvailableRanges(): array
    {
        return app(VmMetricsConfigService::class)->availableRanges();
    }
}
