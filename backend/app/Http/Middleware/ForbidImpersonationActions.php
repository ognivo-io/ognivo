<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Models\StorageVolume;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ForbidImpersonationActions
{
    public function __construct(
        private AuditLogger $auditLogger,
        private AuditContext $auditContext,
    ) {}

    /**
     * Handle an incoming request and forbid sensitive actions during impersonation.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        $impersonatorId = $this->auditContext->getImpersonatorId()
            ?? $this->auditContext->impersonatorIdFromRequest($request);

        if ($impersonatorId === null || $user === null) {
            return $next($request);
        }

        // 1. Password changes
        if (($request->is('api/v1/me') || $request->is('api/v1/user/password') || $request->is('api/v1/reset-password')) && $request->filled('password')) {
            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::AuthPasswordChanged,
                outcome: AuditOutcome::Denied,
                subject: $user,
                tenantUserId: $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'tenant',
                context: [
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Changing password is forbidden while impersonating.');
        }

        // 2. Email changes
        if ($request->is('api/v1/me') && $request->filled('email')) {
            $newEmail = $request->string('email')->trim()->value();
            if (strcasecmp($user->email, $newEmail) !== 0) {
                $this->auditLogger->recordIndependent(new AuditEntry(
                    action: AuditAction::AuthEmailChanged,
                    outcome: AuditOutcome::Denied,
                    subject: $user,
                    tenantUserId: $user->id,
                    impersonatorId: $impersonatorId,
                    visibility: 'tenant',
                    context: [
                        'reason' => 'forbidden_while_impersonating',
                    ],
                ));

                abort(403, 'Changing email is forbidden while impersonating.');
            }
        }

        // 3. Console ticket issuing
        if ($request->is('api/v1/vms/*/console-ticket')
            || $request->is('api/v1/vms/*/console/ticket')
            || ($request->is('api/v1/vms/*/console') && $request->isMethod('POST'))
            || $request->input('action') === 'console.ticket') {
            $vm = $request->route('virtualMachine');
            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::VmActionDenied,
                outcome: AuditOutcome::Denied,
                subject: $vm instanceof VirtualMachine ? $vm : $user,
                tenantUserId: $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'tenant',
                context: [
                    'action' => 'console.ticket',
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Issuing console tickets is forbidden while impersonating.');
        }

        // 4. Deleting the account
        if ($request->isMethod('DELETE') && ($request->is('api/v1/me') || $request->is('api/v1/admin/users*') || $request->is('api/v1/users*'))) {
            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::UserDeleted,
                outcome: AuditOutcome::Denied,
                subject: $user,
                tenantUserId: $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'tenant',
                context: [
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Deleting accounts is forbidden while impersonating.');
        }

        // 5. Plan-based VM provisioning
        if ($request->isMethod('POST') && $request->is('api/v1/vms') && $request->input('vps_plan_id') !== null) {
            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::VmActionDenied,
                outcome: AuditOutcome::Denied,
                subject: $user,
                tenantUserId: $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'tenant',
                context: [
                    'action' => 'vm.create',
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Provisioning virtual machines from a plan is forbidden while impersonating.');
        }

        // 6. VPS plan change request and cancellation
        if ($request->isMethod('POST') && (
            $request->is('api/v1/vms/*/plan-change')
            || $request->is('api/v1/vms/*/plan-changes/*/cancel')
        )) {
            $vm = $request->route('vm');
            $isCancel = $request->is('api/v1/vms/*/plan-changes/*/cancel');

            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::VpsPlanChangeDenied,
                outcome: AuditOutcome::Denied,
                subject: $vm instanceof VirtualMachine ? $vm : $user,
                tenantUserId: $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'tenant',
                context: [
                    'action' => $isCancel ? 'vps.plan_change.cancel' : 'vps.plan_change.request',
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Changing or cancelling VPS plans is forbidden while impersonating.');
        }

        // 7. Two-factor authentication reads and mutations
        if ($request->is('api/v1/me/two-factor') || $request->is('api/v1/me/two-factor/*')) {
            app(TwoFactorAuditRecorder::class)->deniedWhileImpersonating($user, $request->path());

            abort(403, 'Two-factor authentication cannot be viewed or modified while impersonating.');
        }

        // 8. Admin explicit deletion confirmation
        if ($request->isMethod('POST') && $request->is('api/v1/admin/vms/*/confirm-deletion')) {
            $vm = $request->route('virtualMachine');
            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::VmActionDenied,
                outcome: AuditOutcome::Denied,
                subject: $vm instanceof VirtualMachine ? $vm : $user,
                tenantUserId: $vm instanceof VirtualMachine ? $vm->user_id : $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'tenant',
                context: [
                    'action' => 'vm.confirm_deletion',
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Confirming virtual machine deletion is forbidden while impersonating.');
        }

        if ($request->isMethod('POST') && $request->is('api/v1/admin/volumes/*/confirm-deletion')) {
            $volume = $request->route('volume');
            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::VmActionDenied,
                outcome: AuditOutcome::Denied,
                subject: $volume instanceof StorageVolume ? $volume : $user,
                tenantUserId: $volume instanceof StorageVolume ? $volume->user_id : $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'tenant',
                context: [
                    'action' => 'storage.volume.confirm_deletion',
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Confirming storage volume deletion is forbidden while impersonating.');
        }

        // 9. Admin drift remediation actions
        if ($request->isMethod('POST') && (
            $request->is('api/v1/admin/drift/*/recheck')
            || $request->is('api/v1/admin/drift/*/sync-state')
            || $request->is('api/v1/admin/drift/*/resolve')
        )) {
            $action = match (true) {
                $request->is('api/v1/admin/drift/*/recheck') => 'drift.recheck',
                $request->is('api/v1/admin/drift/*/sync-state') => 'drift.sync_state',
                default => 'drift.resolve',
            };

            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::VmActionDenied,
                outcome: AuditOutcome::Denied,
                subject: $user,
                tenantUserId: $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'admin',
                context: [
                    'action' => $action,
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Drift remediation actions are forbidden while impersonating.');
        }

        // 10. Admin VM suspension lock/unlock and user status mutations
        if ($request->isMethod('POST') && (
            $request->is('api/v1/admin/vms/*/suspend')
            || $request->is('api/v1/admin/vms/*/unsuspend')
        )) {
            $vm = $request->route('virtualMachine');
            $isSuspend = $request->is('api/v1/admin/vms/*/suspend');

            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::VmActionDenied,
                outcome: AuditOutcome::Denied,
                subject: $vm instanceof VirtualMachine ? $vm : $user,
                tenantUserId: $vm instanceof VirtualMachine ? $vm->user_id : $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'admin',
                context: [
                    'action' => $isSuspend ? 'vm.admin_suspend' : 'vm.admin_unsuspend',
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Administrative VM suspension actions are forbidden while impersonating.');
        }

        if ($request->isMethod('POST') && $request->is('api/v1/admin/users/*/status')) {
            $targetUser = $request->route('user');

            $this->auditLogger->recordIndependent(new AuditEntry(
                action: AuditAction::UserStatusChanged,
                outcome: AuditOutcome::Denied,
                subject: $targetUser instanceof User ? $targetUser : $user,
                tenantUserId: $targetUser instanceof User ? $targetUser->id : $user->id,
                impersonatorId: $impersonatorId,
                visibility: 'admin',
                context: [
                    'action' => 'user.status_update',
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Updating user account status is forbidden while impersonating.');
        }

        return $next($request);
    }
}
