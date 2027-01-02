<?php

declare(strict_types=1);

namespace App\Audit;

enum AuditAction: string
{
    // Auth
    case AuthLoginSuccess = 'auth.login.success';
    case AuthLoginFailed = 'auth.login.failed';
    case AuthLoginThrottled = 'auth.login.throttled';
    case AuthLogout = 'auth.logout';
    case AuthRegister = 'auth.register';
    case AuthPasswordChanged = 'auth.password.changed';
    case AuthEmailChanged = 'auth.email.changed';
    case AuthTokensRevoked = 'auth.tokens.revoked';
    case AuthTwoFactorEnabled = 'auth.two_factor.enabled';
    case AuthTwoFactorDisabled = 'auth.two_factor.disabled';
    case AuthTwoFactorMethodChanged = 'auth.two_factor.method.changed';
    case AuthTwoFactorChallengeSucceeded = 'auth.two_factor.challenge.succeeded';
    case AuthTwoFactorChallengeFailed = 'auth.two_factor.challenge.failed';
    case AuthTwoFactorThrottled = 'auth.two_factor.throttled';
    case AuthTwoFactorEmailCodeSent = 'auth.two_factor.email_code.sent';
    case AuthTwoFactorEmailCodeFailed = 'auth.two_factor.email_code.failed';
    case AuthTwoFactorRecoveryCodeUsed = 'auth.two_factor.recovery_code.used';
    case AuthTwoFactorRecoveryCodesRegenerated = 'auth.two_factor.recovery_codes.regenerated';
    case AuthTwoFactorAdminReset = 'auth.two_factor.admin_reset';
    case AuthTwoFactorArtisanReset = 'auth.two_factor.artisan_reset';
    case AuthTwoFactorDenied = 'auth.two_factor.denied';

    // User
    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserRoleChanged = 'user.role.changed';
    case UserStatusChanged = 'user.status.changed';
    case UserDeleted = 'user.deleted';
    case UserQuotaAssigned = 'user.quota.assigned';
    case UserPseudonymised = 'user.pseudonymised';

    // VM
    case VmCreateRequested = 'vm.create.requested';
    case VmStateChanged = 'vm.state.changed';
    case VmActionRequested = 'vm.action.requested';
    case VmActionDenied = 'vm.action.denied';
    case VmDeleteForced = 'vm.delete.forced';
    case VmDeletionAdminConfirmed = 'vm.deletion.admin_confirmed';
    case VmAdminSuspended = 'vm.admin_suspended';
    case VmAdminUnsuspended = 'vm.admin_unsuspended';
    case VmSnapshotCreated = 'vm.snapshot.created';
    case VmSnapshotRestored = 'vm.snapshot.restored';
    case VmSnapshotDeleted = 'vm.snapshot.deleted';
    case VmReinstallRequested = 'vm.reinstall.requested';
    case VmMetricsViewed = 'vm.metrics.viewed';

    // IP & IP Pool
    case IpAllocated = 'ip.allocated';
    case IpReleased = 'ip.released';
    case IpReassigned = 'ip.reassigned';
    case IpPoolCreated = 'ip_pool.created';
    case IpPoolUpdated = 'ip_pool.updated';
    case IpPoolDeleted = 'ip_pool.deleted';
    case IpPoolPreflightRun = 'ip_pool.preflight.run';

    // Host
    case HostCreated = 'host.created';
    case HostUpdated = 'host.updated';
    case HostDeleted = 'host.deleted';
    case HostRetrusted = 'host.retrusted';
    case HostResourcesSynced = 'host.resources.synced';
    case HostStoragePoolDiscovered = 'host.storage_pool.discovered';
    case HostStoragePoolUpdated = 'host.storage_pool.updated';
    case HostStoragePoolDefaultChanged = 'host.storage_pool.default_changed';

    // Storage Volumes
    case StorageVolumeCreated = 'storage.volume.created';
    case StorageVolumeAttached = 'storage.volume.attached';
    case StorageVolumeDetached = 'storage.volume.detached';
    case StorageVolumeResized = 'storage.volume.resized';
    case StorageVolumeDeleted = 'storage.volume.deleted';
    case StorageVolumeDeletionConfirmed = 'storage.volume.admin_confirmed_deletion';

    // Image
    case ImageCreated = 'image.created';
    case ImageUpdated = 'image.updated';
    case ImageDeleted = 'image.deleted';
    case ImageProfileSaved = 'image.profile.saved';
    case ImageProfileDeleted = 'image.profile.deleted';

    // Certificate
    case CertGenerated = 'cert.generated';
    case CertRotated = 'cert.rotated';
    case CertRevoked = 'cert.revoked';
    case CertDownloaded = 'cert.downloaded';

    // Settings & Quota
    case SettingsUpdated = 'settings.updated';
    case SetupCompleted = 'setup.completed';
    case SetupDismissed = 'setup.dismissed';
    case QuotaGroupCreated = 'quota.group.created';
    case QuotaGroupUpdated = 'quota.group.updated';
    case QuotaDefaultUpdated = 'quota.default.updated';

    // Console, Impersonation, Audit
    case ConsoleTicketIssued = 'console.ticket.issued';
    case TerminalSessionOpened = 'terminal.session.opened';
    case TerminalSessionClosed = 'terminal.session.closed';
    case ImpersonationStarted = 'impersonation.started';
    case ImpersonationEnded = 'impersonation.ended';
    case AuditExported = 'audit.exported';

    // VPS Plan & Version
    case VpsPlanCreated = 'vps.plan.created';
    case VpsPlanUpdated = 'vps.plan.updated';
    case VpsPlanPublished = 'vps.plan.published';
    case VpsPlanUnpublished = 'vps.plan.unpublished';
    case VpsPlanArchived = 'vps.plan.archived';
    case VpsPlanUnarchived = 'vps.plan.unarchived';
    case VpsPlanVersionCreated = 'vps.plan.version.created';
    case VpsPlanVersionPublished = 'vps.plan.version.published';
    case VpsPlanVersionDiscarded = 'vps.plan.version.discarded';

    // VPS Plan Change
    case VpsPlanChangeRequested = 'vps.plan_change.requested';
    case VpsPlanChangeDenied = 'vps.plan_change.denied';
    case VpsPlanChangeCompleted = 'vps.plan_change.completed';
    case VpsPlanChangeFailed = 'vps.plan_change.failed';
    case VpsPlanChangeCancelled = 'vps.plan_change.cancelled';
    case VpsPlanChangeResolved = 'vps.plan_change.resolved';

    // SSH Keys
    case SshKeyCreated = 'ssh_key.created';
    case SshKeyDeleted = 'ssh_key.deleted';

    // Instance Access
    case InstanceAccessProvisioned = 'instance.access.provisioned';
    case InstanceAccessFailed = 'instance.access.failed';
    case InstanceAccessSshdInstalled = 'instance.access.sshd_installed';
    case InstanceAccessPasswordReset = 'instance.access.password_reset';
    case InstanceAccessSshKeysChanged = 'instance.access.ssh_keys_changed';

    // Service Tokens
    case ServiceTokenCreated = 'service_token.created';
    case ServiceTokenUpdated = 'service_token.updated';
    case ServiceTokenRevoked = 'service_token.revoked';
    case ServiceTokenAuthFailed = 'service_token.auth_failed';
    case ServiceTokenAbilityDenied = 'service_token.ability_denied';

    // Webhooks
    case WebhookCreated = 'webhook.created';
    case WebhookUpdated = 'webhook.updated';
    case WebhookDeleted = 'webhook.deleted';
    case WebhookSecretRotated = 'webhook.secret_rotated';
    case WebhookTestDispatched = 'webhook.test_dispatched';

    // Drift Reconciliation
    case DriftResolved = 'drift.resolved';
    case DriftStateSynced = 'drift.state_synced';

    /**
     * Get the translation key for the action.
     */
    public function translationKey(): string
    {
        return 'audit.'.$this->value;
    }

    /**
     * Get the high-level category of the action (first dotted segment).
     */
    public function category(): string
    {
        return explode('.', $this->value, 2)[0];
    }
}
