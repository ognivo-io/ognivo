<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\Exceptions\MetricsStoreUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vm\VmMetricsRequest;
use App\Models\VirtualMachine;
use App\Queries\Vm\GetCachedVmMetricsQuery;
use App\Services\Metrics\VmMetricsConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Virtual machine telemetry metrics endpoint for external billing integrations.
 */
#[Prefix('external/vms')]
#[Middleware(['service_token:required', 'throttle:service-token-api'])]
final class ExternalVmMetricsController extends Controller
{
    public function __construct(
        private readonly VmMetricsConfigService $metricsConfig,
        private readonly GetCachedVmMetricsQuery $cachedMetricsQuery,
    ) {}

    /**
     * Retrieve historical telemetry metrics for a virtual machine.
     */
    #[Get('{virtualMachine}/metrics', name: 'external.vms.metrics', middleware: ['token.ability:metrics:read', 'throttle:vm-metrics'])]
    public function show(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        if (! $this->metricsConfig->isEnabled()) {
            return response()->json([
                'message' => 'Instance metrics collection and viewing are currently disabled.',
                'code' => 'metrics_disabled',
            ], 503);
        }

        $validated = VmMetricsRequest::validateQuery($request, $this->metricsConfig);

        try {
            $payload = $this->cachedMetricsQuery->handle(
                $virtualMachine,
                $validated['range'],
                $validated['metrics'],
                $validated['max_points'],
            );
        } catch (MetricsStoreUnavailableException) {
            return response()->json([
                'message' => 'Instance metrics storage is temporarily unavailable.',
                'code' => 'metrics_store_unavailable',
            ], 503)->withHeaders([
                'Cache-Control' => 'no-store',
            ]);
        }

        return response()->json($payload);
    }
}
