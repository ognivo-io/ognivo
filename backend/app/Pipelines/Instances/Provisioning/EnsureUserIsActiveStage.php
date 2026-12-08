<?php

declare(strict_types=1);

namespace App\Pipelines\Instances\Provisioning;

use App\States\User\Active as UserActive;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * Ensures the requesting user account is active before provisioning proceeds.
 */
final readonly class EnsureUserIsActiveStage
{
    /**
     * @param  Closure(ProvisioningContext): mixed  $next
     */
    public function handle(ProvisioningContext $context, Closure $next): mixed
    {
        if (! $context->user->status->equals(UserActive::class)) {
            throw ValidationException::withMessages([
                'user' => [__($context->user->status->inactiveMessageKey())],
            ]);
        }

        return $next($context);
    }
}
