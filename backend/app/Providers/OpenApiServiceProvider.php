<?php

declare(strict_types=1);

namespace App\Providers;

use App\OpenApi\ServiceTokenSecurityExtension;
use Dedoc\Scramble\Configuration\OperationTransformers;
use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;
use Dedoc\Scramble\OpenApiVersion;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Routing\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the isolated Scramble OpenAPI specification for external billing integrations.
 */
final class OpenApiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Scramble::registerApi('external', [
            'api_path' => 'api/v1/external',
            'export_path' => 'external-api.json',
            'openapi_version' => OpenApiVersion::V3_1,
            'info' => [
                'title' => 'Ognivo External Integration API',
                'version' => (string) config('scramble.info.version', '1.0.0'),
                'description' => 'Stateless REST API for external billing and orchestration systems (FOSSBilling, WHMCS). Authenticate with `Authorization: Bearer srv_<secret>` using scoped ServiceTokens created in the Ognivo Admin UI (`/integrations`).',
            ],
            'middleware' => [
                'web',
                RestrictedDocsAccess::class,
            ],
            'extensions' => [
                ServiceTokenSecurityExtension::class,
            ],
            'security_strategy' => [
                MiddlewareAuthSecurityStrategy::class,
                [
                    'middleware' => ['service_token', 'service_token:*'],
                    'scheme' => SecurityScheme::http('bearer', 'srv_token')->as('service_token'),
                ],
            ],
        ])->routes(static function (Route $route): bool {
            return str_starts_with($route->uri(), 'api/v1/external');
        });

        Scramble::registerUiRoute('docs/external-api', api: 'external');
        Scramble::registerJsonSpecificationRoute('docs/external-api.json', api: 'external');
    }
}
