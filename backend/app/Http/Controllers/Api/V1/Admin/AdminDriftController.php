<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\DriftSeverity;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResolveDriftRequest;
use App\Http\Resources\DriftReportResource;
use App\Models\DriftReport;
use App\Models\User;
use App\Models\VpsPlanChange;
use App\Services\Drift\DriftManagementService;
use App\States\VpsPlanChange\ReconciliationRequired;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Controller managing infrastructure state drift reports for administrators.
 */
#[Prefix('admin')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class AdminDriftController extends Controller
{
    public function __construct(
        private readonly DriftManagementService $driftManagementService,
    ) {}

    /**
     * List state drift reports with optional filters and severity-first sorting.
     */
    #[Get('drift', name: 'admin.drift')]
    public function index(Request $request): JsonResponse
    {
        $query = DriftReport::query()
            ->with([
                'host:id,name,endpoint_url,status',
                'virtualMachine:id,name,status,user_id,resources_held,cpu_cores,ram_mb,disk_gb,ipv4_address,ipv6_address',
                'storageVolume:id,label,incus_name,incus_project,content_type,size_gb,status,user_id,host_storage_pool_id,resources_held,error',
            ]);

        if ($request->filled('host_id')) {
            $query->where('host_id', $request->integer('host_id'));
        }

        if ($request->filled('kind')) {
            $query->where('kind', $request->string('kind')->value());
        }

        if ($request->filled('vm_id')) {
            $query->where('virtual_machine_id', $request->integer('vm_id'));
        }

        if ($request->filled('severity')) {
            $severity = DriftSeverity::tryFrom($request->string('severity')->value());
            if ($severity !== null) {
                $query->whereIn('kind', DriftSeverity::kindsForSeverity($severity));
            }
        }

        $status = $request->input('status', 'unresolved');
        if ($status === 'unresolved') {
            $query->whereNull('resolved_at');
        } elseif ($status === 'resolved') {
            $query->whereNotNull('resolved_at');
        }

        $criticalKinds = DriftSeverity::kindsForSeverity(DriftSeverity::Critical);

        $query->orderByRaw(
            "CASE WHEN kind IN ('orphan_instance', 'cleanup_failed', 'missing_in_db', 'orphan_volume', 'volume_missing_on_host') THEN 0 WHEN kind IN ('resource_mismatch', 'missing_on_host', 'pool_mismatch', 'volume_missing_in_db', 'volume_attachment_mismatch') THEN 1 ELSE 2 END ASC",
        )->orderByDesc('id');

        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $paginated = $query->paginate($perPage);

        /** @var EloquentCollection<int, DriftReport> $items */
        $items = $paginated->getCollection();
        $this->attachActivePlanChangeIds($items);

        $unresolvedCount = DriftReport::query()->whereNull('resolved_at')->count();
        $criticalCount = DriftReport::query()
            ->whereNull('resolved_at')
            ->whereIn('kind', $criticalKinds)
            ->count();

        return response()->json([
            'data' => DriftReportResource::collection($items)->resolve($request),
            'meta' => [
                'unresolved_count' => $unresolvedCount,
                'critical_count' => $criticalCount,
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    /**
     * Retrieve notification badge counters for unresolved and critical drifts.
     */
    #[Get('drift/badge', name: 'admin.drift.badge')]
    public function badge(): JsonResponse
    {
        $unresolvedCount = DriftReport::query()->whereNull('resolved_at')->count();
        $criticalCount = DriftReport::query()
            ->whereNull('resolved_at')
            ->whereIn('kind', DriftSeverity::kindsForSeverity(DriftSeverity::Critical))
            ->count();

        return response()->json([
            'count' => $unresolvedCount,
            'critical_count' => $criticalCount,
        ]);
    }

    /**
     * Re-check a single drift report live against its target hypervisor host.
     */
    #[Post('drift/{id}/recheck', name: 'admin.drift.recheck', middleware: ['throttle:vm-actions'])]
    public function recheck(Request $request, int $id): JsonResponse
    {
        /** @var DriftReport $drift */
        $drift = DriftReport::query()->findOrFail($id);
        /** @var User $admin */
        $admin = $request->user();

        $result = $this->driftManagementService->recheck($drift, $admin);
        $this->attachActivePlanChangeIds(new EloquentCollection([$result['drift']]));

        return response()->json([
            'outcome' => $result['outcome'],
            'message' => $result['message'],
            'drift' => (new DriftReportResource($result['drift']))->resolve($request),
        ]);
    }

    /**
     * Synchronize VM status from live hypervisor state for an open state_mismatch drift.
     */
    #[Post('drift/{id}/sync-state', name: 'admin.drift.sync-state', middleware: ['throttle:vm-actions'])]
    public function syncState(Request $request, int $id): JsonResponse
    {
        /** @var DriftReport $drift */
        $drift = DriftReport::query()->findOrFail($id);
        /** @var User $admin */
        $admin = $request->user();

        $result = $this->driftManagementService->syncState($drift, $admin);
        $this->attachActivePlanChangeIds(new EloquentCollection([$result['drift']]));

        return response()->json([
            'outcome' => $result['outcome'],
            'message' => $result['message'],
            'drift' => (new DriftReportResource($result['drift']))->resolve($request),
        ]);
    }

    /**
     * Manually dismiss a drift report with a mandatory reason and audit entry.
     */
    #[Post('drift/{id}/resolve', name: 'admin.drift.resolve')]
    public function resolve(ResolveDriftRequest $request, int $id): JsonResponse
    {
        /** @var DriftReport $drift */
        $drift = DriftReport::query()->findOrFail($id);
        /** @var User $admin */
        $admin = $request->user();

        $resolved = $this->driftManagementService->resolveManually($drift, $admin, $request->reason());
        $this->attachActivePlanChangeIds(new EloquentCollection([$resolved]));

        return response()->json([
            'message' => 'Drift report marked as resolved.',
            'drift' => (new DriftReportResource($resolved))->resolve($request),
        ]);
    }

    /**
     * @param  EloquentCollection<int, DriftReport>  $drifts
     */
    private function attachActivePlanChangeIds(EloquentCollection $drifts): void
    {
        $vmIds = $drifts
            ->filter(static fn (DriftReport $d): bool => $d->kind === 'resource_mismatch' && $d->virtual_machine_id !== null)
            ->pluck('virtual_machine_id')
            ->unique()
            ->values()
            ->all();

        if ($vmIds === []) {
            return;
        }

        /** @var array<int, int> $planChangeByVmId */
        $planChangeByVmId = VpsPlanChange::query()
            ->whereIn('virtual_machine_id', $vmIds)
            ->where('status', ReconciliationRequired::$name)
            ->orderByDesc('id')
            ->get(['id', 'virtual_machine_id'])
            ->unique('virtual_machine_id')
            ->pluck('id', 'virtual_machine_id')
            ->all();

        foreach ($drifts as $drift) {
            if ($drift->kind === 'resource_mismatch' && $drift->virtual_machine_id !== null) {
                $drift->setAttribute('active_plan_change_id', $planChangeByVmId[$drift->virtual_machine_id] ?? null);
            }
        }
    }
}
