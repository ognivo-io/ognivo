<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Vm\ProvisionInstanceAction;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Vm\VmFilterDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vm\CreateVmRequest;
use App\Http\Requests\Vm\VmActionRequest;
use App\Http\Resources\VirtualMachineResource;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\ConsoleTicketService;
use App\Services\HostCapacityGuard;
use App\Services\HostSelector;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\VmLifecycleService;
use App\Support\Cast;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Controller managing Virtual Machine lifecycle operations, actions, and console sessions.
 */
#[Prefix('vms')]
#[Middleware(['auth:sanctum', 'active'])]
final class VirtualMachineController extends Controller
{
    public function __construct(
        private readonly ProvisionInstanceAction $provisionInstanceAction,
        private readonly HypervisorManager $hypervisorManager,
        private readonly VmLifecycleService $lifecycleService,
        private ?ConsoleTicketService $consoleTicketService = null,
        private readonly ?AuditLogger $auditLogger = null,
    ) {
        $this->consoleTicketService = $consoleTicketService ?? app(ConsoleTicketService::class);
    }

    private function ticketService(): ConsoleTicketService
    {
        return $this->consoleTicketService ??= app(ConsoleTicketService::class);
    }

    private function logger(): AuditLogger
    {
        return $this->auditLogger ?? app(AuditLogger::class);
    }

    /**
     * List virtual machines for the authenticated user (or all with filters if admin).
     */
    #[Get('', name: 'vms.index')]
    #[QueryParameter('user_id', type: 'int')]
    #[QueryParameter('host_id', type: 'int')]
    #[QueryParameter('per_page', type: 'int', default: 10)]
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();
        $isAdmin = $user->hasRole('admin');
        $filter = VmFilterDTO::fromRequest($request, $isAdmin);

        $query = VirtualMachine::with([
            'host',
            'primaryAllocation.pool',
            'ipv4Allocation.pool',
            'ipv6Allocation.pool',
            'user:id,name,email',
            'image',
        ]);

        if (! $isAdmin) {
            $query->where('user_id', $user->id);
        } elseif ($filter->userId !== null) {
            $query->where('user_id', $filter->userId);
        }

        if ($isAdmin) {
            $query->withCount(['driftReports as unresolved_drifts_count' => fn (Builder $q): Builder => $q->whereNull('resolved_at')]);
        }

        if ($filter->hostId !== null) {
            $query->where('host_id', $filter->hostId);
        }

        if ($filter->status !== null) {
            $status = $filter->status;
            if ($status === 'deleted') {
                $query->where('status', 'deleted');
            } elseif (in_array($status, ['active', 'inactive', 'pending'], true)) {
                $query->whereHas('user', fn (Builder $uq): Builder => $uq->where('status', $status))
                    ->where('status', '!=', 'deleted');
            } else {
                $query->where('status', $status);
            }
        } else {
            $query->where('status', '!=', 'deleted');
        }

        if ($filter->instanceType !== null) {
            $query->where('instance_type', $filter->instanceType);
        }

        if ($filter->search !== null) {
            $search = $filter->search;
            $query->where(function (Builder $q) use ($search): void {
                $q->where('name', 'like', "%$search%")
                    ->orWhere('incus_project', 'like', "%$search%")
                    ->orWhere('ipv4_address', 'like', "%$search%")
                    ->orWhereHas('user', function (Builder $uq) use ($search): void {
                        $uq->where('name', 'like', "%$search%")
                            ->orWhere('email', 'like', "%$search%");
                    });
            });
        }

        $vms = $query->latest()->paginate($filter->perPage);

        if ($user->hasRole('admin')) {
            /** @var list<int> $hostIds */
            $hostIds = $vms->getCollection()
                ->pluck('host_id')
                ->filter()
                ->unique()
                ->map(fn (mixed $id): int => Cast::int($id))
                ->values()
                ->all();

            if ($hostIds !== []) {
                $guard = app(HostCapacityGuard::class);
                $usages = $guard->getCommittedUsageForHostIds($hostIds);

                foreach ($vms->getCollection() as $vm) {
                    if ($vm->relationLoaded('host') && $vm->host !== null) {
                        $hostId = Cast::int($vm->host->id);
                        $vm->host->setAttribute(
                            'precomputed_committed_usage',
                            $usages[$hostId] ?? ['cpu' => 0, 'ram' => 0, 'disk' => 0]
                        );
                    }
                }
            }
        }

        /** @var array<int, list<int>> $familiesByHostId */
        $familiesByHostId = [];
        $hostSelector = app(HostSelector::class);

        foreach ($vms->getCollection() as $vm) {
            if ($vm->relationLoaded('host') && $vm->host !== null) {
                $hostId = Cast::int($vm->host->id);
                if (! array_key_exists($hostId, $familiesByHostId)) {
                    $familiesByHostId[$hostId] = $hostSelector->availableIpFamilies($vm->host);
                }
                $vm->host->setAttribute('precomputed_ip_families_available', $familiesByHostId[$hostId]);
            }
        }

        return VirtualMachineResource::collection($vms)->additional([
            'current_page' => $vms->currentPage(),
            'last_page' => $vms->lastPage(),
            'per_page' => $vms->perPage(),
            'total' => $vms->total(),
        ]);
    }

    /**
     * Provision a new virtual machine or container under quota constraints.
     */
    #[Post('', name: 'vms.store', middleware: ['throttle:vm-actions', 'idempotency:redact=generated_password'])]
    public function store(CreateVmRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $provisioned = $this->provisionInstanceAction->handle($user, $request->toDTO());

        $payload = [
            'message' => __('messages.vm.provisioning_initiated'),
            'virtual_machine' => new VirtualMachineResource($provisioned->instance),
        ];

        if ($provisioned->generatedPassword !== null) {
            $payload['generated_password'] = $provisioned->generatedPassword;

            return response()->json($payload, 202)->header('Cache-Control', 'no-store');
        }

        return response()->json($payload, 202);
    }

    /**
     * Retrieve details for a specific virtual machine.
     */
    #[Get('{virtualMachine}', name: 'vms.show')]
    public function show(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        Gate::authorize('view', $virtualMachine);

        $virtualMachine->load([
            'host',
            'primaryAllocation.pool',
            'ipv4Allocation.pool',
            'ipv6Allocation.pool',
            'user',
        ]);

        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null && $user->hasRole('admin')) {
            $virtualMachine->loadCount(['driftReports as unresolved_drifts_count' => fn (Builder $q): Builder => $q->whereNull('resolved_at')]);
        }

        return response()->json(new VirtualMachineResource($virtualMachine));
    }

    /**
     * Dispatch lifecycle actions (start, stop, restart, delete, reinstall).
     */
    #[Post('{virtualMachine}/action', name: 'vms.action', middleware: ['throttle:vm-actions', 'idempotency:redact=generated_password'])]
    public function action(VmActionRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $dto = $request->toDTO();
        /** @var User|null $user */
        $user = $request->user();

        $generatedPassword = $this->lifecycleService->handleActionRequestWithResult(
            $virtualMachine,
            $dto->action,
            $dto->force,
            $user,
            $dto->osImage,
            $dto->cloudInit,
            $dto,
        );

        $freshVm = $virtualMachine->fresh(['sshKeys']) ?? $virtualMachine;
        $payload = [
            'message' => __('messages.vm.action_executed', ['action' => $dto->action]),
            'virtual_machine' => new VirtualMachineResource($freshVm),
        ];

        if ($generatedPassword !== null) {
            $payload['generated_password'] = $generatedPassword;

            return response()->json($payload)->header('Cache-Control', 'no-store');
        }

        return response()->json($payload);
    }

    /**
     * Retrieve the text boot log buffer from the hypervisor.
     */
    #[Get('{virtualMachine}/console-log', name: 'vms.console_log', middleware: ['throttle:6,1'])]
    public function consoleLog(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        Gate::authorize('viewConsole', $virtualMachine);

        $driver = $this->hypervisorManager->driverForVm($virtualMachine);
        $output = $driver->getInstanceConsoleLog($virtualMachine);

        // Enforce 50 KB cap
        if (strlen($output) > 51200) {
            $output = substr($output, -51200);
        }

        $userId = (int) ($request->user()?->id ?? 0);
        $bytesReturned = strlen($output);

        Log::info('console.log.viewed', [
            'user_id' => $userId,
            'virtual_machine_id' => $virtualMachine->id,
            'bytes_returned' => $bytesReturned,
        ]);

        $this->logger()->record(new AuditEntry(
            action: AuditAction::VmActionRequested,
            outcome: AuditOutcome::Success,
            subject: $virtualMachine,
            tenantUserId: $virtualMachine->user_id,
            visibility: 'tenant',
            context: [
                'action' => 'console_log.viewed',
                'virtual_machine_id' => $virtualMachine->id,
                'bytes_returned' => $bytesReturned,
            ],
        ));

        return response()->json([
            'virtual_machine_id' => $virtualMachine->id,
            'name' => $virtualMachine->name,
            'output' => $output,
        ]);
    }

    /**
     * Fallback for GET request on console route to return 404 Not Found.
     */
    #[Get('{virtualMachine}/console', name: 'vms.console_get')]
    public function consoleGet(): never
    {
        abort(404);
    }

    /**
     * Issue an interactive console session and ticket for the virtual machine.
     */
    #[Post('{virtualMachine}/console', name: 'vms.console', middleware: ['throttle:6,1'])]
    public function console(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => 'Session required.'], 401);
        }

        $loginAt = $request->session()->get('login_at');
        if (! is_int($loginAt) && ! is_numeric($loginAt)) {
            return response()->json(['message' => 'Session required.'], 401);
        }

        $rawType = $request->input('type');
        $type = is_string($rawType) && $rawType !== '' ? $rawType : 'console';
        if (! in_array($type, ['console', 'vga'], true)) {
            return response()->json(['message' => 'Invalid console type. Supported types: console, vga.'], 422);
        }

        if ($virtualMachine->instance_type->isContainer() && $type === 'vga') {
            return response()->json(['message' => 'Containers do not support graphical VGA console.'], 422);
        }

        $rawDriver = $request->input('driver');
        $driver = is_string($rawDriver) && $rawDriver !== '' ? $rawDriver : null;
        if ($driver !== null && ! in_array($driver, ['auto', 'exec', 'console'], true)) {
            return response()->json(['message' => 'Invalid driver. Supported drivers: auto, exec, console.'], 422);
        }

        $cols = Cast::int($request->input('cols') ?? $request->input('width'), 80);
        $rows = Cast::int($request->input('rows') ?? $request->input('height'), 24);

        $sessionExpiresAt = (int) $loginAt + (max(1, Cast::int(config('session.absolute_lifetime', 1440), 1440)) * 60);

        $session = $this->ticketService()->issueTicket(
            $virtualMachine,
            $request->user(),
            $type,
            $cols,
            $rows,
            $driver,
            $sessionExpiresAt,
        );

        return response()->json($session->toArray());
    }

    /**
     * Close an active interactive console or exec terminal session.
     */
    #[Delete('{virtualMachine}/console/{sessionId}', name: 'vms.console.close')]
    public function closeConsole(Request $request, VirtualMachine $virtualMachine, string $sessionId): JsonResponse
    {
        Gate::authorize('viewConsole', $virtualMachine);

        $rawReason = $request->input('reason');
        $reason = is_string($rawReason) && $rawReason !== '' ? $rawReason : 'client_disconnect';

        $closed = $this->ticketService()->closeSession(
            $virtualMachine,
            $sessionId,
            $request->user(),
            $reason
        );

        return response()->json(['closed' => $closed]);
    }
}
