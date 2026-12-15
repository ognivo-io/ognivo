<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\Http\Controllers\Controller;
use App\Queries\Catalog\ListEnabledImagesQuery;
use App\Queries\Catalog\ListExternalHostsQuery;
use App\Queries\Catalog\ListExternalIpPoolsQuery;
use App\Services\Vps\VpsPlanCatalogService;
use Illuminate\Http\JsonResponse;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Read-only catalog endpoints exposed to authenticated external billing integrations.
 */
#[Prefix('external')]
#[Middleware(['service_token:required', 'throttle:service-token-api'])]
final class ExternalCatalogController extends Controller
{
    public function __construct(
        private readonly VpsPlanCatalogService $planCatalog,
        private readonly ListEnabledImagesQuery $listEnabledImages,
        private readonly ListExternalHostsQuery $listExternalHosts,
        private readonly ListExternalIpPoolsQuery $listExternalIpPools,
    ) {}

    /**
     * List published VPS plans and their active versions.
     */
    #[Get('plans', name: 'external.plans.index', middleware: ['token.ability:plans:read'])]
    public function plans(): JsonResponse
    {
        return response()->json([
            'data' => $this->planCatalog->listPublishedPlans(),
        ]);
    }

    /**
     * List enabled OS images available for provisioning.
     */
    #[Get('images', name: 'external.images.index', middleware: ['token.ability:images:read'])]
    public function images(): JsonResponse
    {
        return response()->json([
            'data' => $this->listEnabledImages->handle(),
        ]);
    }

    /**
     * List compute host capacity summaries without exposing TLS certificates or credentials.
     */
    #[Get('hosts', name: 'external.hosts.index', middleware: ['token.ability:hosts:read'])]
    public function hosts(): JsonResponse
    {
        return response()->json([
            'data' => $this->listExternalHosts->handle(),
        ]);
    }

    /**
     * List configured IP pools and subnet metadata.
     */
    #[Get('ips', name: 'external.ips.index', middleware: ['token.ability:ips:read'])]
    public function ips(): JsonResponse
    {
        return response()->json([
            'data' => $this->listExternalIpPools->handle(),
        ]);
    }
}
