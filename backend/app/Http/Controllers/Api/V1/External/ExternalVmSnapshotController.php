<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vm\CreateSnapshotRequest;
use App\Http\Resources\VmSnapshotResource;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Queries\Vm\ListVmSnapshotsQuery;
use App\Services\VmSnapshotService;
use Illuminate\Http\JsonResponse;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Virtual machine snapshot management endpoints for external billing integrations.
 */
#[Prefix('external/vms')]
#[Middleware(['service_token:required', 'throttle:service-token-api'])]
final class ExternalVmSnapshotController extends Controller
{
    public function __construct(
        private readonly VmSnapshotService $snapshotService,
        private readonly ListVmSnapshotsQuery $listSnapshots,
    ) {}

    /**
     * List snapshots for a virtual machine.
     */
    #[Get('{virtualMachine}/snapshots', name: 'external.vms.snapshots.index', middleware: ['token.ability:snapshots:read'])]
    public function index(VirtualMachine $virtualMachine): JsonResponse
    {
        return response()->json([
            'data' => VmSnapshotResource::collection($this->listSnapshots->handle($virtualMachine)),
        ]);
    }

    /**
     * Create a manual snapshot for a virtual machine.
     */
    #[Post('{virtualMachine}/snapshots', name: 'external.vms.snapshots.store', middleware: ['token.ability:snapshots:write', 'throttle:vm-actions'])]
    public function store(CreateSnapshotRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $snapshot = $this->snapshotService->create($virtualMachine, $request->toDTO()->name);

        return response()->json([
            'data' => new VmSnapshotResource($snapshot),
        ], 202);
    }

    /**
     * Restore a virtual machine snapshot.
     */
    #[Post('{virtualMachine}/snapshots/{snapshot}/restore', name: 'external.vms.snapshots.restore', middleware: ['token.ability:snapshots:write', 'throttle:vm-actions'])]
    public function restore(VirtualMachine $virtualMachine, VmSnapshot $snapshot): JsonResponse
    {
        $this->assertSnapshotOwnership($virtualMachine, $snapshot);

        $restored = $this->snapshotService->restore($virtualMachine, $snapshot);

        return response()->json([
            'data' => new VmSnapshotResource($restored),
        ], 202);
    }

    /**
     * Delete a virtual machine snapshot.
     */
    #[Delete('{virtualMachine}/snapshots/{snapshot}', name: 'external.vms.snapshots.destroy', middleware: ['token.ability:snapshots:write'])]
    public function destroy(VirtualMachine $virtualMachine, VmSnapshot $snapshot): JsonResponse
    {
        $this->assertSnapshotOwnership($virtualMachine, $snapshot);

        $this->snapshotService->delete($virtualMachine, $snapshot);

        return response()->json([
            'message' => 'Snapshot deletion scheduled.',
        ], 202);
    }

    private function assertSnapshotOwnership(VirtualMachine $virtualMachine, VmSnapshot $snapshot): void
    {
        abort_if($snapshot->virtual_machine_id !== $virtualMachine->id, 404);
    }
}
