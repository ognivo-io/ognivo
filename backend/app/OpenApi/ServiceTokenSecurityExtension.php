<?php

declare(strict_types=1);

namespace App\OpenApi;

use App\Support\Cast;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response as OpenApiResponse;
use Dedoc\Scramble\Support\RouteInfo;
use Override;

/**
 * Scramble OperationExtension documenting required ServiceToken abilities and standard error responses.
 */
final class ServiceTokenSecurityExtension extends OperationExtension
{
    #[Override]
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $middlewares = $routeInfo->route->gatherMiddleware();

        /** @var list<string> $abilities */
        $abilities = [];
        $hasServiceToken = false;

        foreach ($middlewares as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if (str_starts_with($middleware, 'service_token')) {
                $hasServiceToken = true;
            }

            if (str_starts_with($middleware, 'token.ability:')) {
                $raw = substr($middleware, strlen('token.ability:'));
                foreach (explode(',', $raw) as $ability) {
                    $trimmed = trim($ability);
                    if ($trimmed !== '') {
                        $abilities[] = $trimmed;
                    }
                }
            }
        }

        if (! $hasServiceToken) {
            return;
        }

        if ($abilities !== []) {
            $scopeBadge = '**Required Token Ability:** `'.implode('`, `', array_unique($abilities)).'`';
            $existingDescription = trim($operation->description);
            $operation->description($existingDescription !== '' ? $existingDescription."\n\n".$scopeBadge : $scopeBadge);
        }

        /** @var list<string> $existingCodes */
        $existingCodes = [];
        foreach ($operation->responses ?? [] as $response) {
            if ($response instanceof OpenApiResponse) {
                $existingCodes[] = Cast::string($response->code);
            }
        }

        foreach ([
            401 => 'Unauthenticated (missing, invalid, expired, or revoked Bearer ServiceToken).',
            403 => 'Forbidden (ServiceToken lacks the required TokenAbility scope).',
            429 => 'Too Many Requests (per-token rate limit exceeded; see Retry-After header).',
        ] as $code => $description) {
            if (! in_array((string) $code, $existingCodes, true)) {
                $operation->addResponse(OpenApiResponse::make($code)->setDescription($description));
            }
        }
    }
}
