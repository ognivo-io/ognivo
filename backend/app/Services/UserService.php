<?php

declare(strict_types=1);

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\User\CreateUserDTO;
use App\DTO\User\UpdateUserDTO;
use App\Enums\SuspensionSource;
use App\Enums\User\UserStatusReason;
use App\Enums\Vm\VmLockScope;
use App\Enums\Vm\VmSuspensionReason;
use App\Jobs\DeleteUserWorkloadsJob;
use App\Jobs\EnforceVmSuspensionJob;
use App\Models\QuotaGroup;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\States\User\Active;
use App\States\User\Deleting;
use App\States\User\Suspended;
use App\States\User\UserState;
use App\States\Vm\Deleted as VmDeleted;
use App\States\Vm\Running as VmRunning;
use App\States\Vm\Suspended as VmSuspended;
use App\Support\Cast;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Service encapsulating tenant user account lifecycle, role administration, and quota enforcement.
 */
final class UserService
{
    public function __construct(
        private readonly HypervisorManager $hypervisorManager,
        private readonly ?AuditLogger $auditLogger = null,
        private readonly ?AuthService $authService = null,
        private readonly ?ConsoleTicketService $consoleTicketService = null,
    ) {}

    private function consoleTickets(): ConsoleTicketService
    {
        return $this->consoleTicketService ?? app(ConsoleTicketService::class);
    }

    private function logger(): AuditLogger
    {
        return $this->auditLogger ?? app(AuditLogger::class);
    }

    private function auth(): AuthService
    {
        return $this->authService ?? app(AuthService::class);
    }

    /**
     * Relation count definitions excluding deleted workloads.
     *
     * @return array<int|string, mixed>
     */
    public static function workloadCountRelations(): array
    {
        return [
            'virtualMachines' => static function (Builder $query): Builder {
                /** @var Builder<VirtualMachine> $typedQuery */
                $typedQuery = $query;

                return $typedQuery->where('status', '!=', VmDeleted::$name);
            },
            'ipAllocations',
        ];
    }

    /**
     * Build the query for tenant users with workload counts and quota relations, optionally filtered.
     *
     * @param  array{user_id?: int|null, host_id?: int|null, status?: string|null, search?: string|null}  $filters
     * @return Builder<User>
     */
    private function buildUsersQuery(array $filters = []): Builder
    {
        /** @var Builder<User> $query */
        $query = User::with(['roles:id,name', 'quota', 'quotaGroup', 'activeTwoFactorMethod'])
            ->withCount(self::workloadCountRelations());

        if (isset($filters['user_id'])) {
            $query->where('id', $filters['user_id']);
        }

        if (isset($filters['host_id'])) {
            $hostId = $filters['host_id'];
            $query->where(function (Builder $q) use ($hostId): void {
                $q->whereHas('virtualMachines', fn (Builder $vq): Builder => $vq->where('host_id', $hostId)->consumingResources())
                    ->orWhereHas('ipAllocations', fn (Builder $iq): Builder => $iq->whereHas('pool', fn (Builder $pq): Builder => $pq->where('host_id', $hostId)));
            });
        }

        if (isset($filters['status']) && $filters['status'] !== '') {
            $status = $filters['status'];
            if (in_array($status, UserState::values(), true)) {
                $query->where('status', $status);
            } else {
                $query->whereHas('virtualMachines', fn (Builder $vq): Builder => $vq->where('status', $status));
            }
        }

        if (isset($filters['search']) && $filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(function (Builder $q) use ($search): void {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhereHas('virtualMachines', function (Builder $vq) use ($search): void {
                        $vq->where('ipv4_address', 'like', "%{$search}%")
                            ->orWhere('ipv6_address', 'like', "%{$search}%")
                            ->orWhere('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('ipAllocations', fn (Builder $iq): Builder => $iq->where('ip_string', 'like', "%{$search}%"));
            });
        }

        return $query->orderBy('email');
    }

    /**
     * List all tenant users with workload counts and quota relations, optionally filtered.
     *
     * @param  array{user_id?: int|null, host_id?: int|null, status?: string|null, search?: string|null}  $filters
     * @return Collection<int, User>
     */
    public function listAll(array $filters = []): Collection
    {
        return $this->buildUsersQuery($filters)->get();
    }

    /**
     * Paginate tenant users with workload counts and quota relations, optionally filtered.
     *
     * @param  array{user_id?: int|null, host_id?: int|null, status?: string|null, search?: string|null}  $filters
     * @return LengthAwarePaginator<int, User>
     */
    public function paginateAll(array $filters = [], int $perPage = 10): LengthAwarePaginator
    {
        return $this->buildUsersQuery($filters)->paginate($perPage);
    }

    /**
     * Create a new tenant user with associated role and quota specifications.
     */
    public function create(CreateUserDTO $dto): User
    {
        return DB::transaction(function () use ($dto): User {
            /** @var QuotaGroup|null $targetGroup */
            $targetGroup = null;
            if ($dto->quotaGroupId !== null) {
                $targetGroup = QuotaGroup::find($dto->quotaGroupId);
            }

            /** @var User $user */
            $user = User::create([
                'name' => $dto->name,
                'email' => $dto->email,
                'status' => $dto->status,
                ...$this->auth()->generateCredentials($dto->password),
                'quota_group_id' => $targetGroup?->id,
            ]);

            $role = Role::firstOrCreate(['name' => $dto->role, 'guard_name' => 'web']);
            $user->assignRole($role);

            if ($targetGroup !== null) {
                UserQuota::create([
                    'user_id' => $user->id,
                    'quota_group_id' => $targetGroup->id,
                    'max_vms' => $targetGroup->max_vms,
                    'max_cpu_cores' => $targetGroup->max_cpu_cores,
                    'max_ram_mb' => $targetGroup->max_ram_mb,
                    'max_storage_gb' => $targetGroup->max_storage_gb,
                    'max_volumes' => $targetGroup->max_volumes,
                    'max_volume_storage_gb' => $targetGroup->max_volume_storage_gb,
                    'max_ips' => $targetGroup->max_ips,
                    'max_snapshots' => $targetGroup->max_snapshots ?? 3,
                ]);
            } else {
                $customQuota = $dto->quota?->toArray() ?? [];
                $defaultQuota = SystemSetting::getDefaultQuota();

                UserQuota::create([
                    'user_id' => $user->id,
                    'quota_group_id' => null,
                    'max_vms' => $customQuota['max_vms'] ?? $defaultQuota['max_vms'],
                    'max_cpu_cores' => $customQuota['max_cpu_cores'] ?? $defaultQuota['max_cpu_cores'],
                    'max_ram_mb' => $customQuota['max_ram_mb'] ?? $defaultQuota['max_ram_mb'],
                    'max_storage_gb' => $customQuota['max_storage_gb'] ?? $defaultQuota['max_storage_gb'],
                    'max_volumes' => $customQuota['max_volumes'] ?? $defaultQuota['max_volumes'],
                    'max_volume_storage_gb' => $customQuota['max_volume_storage_gb'] ?? $defaultQuota['max_volume_storage_gb'],
                    'max_ips' => $customQuota['max_ips'] ?? $defaultQuota['max_ips'],
                    'max_snapshots' => $customQuota['max_snapshots'] ?? $defaultQuota['max_snapshots'],
                ]);
            }

            $this->logger()->record(new AuditEntry(
                action: AuditAction::UserCreated,
                outcome: AuditOutcome::Success,
                subject: $user,
                tenantUserId: $user->id,
                visibility: 'tenant',
                context: [
                    'role' => $dto->role,
                    'status' => $dto->status,
                    'quota_group_id' => $user->quota_group_id,
                ],
                pii: [
                    'name' => $user->name,
                    'email' => $user->email,
                ],
            ));

            return $user->fresh(['roles', 'quota', 'quotaGroup']) ?? $user;
        });
    }

    /**
     * Update an existing user account and synchronize role, status, or quota boundaries.
     */
    public function update(
        User $user,
        UpdateUserDTO $dto,
        ?User $admin = null,
        SuspensionSource $source = SuspensionSource::Admin,
    ): User {
        $actingAdmin = $admin ?? ($source === SuspensionSource::Admin && auth()->user() instanceof User ? auth()->user() : null);

        // Guard 1: An admin cannot change their own role
        if ($actingAdmin !== null && $actingAdmin->id === $user->id && ! $user->hasRole($dto->role)) {
            $msg = __('messages.admin.cannot_demote_self');
            abort(422, is_string($msg) ? $msg : 'You cannot change your own role.');
        }

        // Guard 2: An admin cannot suspend or deactivate their own account
        if ($actingAdmin !== null && $actingAdmin->id === $user->id && $dto->status !== null && $dto->status !== Active::$name) {
            $msg = __('messages.admin.cannot_suspend_self');
            abort(422, is_string($msg) ? $msg : 'Cannot suspend your own account.');
        }

        // Guard 3: An admin cannot demote or deactivate the last remaining active admin
        $removingAdminRole = $user->hasRole('admin') && $dto->role !== 'admin';
        $deactivatingAdmin = $user->hasRole('admin') && $dto->status !== null && $dto->status !== Active::$name;
        if (($removingAdminRole || $deactivatingAdmin) && $user->status->equals(Active::class)) {
            $activeAdminsCount = User::role('admin')->where('status', Active::$name)->count();
            if ($activeAdminsCount <= 1) {
                $msg = __('messages.admin.cannot_demote_last_admin');
                abort(422, is_string($msg) ? $msg : 'Cannot remove the administrator role from the last remaining active administrator.');
            }
        }

        $firstRole = $user->roles->first();
        /** @var string|null $oldRole */
        $oldRole = $firstRole !== null && isset($firstRole->name) && is_string($firstRole->name) ? $firstRole->name : null;
        $oldStatus = $user->status->getValue();
        $statusChanged = $dto->status !== null && $dto->status !== $oldStatus;
        $targetStateClass = $statusChanged ? $this->resolveAllowedTransitionTarget($user, $dto->status) : null;

        if ($targetStateClass !== null) {
            $this->guardExternalStatusOverride($user, $source);
        }

        /** @var array{all_ids: list<int>, running_ids: list<int>} $lockedVms */
        $lockedVms = ['all_ids' => [], 'running_ids' => []];
        /** @var list<int> $unlockedVmIds */
        $unlockedVmIds = [];

        $updatedUser = DB::transaction(function () use ($user, $dto, $oldRole, $oldStatus, $targetStateClass, $actingAdmin, $source, &$lockedVms, &$unlockedVmIds): User {
            $roleChanged = ! $user->hasRole($dto->role);
            $passwordChanged = $dto->password !== null && $dto->password !== '';
            $statusChangedToNonActive = $targetStateClass !== null && $targetStateClass !== Active::class;

            if ($roleChanged) {
                $user->originalRole = $oldRole;
                $user->syncRoles([$dto->role]);
            }

            $emailChanged = strcasecmp($user->email, $dto->email) !== 0;
            $user->name = $dto->name;
            $user->email = $dto->email;

            if ($emailChanged) {
                app(EmailCodeDriver::class)->invalidateAll($user);
            }

            if ($dto->hasQuotaGroupId) {
                $user->quota_group_id = $dto->quotaGroupId;
            }

            if ($passwordChanged) {
                $this->auth()->applyPassword($user, $dto->password);
            }

            if ($targetStateClass !== null) {
                $this->applyStatusMetadata($user, $targetStateClass, $actingAdmin, $source, $dto->statusReason, $dto->statusNote);
                $user->status->transitionTo($targetStateClass);
            } else {
                $user->save();
            }

            if (! $roleChanged) {
                $user->syncRoles([$dto->role]);
            }

            if ($roleChanged) {
                $this->logger()->record(new AuditEntry(
                    action: AuditAction::UserRoleChanged,
                    outcome: AuditOutcome::Success,
                    subject: $user,
                    tenantUserId: $user->id,
                    visibility: 'tenant',
                    context: [
                        'old_role' => $oldRole,
                        'new_role' => $dto->role,
                    ],
                ));
            }

            if ($targetStateClass !== null) {
                $newStatus = $targetStateClass::getMorphClass();
                $this->recordStatusChanged($user, $oldStatus, $newStatus, $dto->statusReason, $dto->statusNote, $source);

                if ($statusChangedToNonActive) {
                    $user->bumpSessionVersion();
                }

                if ($targetStateClass === Suspended::class) {
                    $lockedVms = $this->lockEligibleUserVms($user, $actingAdmin, $source);
                }

                if ($targetStateClass === Active::class) {
                    $unlockedVmIds = $this->unlockAccountSuspendedUserVms($user);
                }
            }

            // Revoke all tokens when status changes to anything other than active, password changed, or roles change
            if ($statusChangedToNonActive || $passwordChanged || $roleChanged) {
                $reason = $statusChangedToNonActive ? 'status' : ($passwordChanged ? 'password' : 'role');
                $this->revokeUserTokens($user, $reason);
            }

            /** @var QuotaGroup|null $targetGroup */
            $targetGroup = $user->quota_group_id !== null ? QuotaGroup::find($user->quota_group_id) : null;

            if ($targetGroup !== null) {
                $user->quota()->updateOrCreate(
                    ['user_id' => $user->id],
                    [
                        'quota_group_id' => $targetGroup->id,
                        'max_vms' => $targetGroup->max_vms,
                        'max_cpu_cores' => $targetGroup->max_cpu_cores,
                        'max_ram_mb' => $targetGroup->max_ram_mb,
                        'max_storage_gb' => $targetGroup->max_storage_gb,
                        'max_volumes' => $targetGroup->max_volumes,
                        'max_volume_storage_gb' => $targetGroup->max_volume_storage_gb,
                        'max_ips' => $targetGroup->max_ips,
                        'max_snapshots' => $targetGroup->max_snapshots ?? 3,
                    ]
                );
            } else {
                $customQuota = $dto->quota?->toArray() ?? [];
                $defaultQuota = SystemSetting::getDefaultQuota();

                $userQuota = $user->quota;
                $quotaData = [
                    'quota_group_id' => null,
                    'max_vms' => $customQuota['max_vms'] ?? ($userQuota !== null ? $userQuota->max_vms : $defaultQuota['max_vms']),
                    'max_cpu_cores' => $customQuota['max_cpu_cores'] ?? ($userQuota !== null ? $userQuota->max_cpu_cores : $defaultQuota['max_cpu_cores']),
                    'max_ram_mb' => $customQuota['max_ram_mb'] ?? ($userQuota !== null ? $userQuota->max_ram_mb : $defaultQuota['max_ram_mb']),
                    'max_storage_gb' => $customQuota['max_storage_gb'] ?? ($userQuota !== null ? $userQuota->max_storage_gb : $defaultQuota['max_storage_gb']),
                    'max_volumes' => $customQuota['max_volumes'] ?? ($userQuota !== null ? $userQuota->max_volumes : $defaultQuota['max_volumes']),
                    'max_volume_storage_gb' => $customQuota['max_volume_storage_gb'] ?? ($userQuota !== null ? $userQuota->max_volume_storage_gb : $defaultQuota['max_volume_storage_gb']),
                    'max_ips' => $customQuota['max_ips'] ?? ($userQuota !== null ? $userQuota->max_ips : $defaultQuota['max_ips']),
                    'max_snapshots' => $customQuota['max_snapshots'] ?? ($userQuota !== null && $userQuota->max_snapshots !== null ? $userQuota->max_snapshots : $defaultQuota['max_snapshots']),
                ];

                $user->quota()->updateOrCreate(['user_id' => $user->id], $quotaData);
            }

            return $user->fresh(['roles', 'quota', 'quotaGroup']) ?? $user;
        });

        if ($lockedVms['all_ids'] !== []) {
            $this->enforceLockedUserVms($lockedVms['all_ids'], $lockedVms['running_ids']);
        }

        if ($unlockedVmIds !== []) {
            $this->broadcastSuspensionDeltasForVmIds($unlockedVmIds);
        }

        return $updatedUser;
    }

    /**
     * Update only the status of a user account and lock/enforce workloads if suspended.
     */
    public function updateStatus(
        ?User $admin,
        User $user,
        string $status,
        ?UserStatusReason $reason = null,
        ?string $note = null,
        SuspensionSource $source = SuspensionSource::Admin,
    ): User {
        if ($admin !== null && $admin->id === $user->id && $status !== Active::$name) {
            $msg = __('messages.admin.cannot_suspend_self');
            abort(422, is_string($msg) ? $msg : 'Cannot suspend your own account.');
        }

        if ($user->hasRole('admin') && $user->status->equals(Active::class) && $status !== Active::$name) {
            $activeAdminsCount = User::role('admin')->where('status', Active::$name)->count();
            if ($activeAdminsCount <= 1) {
                $msg = __('messages.admin.cannot_demote_last_admin');
                abort(422, is_string($msg) ? $msg : 'Cannot deactivate the last remaining active administrator.');
            }
        }

        if ($user->status->getValue() === $status) {
            return $user->fresh(['roles', 'quota', 'quotaGroup']) ?? $user;
        }

        $targetStateClass = $this->resolveAllowedTransitionTarget($user, $status);
        $this->guardExternalStatusOverride($user, $source);

        /** @var array{all_ids: list<int>, running_ids: list<int>, unlocked_ids: list<int>} $affectedVms */
        $affectedVms = ['all_ids' => [], 'running_ids' => [], 'unlocked_ids' => []];

        $updatedUser = DB::transaction(function () use ($user, $targetStateClass, $admin, $source, $reason, $note, &$affectedVms): User {
            /** @var User $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->guardExternalStatusOverride($lockedUser, $source);

            $affectedVms = $this->applyStatusTransition($lockedUser, $targetStateClass, $admin, $source, $reason, $note);

            return $lockedUser->fresh(['roles', 'quota', 'quotaGroup']) ?? $lockedUser;
        });

        if ($affectedVms['all_ids'] !== []) {
            $this->enforceLockedUserVms($affectedVms['all_ids'], $affectedVms['running_ids']);
        }

        if ($affectedVms['unlocked_ids'] !== []) {
            $this->broadcastSuspensionDeltasForVmIds($affectedVms['unlocked_ids']);
        }

        return $updatedUser;
    }

    /**
     * Delete a tenant user and safely unbind associated cloud assets.
     */
    public function delete(?User $admin, User $user): void
    {
        $auditContext = app(AuditContext::class);
        $isImpersonated = $auditContext->getImpersonatorId() !== null;

        if ($isImpersonated) {
            $this->logger()->recordIndependent(new AuditEntry(
                action: AuditAction::UserDeleted,
                outcome: AuditOutcome::Denied,
                subject: $user,
                tenantUserId: $user->id,
                impersonatorId: $auditContext->getImpersonatorId(),
                visibility: 'tenant',
                context: [
                    'reason' => 'forbidden_while_impersonating',
                ],
            ));

            abort(403, 'Deleting accounts is forbidden while impersonating.');
        }

        if ($admin !== null && $admin->id === $user->id) {
            $msg = __('messages.admin.cannot_delete_self');
            abort(422, is_string($msg) ? $msg : 'Cannot delete self.');
        }

        if ($user->hasRole('admin') && $user->status->equals(Active::class)) {
            $activeAdminsCount = User::role('admin')->where('status', Active::$name)->count();
            if ($activeAdminsCount <= 1) {
                $msg = __('messages.admin.cannot_demote_last_admin');
                abort(422, is_string($msg) ? $msg : 'Cannot delete the last remaining active administrator.');
            }
        }

        if ($user->status->equals(Deleting::class)) {
            return;
        }

        $targetStateClass = $this->resolveAllowedTransitionTarget($user, Deleting::$name);

        DB::transaction(function () use ($user, $targetStateClass, $admin): void {
            $this->applyStatusTransition($user, $targetStateClass, $admin, SuspensionSource::Admin);

            $this->logger()->record(new AuditEntry(
                action: AuditAction::UserDeleted,
                outcome: AuditOutcome::Success,
                subject: $user,
                tenantUserId: $user->id,
                visibility: 'tenant',
                pii: [
                    'name' => $user->name,
                    'email' => $user->email,
                ],
            ));
        });

        try {
            DeleteUserWorkloadsJob::dispatch($user);
        } catch (\Throwable $e) {
            Log::error(sprintf('Error dispatching DeleteUserWorkloadsJob for user #%d: %s', $user->id, $e->getMessage()));
        }
    }

    /**
     * Resolve a UserState class from its morph name and ensure the transition is permitted.
     *
     * @return class-string<UserState>
     *
     * @throws ValidationException
     */
    private function resolveAllowedTransitionTarget(User $user, string $targetStatus): string
    {
        $targetStateClass = UserState::resolveStateClass($targetStatus);

        if ($targetStateClass === null || ! is_subclass_of($targetStateClass, UserState::class)) {
            throw ValidationException::withMessages([
                'status' => [sprintf('Invalid user status "%s".', $targetStatus)],
            ]);
        }

        if (! $user->status->canTransitionTo($targetStateClass)) {
            throw ValidationException::withMessages([
                'status' => [sprintf(
                    'Cannot transition user status from "%s" to "%s".',
                    $user->status->getValue(),
                    $targetStateClass::getMorphClass()
                )],
            ]);
        }

        return $targetStateClass;
    }

    /**
     * Enforce two-tier precedence preventing external integrations from modifying or lifting
     * non-active accounts suspended by an administrator or for abuse/security reasons.
     */
    private function guardExternalStatusOverride(User $user, SuspensionSource $source): void
    {
        if ($source !== SuspensionSource::External) {
            return;
        }

        if ($user->status->equals(Active::class)) {
            return;
        }

        if ($user->canBeReactivatedByExternal()) {
            return;
        }

        abort(response()->json([
            'message' => Cast::string(__('messages.admin.admin_suspension_override_forbidden')),
            'code' => 'ADMIN_LOCK_OVERRIDE_FORBIDDEN',
        ], 403));
    }

    /**
     * Populate status transition metadata on the user model prior to calling transitionTo().
     *
     * @param  class-string<UserState>  $targetStateClass
     */
    private function applyStatusMetadata(
        User $user,
        string $targetStateClass,
        ?User $actor,
        SuspensionSource $source,
        ?UserStatusReason $reason = null,
        ?string $note = null,
    ): void {
        $user->status_changed_at = Carbon::now();
        $user->status_changed_by_id = $actor?->id;
        $user->status_changed_by_source = $source;

        if ($targetStateClass === Active::class) {
            $user->status_reason = null;
            $user->status_note = null;

            return;
        }

        $user->status_reason = $reason;
        $user->status_note = $note;
    }

    /**
     * Transition user status, persist metadata, invalidate sessions/tokens on non-active states,
     * and synchronize VM administrative policy locks.
     *
     * @param  class-string<UserState>  $targetStateClass
     * @return array{all_ids: list<int>, running_ids: list<int>, unlocked_ids: list<int>}
     */
    private function applyStatusTransition(
        User $user,
        string $targetStateClass,
        ?User $actor = null,
        SuspensionSource $source = SuspensionSource::Admin,
        ?UserStatusReason $reason = null,
        ?string $note = null,
    ): array {
        $oldStatus = $user->status->getValue();
        $this->applyStatusMetadata($user, $targetStateClass, $actor, $source, $reason, $note);
        $user->status->transitionTo($targetStateClass);
        $newStatus = $user->status->getValue();

        $this->recordStatusChanged($user, $oldStatus, $newStatus, $reason, $note, $source);

        if (! $user->status->equals(Active::class)) {
            $this->revokeUserTokens($user, 'status');
            $user->bumpSessionVersion();
        }

        if ($targetStateClass === Suspended::class) {
            $locked = $this->lockEligibleUserVms($user, $actor, $source);

            return [
                'all_ids' => $locked['all_ids'],
                'running_ids' => $locked['running_ids'],
                'unlocked_ids' => [],
            ];
        }

        if ($targetStateClass === Active::class) {
            return [
                'all_ids' => [],
                'running_ids' => [],
                'unlocked_ids' => $this->unlockAccountSuspendedUserVms($user),
            ];
        }

        return ['all_ids' => [], 'running_ids' => [], 'unlocked_ids' => []];
    }

    /**
     * Record a UserStatusChanged audit entry visible to the tenant (AuditEntryResource strips internal note).
     */
    private function recordStatusChanged(
        User $user,
        string $oldStatus,
        string $newStatus,
        ?UserStatusReason $reason = null,
        ?string $note = null,
        SuspensionSource $source = SuspensionSource::Admin,
    ): void {
        $hasNote = $note !== null && $note !== '';
        $context = [
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'reason' => $reason?->value,
            'source' => $source->value,
        ];

        if ($hasNote) {
            $context['note'] = $note;
        }

        $this->logger()->record(new AuditEntry(
            action: AuditAction::UserStatusChanged,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: $context,
        ));
    }

    /**
     * Revoke all Sanctum access tokens for a user and record an AuthTokensRevoked audit entry.
     */
    private function revokeUserTokens(User $user, string $reason): void
    {
        $user->tokens()->delete();
        $this->logger()->record(new AuditEntry(
            action: AuditAction::AuthTokensRevoked,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: ['reason' => $reason],
        ));
    }

    /**
     * Synchronously upsert an `account` policy lock on every non-deleted VM owned by a suspended user.
     *
     * @return array{all_ids: list<int>, running_ids: list<int>}
     */
    private function lockEligibleUserVms(User $user, ?User $actor, SuspensionSource $source): array
    {
        $vms = VirtualMachine::query()
            ->where('user_id', $user->id)
            ->where('status', '!=', VmDeleted::$name)
            ->lockForUpdate()
            ->get();

        /** @var list<int> $allIds */
        $allIds = [];
        /** @var list<int> $runningIds */
        $runningIds = [];

        foreach ($vms as $vm) {
            $allIds[] = $vm->id;

            VmLock::query()->updateOrCreate(
                [
                    'virtual_machine_id' => $vm->id,
                    'scope' => VmLockScope::Account->value,
                ],
                [
                    'reason' => VmSuspensionReason::AccountSuspended,
                    'note' => null,
                    'created_by_id' => $actor?->id,
                    'created_by_source' => $source,
                ],
            );

            if ($vm->status->equals(VmRunning::class, VmSuspended::class)) {
                $runningIds[] = $vm->id;
            }
        }

        return [
            'all_ids' => $allIds,
            'running_ids' => $runningIds,
        ];
    }

    /**
     * Remove only `account`-scoped locks for a user's VMs, preserving independent admin and external locks.
     *
     * @return list<int>
     */
    private function unlockAccountSuspendedUserVms(User $user): array
    {
        /** @var list<int> $vmIds */
        $vmIds = VmLock::query()
            ->where('scope', VmLockScope::Account->value)
            ->whereHas('virtualMachine', static fn (Builder $q): Builder => $q->where('user_id', $user->id))
            ->pluck('virtual_machine_id')
            ->map(static fn (mixed $id): int => Cast::int($id))
            ->unique()
            ->values()
            ->all();

        if ($vmIds === []) {
            return [];
        }

        VmLock::query()
            ->whereIn('virtual_machine_id', $vmIds)
            ->where('scope', VmLockScope::Account->value)
            ->delete();

        return $vmIds;
    }

    /**
     * Broadcast suspension delta updates for the given VM IDs after commit.
     *
     * @param  list<int>  $vmIds
     */
    private function broadcastSuspensionDeltasForVmIds(array $vmIds): void
    {
        $vms = VirtualMachine::query()->with('locks')->whereIn('id', $vmIds)->get();

        foreach ($vms as $vm) {
            $vm->broadcastSuspensionDelta();
        }
    }

    /**
     * Broadcast lock changes, close interactive consoles, and dispatch EnforceVmSuspensionJob for active workloads.
     *
     * @param  list<int>  $allVmIds
     * @param  list<int>  $runningVmIds
     */
    private function enforceLockedUserVms(array $allVmIds, array $runningVmIds): void
    {
        $vms = VirtualMachine::query()->with('locks')->whereIn('id', $allVmIds)->get();
        $consoleTickets = $this->consoleTickets();

        foreach ($vms as $vm) {
            $vm->broadcastSuspensionDelta();
            $consoleTickets->closeAllSessionsForVm($vm, 'account_suspended');
        }

        foreach ($runningVmIds as $vmId) {
            try {
                EnforceVmSuspensionJob::dispatch($vmId)->afterCommit();
            } catch (\Throwable $e) {
                Log::error(sprintf('Error dispatching EnforceVmSuspensionJob for VM #%d [exception=%s]', $vmId, $e::class));
            }
        }
    }

    /**
     * Assign a specific quota group to a tenant user.
     */
    public function assignQuotaGroup(User $user, int $quotaGroupId): QuotaGroup
    {
        /** @var QuotaGroup $group */
        $group = QuotaGroup::findOrFail($quotaGroupId);

        DB::transaction(function () use ($user, $group): void {
            $user->update(['quota_group_id' => $group->id]);

            $user->quota()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'quota_group_id' => $group->id,
                    'max_vms' => $group->max_vms,
                    'max_cpu_cores' => $group->max_cpu_cores,
                    'max_ram_mb' => $group->max_ram_mb,
                    'max_storage_gb' => $group->max_storage_gb,
                    'max_volumes' => $group->max_volumes,
                    'max_volume_storage_gb' => $group->max_volume_storage_gb,
                    'max_ips' => $group->max_ips,
                    'max_snapshots' => $group->max_snapshots ?? 3,
                ]
            );

            $this->logger()->record(new AuditEntry(
                action: AuditAction::UserQuotaAssigned,
                outcome: AuditOutcome::Success,
                subject: $user,
                tenantUserId: $user->id,
                visibility: 'tenant',
                context: [
                    'quota_group_id' => $group->id,
                    'quota_group_name' => $group->name,
                ],
            ));
        });

        return $group;
    }
}
