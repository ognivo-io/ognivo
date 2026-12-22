<?php

declare(strict_types=1);

namespace App\Providers;

use App\Audit\AuditConfigValidator;
use App\Audit\AuditContext;
use App\Audit\AuditLogger;
use App\Contracts\BackupTargetInterface;
use App\Contracts\MetricsStoreInterface;
use App\Listeners\AuditLockoutListener;
use App\Listeners\HostStateChangedListener;
use App\Listeners\SnapshotStateChangedListener;
use App\Listeners\VmStateChangedListener;
use App\Models\ServiceToken;
use App\Models\SshKey;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Policies\SshKeyPolicy;
use App\Policies\VirtualMachinePolicy;
use App\Services\Backup\LocalSnapshotTarget;
use App\Services\Hypervisor\Contracts\IncusEventTransportInterface;
use App\Services\Hypervisor\TlsPeerCertificateFetcher;
use App\Services\Hypervisor\TlsPeerCertificateFetcherInterface;
use App\Services\Hypervisor\Transports\WebSocketIncusEventTransport;
use App\Services\Metrics\VictoriaMetricsStore;
use App\Services\SystemOverviewService;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\Drivers\TotpDriver;
use App\Services\TwoFactor\PendingLoginChallengeStore;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use App\Services\TwoFactor\TwoFactorMethodRegistry;
use App\Support\Cast;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Override;
use Spatie\ModelStates\Events\StateChanged;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    #[Override]
    public function register(): void
    {
        $this->app->scoped(AuditContext::class, static fn (): AuditContext => new AuditContext);
        $this->app->singleton(AuditLogger::class, static fn (Application $app): AuditLogger => new AuditLogger($app->make(AuditContext::class)));

        $this->app->bind(TlsPeerCertificateFetcherInterface::class, TlsPeerCertificateFetcher::class);
        $this->app->bind(
            IncusEventTransportInterface::class,
            WebSocketIncusEventTransport::class
        );
        $this->app->bind(BackupTargetInterface::class, LocalSnapshotTarget::class);
        $this->app->bind(MetricsStoreInterface::class, VictoriaMetricsStore::class);
        $this->app->singleton(TwoFactorMethodRegistry::class, static fn (Application $app): TwoFactorMethodRegistry => new TwoFactorMethodRegistry([
            $app->make(TotpDriver::class),
            $app->make(EmailCodeDriver::class),
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Browser-only API: Bearer tokens are not accepted until external API access is designed; remove this callback to re-enable.
        Sanctum::getAccessTokenFromRequestUsing(static fn (): ?string => null);

        Queue::createPayloadUsing(static function (): array {
            return [
                'audit_context' => app(AuditContext::class)->toPayload(),
            ];
        });

        Queue::before(static function (JobProcessing $event): void {
            $payload = $event->job->payload();
            if (isset($payload['audit_context']) && is_array($payload['audit_context'])) {
                /** @var array<string, mixed> $auditPayload */
                $auditPayload = $payload['audit_context'];
                app(AuditContext::class)->fromPayload($auditPayload, isJob: true);
            }
        });

        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if (str_starts_with($event->command, 'audit:') || $event->command === 'audit') {
                AuditConfigValidator::validateProductionAuditCommand($event->command);
            }
        });

        Event::listen(MigrationsEnded::class, static function (): void {
            if (config('database.default') === 'mysql' || config('database.connections.migration') !== null) {
                try {
                    Artisan::call('audit:grants', ['--force' => true]);
                } catch (\Throwable) {
                    // Ignore if connection or schema not yet initialized
                }
            }
        });

        Gate::policy(VirtualMachine::class, VirtualMachinePolicy::class);
        Gate::policy(SshKey::class, SshKeyPolicy::class);
        Gate::define('vps.plans.manage', static fn (User $user): bool => $user->hasRole('admin'));
        Gate::define('vps.plan_change.manage', static fn (User $user): bool => $user->hasRole('admin'));
        Gate::define('vps.plan_change.request', static fn (User $user): bool => true);
        Gate::define('viewApiDocs', static function (?User $user = null): bool {
            if (app()->environment('local', 'testing')) {
                return true;
            }

            if ((bool) config('scramble.allow_public', true)) {
                return true;
            }

            $resolvedUser = $user ?? request()->user('sanctum');

            return $resolvedUser instanceof User && $resolvedUser->hasRole('admin');
        });

        Event::listen(Lockout::class, AuditLockoutListener::class);
        Event::listen(StateChanged::class, VmStateChangedListener::class);
        Event::listen(StateChanged::class, SnapshotStateChangedListener::class);
        Event::listen(StateChanged::class, HostStateChangedListener::class);

        // Configure named rate limiter for authentication endpoints
        RateLimiter::for('auth-login', static function (Request $request): Limit {
            $email = strtolower(Cast::string($request->input('email', '')));
            $ip = Cast::string($request->ip());

            return Limit::perMinute(5)
                ->by($email.'|'.$ip)
                ->response(static function (Request $request, array $headers): JsonResponse {
                    event(new Lockout($request));

                    $retryAfter = Cast::int($headers['Retry-After'] ?? 60, 60);

                    return response()->json([
                        'message' => __('passwords.throttled', ['seconds' => $retryAfter]),
                    ], 429, $headers);
                });
        });

        RateLimiter::for('auth-register', static function (Request $request): Limit {
            return Limit::perHour(5)->by(Cast::string($request->ip()));
        });

        // Configure dual per-account and per-IP rate limiters for 2FA verification
        RateLimiter::for('two-factor-verify', static function (Request $request): array {
            $ip = Cast::string($request->ip());
            $accountKey = 'anon';
            $user = $request->user();

            if ($user instanceof User) {
                $accountKey = 'user:'.$user->id;
            } elseif ($request->hasSession()) {
                $challengeId = Cast::stringOrNull($request->session()->get(PendingLoginChallengeStore::SESSION_KEY));
                $challenge = app(PendingLoginChallengeStore::class)->get($challengeId);
                if ($challenge !== null) {
                    $accountKey = 'user:'.$challenge['user_id'];
                }
            }

            $onLimit = static function (string $scope) use ($user): \Closure {
                return static function (Request $request, array $headers) use ($scope, $user): JsonResponse {
                    $targetUser = $user instanceof User ? $user : null;
                    app(TwoFactorAuditRecorder::class)->throttled($targetUser, null, 'verify', $scope);
                    $retryAfter = Cast::int($headers['Retry-After'] ?? 60, 60);

                    return response()->json([
                        'message' => __('messages.two_factor.throttled', ['seconds' => $retryAfter]),
                        'code' => 'two_factor_throttled',
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                };
            };

            return [
                Limit::perMinutes(10, 5)->by('2fa:verify:'.$accountKey)->response($onLimit('account')),
                Limit::perMinutes(10, 20)->by('2fa:verify:ip:'.$ip)->response($onLimit('ip')),
            ];
        });

        // Configure dual per-account and per-IP rate limiters for 2FA email code sending
        RateLimiter::for('two-factor-email-send', static function (Request $request): array {
            $ip = Cast::string($request->ip());
            $accountKey = 'anon';
            $user = $request->user();

            if ($user instanceof User) {
                $accountKey = 'user:'.$user->id;
            } elseif ($request->hasSession()) {
                $challengeId = Cast::stringOrNull($request->session()->get(PendingLoginChallengeStore::SESSION_KEY));
                $challenge = app(PendingLoginChallengeStore::class)->get($challengeId);
                if ($challenge !== null) {
                    $accountKey = 'user:'.$challenge['user_id'];
                }
            }

            $onLimit = static function (string $scope) use ($user): \Closure {
                return static function (Request $request, array $headers) use ($scope, $user): JsonResponse {
                    $targetUser = $user instanceof User ? $user : null;
                    app(TwoFactorAuditRecorder::class)->throttled($targetUser, null, 'email_send', $scope);
                    $retryAfter = Cast::int($headers['Retry-After'] ?? 60, 60);

                    return response()->json([
                        'message' => __('messages.two_factor.throttled', ['seconds' => $retryAfter]),
                        'code' => 'two_factor_throttled',
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                };
            };

            return [
                Limit::perMinutes(15, 5)->by('2fa:mail:'.$accountKey)->response($onLimit('account')),
                Limit::perMinutes(15, 15)->by('2fa:mail:ip:'.$ip)->response($onLimit('ip')),
            ];
        });

        // Configure named rate limiter for workload lifecycle actions
        RateLimiter::for('vm-actions', static function (Request $request): Limit {
            /** @var User|null $user */
            $user = $request->user();

            // Administrators are never throttled during system operations
            if ($user !== null && $user->hasRole('admin')) {
                return Limit::none();
            }

            $maxAttempts = Cast::int(config('app.rate_limits.vm_actions', 10), 10);
            $decayMinutes = Cast::int(config('app.rate_limits.vm_actions_decay_minutes', 1), 1);

            // Isolate rate limiting per tenant ID, service token ID, or IP fallback
            $serviceToken = $request->attributes->get('service_token');
            $key = match (true) {
                $user !== null => 'user:'.$user->id,
                $serviceToken instanceof ServiceToken => 'service_token:'.$serviceToken->id,
                default => 'ip:'.$request->ip(),
            };

            return Limit::perMinutes($decayMinutes, $maxAttempts)
                ->by($key)
                ->response(static function (Request $request, array $headers): JsonResponse {
                    $retryAfter = Cast::int($headers['Retry-After'] ?? 60, 60);

                    return response()->json([
                        'message' => __('messages.vm.rate_limit_exceeded', ['seconds' => $retryAfter]),
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                });
        });

        // Configure named rate limiter for per-instance post-creation password resets (5/hour/instance)
        RateLimiter::for('vm-access-password-reset', static function (Request $request): Limit {
            $vm = $request->route('virtualMachine');
            $vmKey = $vm instanceof VirtualMachine ? (string) $vm->id : Cast::string($vm);

            return Limit::perHour(5)
                ->by('vm:'.$vmKey)
                ->response(static function (Request $request, array $headers): JsonResponse {
                    $retryAfter = Cast::int($headers['Retry-After'] ?? 60, 60);

                    return response()->json([
                        'message' => __('messages.vm.rate_limit_exceeded', ['seconds' => $retryAfter]),
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                });
        });

        // Configure named rate limiter for workload telemetry queries (NFR-6)
        RateLimiter::for('vm-metrics', static function (Request $request): Limit {
            /** @var User|null $user */
            $user = $request->user();
            $serviceToken = $request->attributes->get('service_token');
            $maxAttempts = max(1, Cast::int(config('metrics.rate_limit_per_minute', 60), 60));
            $key = match (true) {
                $user !== null => 'metrics:user:'.$user->id,
                $serviceToken instanceof ServiceToken => 'metrics:service_token:'.$serviceToken->id,
                default => 'metrics:ip:'.Cast::string($request->ip()),
            };

            return Limit::perMinute($maxAttempts)
                ->by($key)
                ->response(static function (Request $request, array $headers): JsonResponse {
                    $retryAfter = Cast::int($headers['Retry-After'] ?? 60, 60);

                    return response()->json([
                        'message' => __('messages.vm.rate_limit_exceeded', ['seconds' => $retryAfter]),
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                });
        });

        // Configure named rate limiter for plan change preview and target listing endpoints
        RateLimiter::for('plan-change-preview', static function (Request $request): Limit {
            /** @var User|null $user */
            $user = $request->user();

            if ($user !== null && $user->hasRole('admin')) {
                return Limit::none();
            }

            $maxAttempts = max(1, Cast::int(config('app.rate_limits.plan_change_preview', 30), 30));
            $serviceToken = $request->attributes->get('service_token');
            $key = match (true) {
                $user !== null => 'plan-change-preview:user:'.$user->id,
                $serviceToken instanceof ServiceToken => 'plan-change-preview:service_token:'.$serviceToken->id,
                default => 'plan-change-preview:ip:'.Cast::string($request->ip()),
            };

            return Limit::perMinute($maxAttempts)
                ->by($key)
                ->response(static function (Request $request, array $headers): JsonResponse {
                    $retryAfter = Cast::int($headers['Retry-After'] ?? 60, 60);

                    return response()->json([
                        'message' => __('messages.vm.rate_limit_exceeded', ['seconds' => $retryAfter]),
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                });
        });

        // Configure per-token rate limiter for external ServiceToken API requests
        RateLimiter::for('service-token-api', static function (Request $request): Limit {
            $serviceToken = $request->attributes->get('service_token');
            $maxAttempts = $serviceToken instanceof ServiceToken
                ? max(1, $serviceToken->rate_limit_per_minute)
                : 60;
            $key = $serviceToken instanceof ServiceToken
                ? 'service_token:'.$serviceToken->id
                : 'service_token:ip:'.Cast::string($request->ip());

            return Limit::perMinute($maxAttempts)
                ->by($key)
                ->response(static function (Request $request, array $headers): JsonResponse {
                    $retryAfter = Cast::int($headers['Retry-After'] ?? 60, 60);

                    return response()->json([
                        'message' => 'Service token rate limit exceeded.',
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                });
        });

        // Password reset links must point to the web frontend, not the API host
        ResetPassword::createUrlUsing(
            static function (mixed $notifiable, string $token): string {
                $base = SystemSetting::getFrontendUrl();
                $email = $notifiable instanceof CanResetPassword
                    ? $notifiable->getEmailForPasswordReset()
                    : '';

                return $base.'/reset-password?'.http_build_query([
                    'token' => $token,
                    'email' => $email,
                ]);
            }
        );

        // Email verification links must point to the web frontend, not the API host
        VerifyEmail::createUrlUsing(
            static function (mixed $notifiable): string {
                $base = SystemSetting::getFrontendUrl();
                $id = $notifiable instanceof User ? Cast::string($notifiable->getKey()) : '';
                $hash = $notifiable instanceof User ? sha1($notifiable->getEmailForVerification()) : '';
                $expires = Cast::string(now()->addHours(24)->timestamp);
                $appKey = Cast::string(config('app.key'));
                $signature = hash_hmac('sha256', "verify:{$id}:{$hash}:{$expires}", $appKey);

                return $base.'/verify-email?'.http_build_query([
                    'id' => $id,
                    'hash' => $hash,
                    'expires' => $expires,
                    'signature' => $signature,
                ]);
            }
        );

        try {
            if (Schema::hasTable('system_settings')) {
                /** @var SystemOverviewService $overviewService */
                $overviewService = $this->app->make(SystemOverviewService::class);
                $overviewService->applyMailConfig();
            }
        } catch (\Throwable) {
            // Silently ignore if database connection or migrations are not yet ready
        }
    }
}
