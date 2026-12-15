<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Models\ServiceToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware verifying that the authenticated ServiceToken grants all required abilities.
 */
final class EnsureServiceTokenAbility
{
    public function __construct(
        private ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $token = $request->attributes->get('service_token');
        if (! $token instanceof ServiceToken) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $missing = [];
        foreach ($abilities as $ability) {
            if (! $token->hasAbility($ability)) {
                $missing[] = $ability;
            }
        }

        if ($missing !== []) {
            $logger = $this->auditLogger ??= app(AuditLogger::class);
            $logger->recordIndependent(new AuditEntry(
                action: AuditAction::ServiceTokenAbilityDenied,
                outcome: AuditOutcome::Denied,
                subject: $token,
                visibility: 'admin',
                context: [
                    'required_abilities' => $abilities,
                    'missing_abilities' => $missing,
                    'token_prefix' => $token->token_prefix,
                    'path' => $request->path(),
                ],
                actorType: 'system',
                actorId: $token->id,
                actorLabel: 'service_token:'.$token->name,
            ));

            return response()->json([
                'message' => 'Forbidden. The service token lacks the required ability.',
            ], 403);
        }

        return $next($request);
    }
}
