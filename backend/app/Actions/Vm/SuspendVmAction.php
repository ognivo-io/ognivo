<?php

declare(strict_types=1);

namespace App\Actions\Vm;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Vm\SuspendVmDTO;
use App\Enums\SuspensionSource;
use App\Enums\Vm\VmLockScope;
use App\Jobs\EnforceVmSuspensionJob;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use App\Services\ConsoleTicketService;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Running;
use App\States\Vm\Suspended;
use App\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * Apply a scoped policy lock to a virtual machine, close active consoles, and enforce stop asynchronously.
 */
final readonly class SuspendVmAction
{
    public function __construct(
        private AuditLogger $auditLogger,
        private ConsoleTicketService $consoleTicketService,
    ) {}

    public function handle(VirtualMachine $vm, SuspendVmDTO $dto): VirtualMachine
    {
        $this->guardNotDeleted($vm);

        $scope = $this->resolveScope($dto->source);
        $enforcedAsync = false;

        /** @var VirtualMachine $lockedVm */
        $lockedVm = DB::transaction(function () use ($vm, $dto, $scope, &$enforcedAsync): VirtualMachine {
            /** @var VirtualMachine $fresh */
            $fresh = VirtualMachine::query()->whereKey($vm->id)->lockForUpdate()->firstOrFail();

            $this->guardNotDeleted($fresh);

            $previousStatus = (string) $fresh->status;
            $enforcedAsync = $fresh->status->equals(Running::class, Suspended::class);

            VmLock::query()->updateOrCreate(
                [
                    'virtual_machine_id' => $fresh->id,
                    'scope' => $scope->value,
                ],
                [
                    'reason' => $dto->reason,
                    'note' => $dto->note,
                    'created_by_id' => $dto->actorId,
                    'created_by_source' => $dto->source,
                ],
            );

            $this->recordAudit($fresh, $dto, $scope, $previousStatus, $enforcedAsync);

            return $fresh;
        });

        $lockedVm->load('locks');
        $lockedVm->broadcastSuspensionDelta();
        $this->consoleTicketService->closeAllSessionsForVm($lockedVm, 'vm_suspended');

        if ($enforcedAsync) {
            EnforceVmSuspensionJob::dispatch($lockedVm->id, $dto->force)->afterCommit();
        }

        return $lockedVm;
    }

    private function resolveScope(SuspensionSource $source): VmLockScope
    {
        return match ($source) {
            SuspensionSource::External => VmLockScope::External,
            SuspensionSource::Admin, SuspensionSource::System => VmLockScope::Admin,
        };
    }

    private function guardNotDeleted(VirtualMachine $vm): void
    {
        if (! $vm->status->equals(Deleted::class, Deleting::class)) {
            return;
        }

        abort(response()->json([
            'message' => Cast::string(__('messages.vm.cannot_suspend_deleted')),
            'code' => 'VM_DELETED',
        ], 409));
    }

    private function recordAudit(
        VirtualMachine $vm,
        SuspendVmDTO $dto,
        VmLockScope $scope,
        string $previousStatus,
        bool $enforcedAsync,
    ): void {
        $hasNote = $dto->note !== null && $dto->note !== '';

        $context = [
            'scope' => $scope->value,
            'reason' => $dto->reason->value,
            'source' => $dto->source->value,
            'force' => $dto->force,
            'previous_status' => $previousStatus,
            'enforced_async' => $enforcedAsync,
        ];

        if ($hasNote) {
            $context['note'] = $dto->note;
        }

        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::VmAdminSuspended,
            outcome: AuditOutcome::Success,
            subject: $vm,
            tenantUserId: $vm->user_id,
            visibility: 'tenant',
            context: $context,
        ));
    }
}
