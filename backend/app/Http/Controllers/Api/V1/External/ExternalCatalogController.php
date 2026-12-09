<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\Http\Controllers\Controller;
use App\Models\HostNode;
use App\Models\Image;
use App\Models\IpPool;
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
        $images = Image::query()
            ->where('enabled', true)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $images,
        ]);
    }

    /**
     * List compute host capacity summaries without exposing TLS certificates or credentials.
     */
    #[Get('hosts', name: 'external.hosts.index', middleware: ['token.ability:hosts:read'])]
    public function hosts(): JsonResponse
    {
        $hosts = HostNode::query()
            ->select(['id', 'name', 'status', 'cpu_cores', 'ram_mb', 'disk_gb'])
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $hosts,
        ]);
    }

    /**
     * List configured IP pools and subnet metadata.
     */
    #[Get('ips', name: 'external.ips.index', middleware: ['token.ability:ips:read'])]
    public function ips(): JsonResponse
    {
        $pools = IpPool::query()
            ->select(['id', 'name', 'version', 'cidr', 'gateway', 'host_id'])
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $pools,
        ]);
    }
}
