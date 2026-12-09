<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Models\ServiceToken;
use App\Support\Cast;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware authenticating incoming requests bearing a service token (`Bearer srv_<secret>`).
 */
final class AuthenticateServiceToken
{
    private const string TOKEN_PREFIX = 'srv_';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        $bearerToken = $request->bearerToken() ?? '';

        if (! str_starts_with($bearerToken, self::TOKEN_PREFIX)) {
            if ($mode === 'required') {
                $this->recordFailedAuth($request, null, 'missing_or_invalid_scheme');

                return $this->unauthenticated();
            }

            return $next($request);
        }

        $ipKey = 'service-token-auth-failed:'.Cast::string($request->ip(), 'unknown');
        if (RateLimiter::tooManyAttempts($ipKey, 30)) {
            return response()->json([
                'message' => 'Too many failed authentication attempts.',
                'retry_after' => RateLimiter::availableIn($ipKey),
            ], 429, ['Retry-After' => (string) RateLimiter::availableIn($ipKey)]);
        }

        $secret = substr($bearerToken, strlen(self::TOKEN_PREFIX));
        if ($secret === '') {
            RateLimiter::hit($ipKey, 60);
            $this->recordFailedAuth($request, self::TOKEN_PREFIX, 'empty_secret');

            return $this->unauthenticated();
        }

        $hash = hash('sha256', $secret);

        /** @var ServiceToken|null $token */
        $token = ServiceToken::query()->where('token_hash', $hash)->first();

        if (! $token instanceof ServiceToken || ! hash_equals($token->token_hash, $hash) || ! $token->isValid()) {
            RateLimiter::hit($ipKey, 60);

            $reason = ! $token instanceof ServiceToken
                ? 'not_found'
                : ($token->isRevoked() ? 'revoked' : 'expired');

            $prefix = $token instanceof ServiceToken && $token->token_prefix !== null
                ? $token->token_prefix
                : self::TOKEN_PREFIX.substr($secret, 0, 8);

            $this->recordFailedAuth($request, $prefix, $reason, $token);

            return $this->unauthenticated();
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subSeconds(60))) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('service_token', $token);
        app()->instance(ServiceToken::class, $token);

        if (app()->bound(AuditContext::class)) {
            /** @var AuditContext $auditContext */
            $auditContext = app(AuditContext::class);
            $auditContext->forServiceToken($token);
        }

        return $next($request);
    }

    private function recordFailedAuth(
        Request $request,
        ?string $tokenPrefix,
        string $reason,
        ?ServiceToken $token = null,
    ): void {
        if (! app()->bound(AuditLogger::class)) {
            return;
        }

        $ip = Cast::string($request->ip(), 'unknown');
        $dedupeKey = 'audit:srv_auth_fail:'.sha1($ip.'|'.($tokenPrefix ?? 'none').'|'.$reason);

        if (! Cache::add($dedupeKey, true, 60)) {
            return;
        }

        app(AuditLogger::class)->recordIndependent(new AuditEntry(
            action: AuditAction::ServiceTokenAuthFailed,
            outcome: AuditOutcome::Denied,
            subject: $token,
            visibility: 'admin',
            context: array_filter([
                'reason' => $reason,
                'token_prefix' => $tokenPrefix,
                'path' => $request->path(),
            ], static fn (mixed $v): bool => $v !== null),
            actorType: 'system',
            actorId: $token?->id,
            actorLabel: $token instanceof ServiceToken
                ? 'service_token:'.$token->name
                : 'service_token:unauthenticated',
        ));
    }

    private function unauthenticated(): Response
    {
        return response()->json(['message' => 'Unauthenticated.'], 401);
    }
}
