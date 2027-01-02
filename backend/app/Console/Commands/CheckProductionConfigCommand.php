<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Cast;
use App\Support\Security\WebhookUrlGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Env;

final class CheckProductionConfigCommand extends Command
{
    /**
     * The previously committed APP_KEY that must be rejected in production.
     */
    public const string COMMITTED_APP_KEY = 'base64:Y1Odc8L0LjquB4i+2b5IKHGXb0gx1mhGPUklvYCJ+bU=';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:check-production-config';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verify that production configuration does not use unsafe defaults or compromised keys';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $violations = [];

        // 1. APP_KEY check
        $appKey = Cast::string(config('app.key') ?? Env::get('APP_KEY', ''));
        if ($appKey === '') {
            $violations[] = 'APP_KEY is empty. A valid 32-byte encryption key is required.';
        } elseif ($appKey === self::COMMITTED_APP_KEY) {
            $violations[] = 'APP_KEY matches the publicly compromised key previously committed to the repository.';
        } elseif ($appKey === 'CHANGE_ME') {
            $violations[] = "APP_KEY is set to placeholder 'CHANGE_ME'.";
        }

        // 2. DB_PASSWORD check
        $dbPassword = Cast::string(config('database.connections.mysql.password') ?? Env::get('DB_PASSWORD', ''));
        if ($dbPassword === 'secret_password' || $dbPassword === 'CHANGE_ME') {
            $violations[] = "DB_PASSWORD is set to an unsafe default ('$dbPassword').";
        }

        // 3. DB_ROOT_PASSWORD check
        $dbRootPassword = Cast::string(config('database.connections.mysql.root_password') ?? Env::get('DB_ROOT_PASSWORD', ''));
        if ($dbRootPassword === 'secret_password' || $dbRootPassword === 'CHANGE_ME') {
            $violations[] = "DB_ROOT_PASSWORD is set to an unsafe default ('$dbRootPassword').";
        }

        // 4. REVERB_APP_SECRET check
        $reverbSecret = Cast::string(config('reverb.apps.apps.0.secret') ?? Env::get('REVERB_APP_SECRET', ''));
        if ($reverbSecret === 'reverb_secret_key' || $reverbSecret === 'CHANGE_ME') {
            $violations[] = "REVERB_APP_SECRET is set to an unsafe default ('$reverbSecret').";
        }

        // 5. REVERB_ALLOWED_ORIGINS check: must not contain wildcard '*'
        $configOrigins = config('reverb.apps.apps.0.allowed_origins');
        $envOrigins = Env::get('REVERB_ALLOWED_ORIGINS');

        $configOriginsString = is_array($configOrigins) ? implode(',', $configOrigins) : Cast::string($configOrigins ?? '');
        $envOriginsString = Cast::string($envOrigins ?? '');

        if (str_contains($envOriginsString, '*') || str_contains($configOriginsString, '*')) {
            $badOrigins = str_contains($envOriginsString, '*') ? $envOriginsString : $configOriginsString;
            $violations[] = "REVERB_ALLOWED_ORIGINS contains wildcard '*' ('$badOrigins'). Wildcard origins are forbidden in production.";
        }

        // 6. APP_DEBUG check: must be false
        $envAppDebug = Env::get('APP_DEBUG');
        $appDebug = config('app.debug') ?? filter_var($envAppDebug ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($appDebug === true || $envAppDebug === 'true' || $envAppDebug === '1') {
            $violations[] = 'APP_DEBUG is enabled. Debug mode must be disabled in production.';
        }

        // 7. RUN_SEEDERS check: must not be true in production
        $envRunSeeders = Env::get('RUN_SEEDERS');
        $runSeeders = config('app.run_seeders') ?? filter_var($envRunSeeders ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($runSeeders === true || $envRunSeeders === 'true' || $envRunSeeders === '1') {
            $violations[] = 'RUN_SEEDERS is enabled. Database seeders must not run automatically in production.';
        }

        // 8. REDIS_PASSWORD check: must not be empty or unsafe default
        $redisPassword = Cast::string(config('database.redis.default.password') ?? Env::get('REDIS_PASSWORD', ''));
        if ($redisPassword === '' || $redisPassword === 'null') {
            $violations[] = 'REDIS_PASSWORD is empty. A strong Redis password is required in production.';
        } elseif ($redisPassword === 'secret_password' || $redisPassword === 'CHANGE_ME') {
            $violations[] = "REDIS_PASSWORD is set to an unsafe default ('$redisPassword').";
        }

        // 9. REVERB_APP_KEY check: must not be empty or unsafe default
        $reverbAppKey = Cast::string(config('reverb.apps.apps.0.key') ?? Env::get('REVERB_APP_KEY', ''));
        if ($reverbAppKey === '' || $reverbAppKey === 'null') {
            $violations[] = 'REVERB_APP_KEY is empty. A valid Reverb app key is required in production.';
        } elseif ($reverbAppKey === 'CHANGE_ME' || $reverbAppKey === 'secret_password') {
            $violations[] = "REVERB_APP_KEY is set to an unsafe default ('$reverbAppKey').";
        }

        // 10. AUDIT_DB_PASSWORD check: must not be empty or unsafe default
        $auditDbPassword = Cast::string(config('database.connections.audit.password') ?? Env::get('AUDIT_DB_PASSWORD', ''));
        if ($auditDbPassword === '' || $auditDbPassword === 'null') {
            $violations[] = 'AUDIT_DB_PASSWORD is empty. A strong audit database password is required in production.';
        } elseif ($auditDbPassword === 'secret_password' || $auditDbPassword === 'CHANGE_ME') {
            $violations[] = "AUDIT_DB_PASSWORD is set to an unsafe default ('$auditDbPassword').";
        }

        // 11. AUDIT_MAINT_DB_PASSWORD check: must not be empty or unsafe default
        $auditMaintDbPassword = Cast::string(config('database.connections.audit_maintenance.password') ?? Env::get('AUDIT_MAINT_DB_PASSWORD', ''));
        if ($auditMaintDbPassword === '' || $auditMaintDbPassword === 'null') {
            $violations[] = 'AUDIT_MAINT_DB_PASSWORD is empty. A strong audit maintenance database password is required in production.';
        } elseif ($auditMaintDbPassword === 'secret_password' || $auditMaintDbPassword === 'CHANGE_ME') {
            $violations[] = "AUDIT_MAINT_DB_PASSWORD is set to an unsafe default ('$auditMaintDbPassword').";
        }

        // 12. DB_MIGRATION_PASSWORD check: must not be empty or unsafe default
        $dbMigrationPassword = Cast::string(config('database.connections.migration.password') ?? Env::get('DB_MIGRATION_PASSWORD', ''));
        if ($dbMigrationPassword === '' || $dbMigrationPassword === 'null') {
            $violations[] = 'DB_MIGRATION_PASSWORD is empty. A strong migration database password is required in production.';
        } elseif ($dbMigrationPassword === 'secret_password' || $dbMigrationPassword === 'CHANGE_ME') {
            $violations[] = "DB_MIGRATION_PASSWORD is set to an unsafe default ('$dbMigrationPassword').";
        }

        // 13. AUDIT_HMAC_KEY check: must not be empty or unsafe default
        $auditHmacKeyId = Cast::string(config('audit.hmac_key_id') ?? config('audit.hmac.current_key_id') ?? 'v1', 'v1');
        $auditHmacKey = Cast::string(
            config('audit.hmac_keys.'.$auditHmacKeyId)
            ?? config('audit.hmac.keys.'.$auditHmacKeyId)
            ?? config('audit.hmac.current_key')
            ?? Env::get('AUDIT_HMAC_KEY', '')
        );
        if ($auditHmacKey === '' || $auditHmacKey === 'null') {
            $violations[] = 'AUDIT_HMAC_KEY is empty. A valid HMAC sealing key is required in production.';
        } elseif ($auditHmacKey === 'CHANGE_ME' || $auditHmacKey === 'secret_password') {
            $violations[] = "AUDIT_HMAC_KEY is set to an unsafe default ('$auditHmacKey').";
        }

        // 14. AUDIT_PSEUDONYM_SALT check: must not be empty or unsafe default
        $auditPseudonymSalt = Cast::string(config('audit.pseudonym_salt') ?? Env::get('AUDIT_PSEUDONYM_SALT', ''));
        if ($auditPseudonymSalt === '' || $auditPseudonymSalt === 'null') {
            $violations[] = 'AUDIT_PSEUDONYM_SALT is empty. A valid pseudonymisation salt is required in production.';
        } elseif ($auditPseudonymSalt === 'CHANGE_ME' || $auditPseudonymSalt === 'secret_password') {
            $violations[] = "AUDIT_PSEUDONYM_SALT is set to an unsafe default ('$auditPseudonymSalt').";
        }

        // 15. ALLOW_FAKE_DRIVER check: must be disabled in production
        $envAllowFakeDriver = Env::get('ALLOW_FAKE_DRIVER', false);
        if (
            config('app.allow_fake_driver') === true
            || filter_var($envAllowFakeDriver, FILTER_VALIDATE_BOOLEAN) === true
            || $envAllowFakeDriver === 'true'
            || $envAllowFakeDriver === '1'
        ) {
            $violations[] = 'ALLOW_FAKE_DRIVER is enabled. The fake hypervisor driver must be disabled in production.';
        }

        // 16. AUDIT_STRICT_GRANTS check: must be enabled in production
        $strictGrants = config('audit.strict_grants');
        $envStrictGrants = Env::get('AUDIT_STRICT_GRANTS');
        if ($strictGrants !== true || $envStrictGrants === 'false' || $envStrictGrants === '0') {
            $violations[] = 'AUDIT_STRICT_GRANTS is disabled. Strict audit database privilege separation must be enabled in production.';
        }

        // 17. SESSION_SECURE_COOKIE check: must be enabled in production
        $sessionSecure = config('session.secure');
        $envSessionSecure = Env::get('SESSION_SECURE_COOKIE');
        if (
            $sessionSecure !== true
            || $envSessionSecure === 'false'
            || $envSessionSecure === '0'
            || $envSessionSecure === false
        ) {
            $violations[] = 'SESSION_SECURE_COOKIE is disabled or unset. Session cookies must be restricted to HTTPS in production.';
        }

        // 18. APP_URL check: must be a valid HTTPS URL pointing to a public hostname
        $appUrl = trim(Cast::string(config('app.url') ?? Env::get('APP_URL', '')));
        $parsedUrl = parse_url($appUrl);
        $scheme = is_array($parsedUrl) ? strtolower(Cast::string($parsedUrl['scheme'] ?? '')) : '';
        $host = is_array($parsedUrl) ? strtolower(trim(Cast::string($parsedUrl['host'] ?? ''), '[]')) : '';

        if ($appUrl === '' || $parsedUrl === false || $scheme === '' || $host === '') {
            $violations[] = "APP_URL is empty or invalid ('$appUrl'). A valid HTTPS production URL is required.";
        } else {
            if ($scheme !== 'https') {
                $violations[] = "APP_URL must use HTTPS in production ('$appUrl').";
            }

            if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                $violations[] = "APP_URL points to a local/loopback address ('$appUrl'). A public production hostname is required.";
            }

            if ($host === 'example.com' || str_ends_with($host, '.example.com')) {
                $violations[] = "APP_URL uses a placeholder example.com domain ('$appUrl'). Set APP_URL to your real production hostname or IP.";
            }
        }

        // 19. SESSION_SAME_SITE check: must be 'strict' in production
        $sessionSameSite = strtolower(Cast::string(config('session.same_site')));
        if ($sessionSameSite !== 'strict') {
            $violations[] = "SESSION_SAME_SITE must be 'strict' in production (got '$sessionSameSite').";
        }

        // 20. SESSION_DOMAIN check: must be empty in production
        $sessionDomain = config('session.domain');
        if (! empty($sessionDomain)) {
            $domainStr = Cast::string($sessionDomain);
            $violations[] = "SESSION_DOMAIN must be empty in production (got '$domainStr').";
        }

        // 21. SESSION_COOKIE check: must use '__Host-' prefix in production
        $sessionCookie = Cast::string(config('session.cookie'));
        if (! str_starts_with($sessionCookie, '__Host-')) {
            $violations[] = "SESSION_COOKIE must start with '__Host-' in production (got '$sessionCookie').";
        }

        // 22. SANCTUM_STATEFUL_DOMAINS check: must be configured and non-empty in production
        $rawStateful = config('sanctum.stateful');
        $statefulDomains = is_array($rawStateful)
            ? array_filter(array_map(static fn (mixed $item): string => trim(Cast::string($item)), $rawStateful))
            : [];
        if ($statefulDomains === []) {
            $violations[] = 'SANCTUM_STATEFUL_DOMAINS is empty. At least one stateful frontend domain is required in production.';
        }

        // 23. CONSOLE_ALLOWED_ORIGINS check: must be non-empty and must not contain wildcard '*'
        $consoleAllowedOrigins = trim(Cast::string(Env::get('CONSOLE_ALLOWED_ORIGINS', '')));
        if ($consoleAllowedOrigins === '') {
            $violations[] = 'CONSOLE_ALLOWED_ORIGINS is empty. Explicit allowed origins are required for WebSocket console access in production.';
        } elseif (str_contains($consoleAllowedOrigins, '*')) {
            $violations[] = "CONSOLE_ALLOWED_ORIGINS contains wildcard '*' ('$consoleAllowedOrigins'). Wildcard origins are forbidden in production.";
        }

        // 24. VictoriaMetrics credentials check when metrics are enabled
        $metricsEnabled = filter_var(config('metrics.enabled') ?? Env::get('METRICS_ENABLED', true), FILTER_VALIDATE_BOOLEAN);
        if ($metricsEnabled) {
            $vmUrl = trim(Cast::string(config('metrics.victoriametrics.url') ?? Env::get('VICTORIAMETRICS_URL', '')));
            if ($vmUrl === '') {
                $violations[] = 'VICTORIAMETRICS_URL is empty while instance metrics are enabled.';
            }

            $vmPassword = Cast::string(config('metrics.victoriametrics.http_password') ?? Env::get('VICTORIAMETRICS_HTTP_PASSWORD', ''));
            if ($vmPassword === '' || $vmPassword === 'CHANGE_ME' || $vmPassword === 'secret_password') {
                $violations[] = 'VICTORIAMETRICS_HTTP_PASSWORD is empty or set to an unsafe default while instance metrics are enabled.';
            }
        }

        // 25. WEBHOOK_ALLOWED_PRIVATE_HOSTS check: entries must be valid hostnames, IPs, or CIDRs without wildcards
        $rawAllowedWebhookHosts = config('webhooks.allowed_private_hosts');
        if ($rawAllowedWebhookHosts === null || $rawAllowedWebhookHosts === []) {
            $envAllowedWebhookHosts = trim(Cast::string(Env::get('WEBHOOK_ALLOWED_PRIVATE_HOSTS', '')));
            $allowedWebhookHosts = $envAllowedWebhookHosts === ''
                ? []
                : array_values(array_filter(
                    array_map('trim', explode(',', $envAllowedWebhookHosts)),
                    static fn (string $entry): bool => $entry !== '',
                ));
        } elseif (is_string($rawAllowedWebhookHosts)) {
            $allowedWebhookHosts = array_values(array_filter(
                array_map('trim', explode(',', $rawAllowedWebhookHosts)),
                static fn (string $entry): bool => $entry !== '',
            ));
        } elseif (is_array($rawAllowedWebhookHosts)) {
            $allowedWebhookHosts = array_values(array_filter(
                array_map(static fn (mixed $item): string => trim(Cast::string($item)), $rawAllowedWebhookHosts),
                static fn (string $entry): bool => $entry !== '',
            ));
        } else {
            $allowedWebhookHosts = [];
        }

        foreach ($allowedWebhookHosts as $entry) {
            if (! WebhookUrlGuard::isValidAllowlistEntry($entry)) {
                $violations[] = "WEBHOOK_ALLOWED_PRIVATE_HOSTS contains an invalid or wildcard entry ('$entry'). Use exact hostnames, IP addresses, or CIDR ranges.";
            }
        }

        $warnings = [];
        $envAllowPrivateWebhooks = Env::get('WEBHOOK_ALLOW_PRIVATE_ENDPOINTS');
        $allowPrivateWebhooks = config('webhooks.allow_private_endpoints') === true
            || filter_var($envAllowPrivateWebhooks ?? false, FILTER_VALIDATE_BOOLEAN) === true;
        if ($allowPrivateWebhooks) {
            $warnings[] = 'WEBHOOK_ALLOW_PRIVATE_ENDPOINTS is enabled in production. Prefer setting WEBHOOK_ALLOW_PRIVATE_ENDPOINTS=false and allowlisting specific receivers via WEBHOOK_ALLOWED_PRIVATE_HOSTS to minimize SSRF exposure.';
        }

        if (! empty($violations)) {
            $this->error('================================================================');
            $this->error(' PRODUCTION CONFIGURATION CHECK FAILED: UNSAFE DEFAULTS DETECTED');
            $this->error('================================================================');
            foreach ($violations as $index => $violation) {
                $this->error(sprintf(' [%d] %s', $index + 1, $violation));
            }
            $this->error('================================================================');
            $this->error('Please update your .env.production file before starting the application.');

            return self::FAILURE;
        }

        foreach ($warnings as $warning) {
            $this->warn('WARNING: '.$warning);
        }

        $this->info('Production configuration check passed: all security checks verified.');

        return self::SUCCESS;
    }
}
