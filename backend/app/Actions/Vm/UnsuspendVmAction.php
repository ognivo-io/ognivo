<?php

declare(strict_types=1);

namespace App\Actions\Vm;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\SuspensionSource;
use App\Enums\Vm\VmLockScope;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lift scoped policy locks from a virtual machine without starting it automatically.
 */
final readonly class UnsuspendVmAction
{
    public function __construct(
        private AuditLogger $auditLogger,
    ) {}

    public function handle(
        VirtualMachine $vm,
        SuspensionSource $source,
        ?User $actor = null,
        ?string $targetScope = null,
    ): VirtualMachine {
        $removedAny = false;

        /** @var VirtualMachine $unlockedVm */
        $unlockedVm = DB::transaction(function () use ($vm, $source, $actor, $targetScope, &$removedAny): VirtualMachine {
            /** @var VirtualMachine $fresh */
            $fresh = VirtualMachine::query()->whereKey($vm->id)->lockForUpdate()->firstOrFail();

            /** @var Collection<int, VmLock> $existingLocks */
            $existingLocks = $fresh->locks()->get();

            if ($existingLocks->isEmpty()) {
                return $fresh;
            }

            $scopesToDelete = $this->resolveScopesToDelete($source, $targetScope);
            $matched = $existingLocks->filter(
                static fn (VmLock $lock): bool => in_array($lock->scope->value, $scopesToDelete, true),
            );

            if ($matched->isEmpty()) {
                $this->guardExternalMissingOwnLock($source);

                return $fresh;
            }

            $removedScopes = array_values($matched->toBase()->map(static fn (VmLock $lock): string => $lock->scope->value)->all());
            $previousReasons = array_values($matched->toBase()->map(static fn (VmLock $lock): string => $lock->reason->value)->all());

            VmLock::query()
                ->where('virtual_machine_id', $fresh->id)
                ->whereIn('scope', $removedScopes)
                ->delete();

            /** @var list<string> $remainingScopes */
            $remainingScopes = array_values(
                $existingLocks
                    ->reject(static fn (VmLock $lock): bool => in_array($lock->scope->value, $removedScopes, true))
                    ->toBase()
                    ->map(static fn (VmLock $lock): string => $lock->scope->value)
                    ->all(),
            );

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::VmAdminUnsuspended,
                outcome: AuditOutcome::Success,
                subject: $fresh,
                tenantUserId: $fresh->user_id,
                actorId: $actor?->id,
                visibility: 'tenant',
                context: [
                    'removed_scopes' => $removedScopes,
                    'remaining_scopes' => $remainingScopes,
                    'previous_reason' => $previousReasons[0] ?? null,
                    'actor_source' => $source->value,
                ],
            ));

            $removedAny = true;

            return $fresh;
        });

        $unlockedVm->load('locks');

        if ($removedAny) {
            $unlockedVm->broadcastSuspensionDelta();
        }

        return $unlockedVm;
    }

    /**
     * @return list<string>
     */
    private function resolveScopesToDelete(SuspensionSource $source, ?string $targetScope): array
    {
        if ($source === SuspensionSource::External) {
            return [VmLockScope::External->value];
        }

        $effective = $targetScope ?? VmLockScope::Admin->value;

        return match ($effective) {
            'all' => [VmLockScope::Admin->value, VmLockScope::External->value],
            VmLockScope::External->value => [VmLockScope::External->value],
            default => [VmLockScope::Admin->value],
        };
    }

    private function guardExternalMissingOwnLock(SuspensionSource $source): void
    {
        if ($source !== SuspensionSource::External) {
            return;
        }

        abort(response()->json([
            'message' => Cast::string(__('messages.vm.admin_lock_override_forbidden')),
            'code' => 'ADMIN_LOCK_OVERRIDE_FORBIDDEN',
        ], 403));
    }
}
