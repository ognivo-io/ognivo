<?php

declare(strict_types=1);

$actions = [
    'auth.login.success' => 'Successful sign in',
    'auth.login.failed' => 'Failed sign in attempt',
    'auth.login.throttled' => 'Sign in rate limit exceeded',
    'auth.logout' => 'Signed out',
    'auth.register' => 'New user registered',
    'auth.password.changed' => 'Password changed',
    'auth.email.changed' => 'Email address changed',
    'auth.tokens.revoked' => 'API tokens revoked',
    'auth.two_factor.enabled' => 'Two-factor authentication enabled',
    'auth.two_factor.disabled' => 'Two-factor authentication disabled',
    'auth.two_factor.method.changed' => 'Two-factor authentication method changed',
    'auth.two_factor.challenge.succeeded' => 'Two-factor verification succeeded',
    'auth.two_factor.challenge.failed' => 'Two-factor verification failed',
    'auth.two_factor.throttled' => 'Two-factor rate limit exceeded',
    'auth.two_factor.email_code.sent' => 'Two-factor email verification code sent',
    'auth.two_factor.email_code.failed' => 'Two-factor email verification code delivery failed',
    'auth.two_factor.recovery_code.used' => 'Two-factor recovery code used',
    'auth.two_factor.recovery_codes.regenerated' => 'Two-factor recovery codes regenerated',
    'auth.two_factor.admin_reset' => 'Two-factor authentication reset by administrator',
    'auth.two_factor.artisan_reset' => 'Two-factor authentication reset via CLI',
    'auth.two_factor.denied' => 'Two-factor action denied',

    'user.created' => 'User account created',
    'user.updated' => 'User account updated',
    'user.role.changed' => 'User role modified',
    'user.status.changed' => 'User status modified',
    'user.deleted' => 'User account deleted',
    'user.quota.assigned' => 'Custom user quota assigned',
    'user.pseudonymised' => 'User identity pseudonymised',

    'vm.create.requested' => 'Workload creation requested',
    'vm.state.changed' => 'Workload state changed',
    'vm.action.requested' => 'Workload action requested',
    'vm.action.denied' => 'Workload action denied',
    'vm.delete.forced' => 'Workload force deleted',
    'vm.deletion.admin_confirmed' => 'Workload deletion confirmed by administrator',
    'vm.admin_suspended' => 'Workload administratively suspended',
    'vm.admin_unsuspended' => 'Workload administrative suspension lifted',
    'vm.snapshot.created' => 'Snapshot created',
    'vm.snapshot.restored' => 'Snapshot restored',
    'vm.snapshot.deleted' => 'Snapshot deleted',
    'vm.reinstall.requested' => 'Workload reinstall requested',
    'vm.metrics.viewed' => 'Workload metrics viewed (cross-tenant)',

    'ip.allocated' => 'Public IP allocated',
    'ip.released' => 'Public IP released',
    'ip.reassigned' => 'IP address reassigned',
    'ip_pool.created' => 'IP pool created',
    'ip_pool.updated' => 'IP pool updated',
    'ip_pool.deleted' => 'IP pool deleted',
    'ip_pool.preflight.run' => 'Network preflight diagnostics executed',

    'host.created' => 'Compute host registered',
    'host.updated' => 'Compute host updated',
    'host.deleted' => 'Compute host removed',
    'host.retrusted' => 'Compute host trust re-established',
    'host.resources.synced' => 'Compute host resources synchronized',
    'host.storage_pool.discovered' => 'Compute host storage pool discovered',
    'host.storage_pool.updated' => 'Compute host storage pool policy updated',
    'host.storage_pool.default_changed' => 'Compute host default storage pool changed',

    'image.created' => 'OS image added to catalog',
    'image.updated' => 'OS image updated',
    'image.deleted' => 'OS image removed from catalog',
    'image.profile.saved' => 'OS image capability profile saved',
    'image.profile.deleted' => 'OS image capability profile deleted',

    'cert.generated' => 'Client certificate generated',
    'cert.rotated' => 'Client certificate rotated',
    'cert.revoked' => 'Client certificate revoked',
    'cert.downloaded' => 'Client certificate downloaded',

    'settings.updated' => 'System settings updated',
    'quota.group.created' => 'Quota group created',
    'quota.group.updated' => 'Quota group updated',
    'quota.default.updated' => 'Default tier quota updated',

    'console.ticket.issued' => 'Web console access ticket issued',
    'terminal.session.opened' => 'Interactive terminal session opened',
    'terminal.session.closed' => 'Interactive terminal session closed',
    'impersonation.started' => 'Administrator impersonation session started',
    'impersonation.ended' => 'Administrator impersonation session ended',
    'audit.exported' => 'Audit log archive exported',

    'vps.plan.created' => 'VPS plan created',
    'vps.plan.updated' => 'VPS plan updated',
    'vps.plan.published' => 'VPS plan published',
    'vps.plan.unpublished' => 'VPS plan unpublished',
    'vps.plan.archived' => 'VPS plan archived',
    'vps.plan.unarchived' => 'VPS plan unarchived',
    'vps.plan.version.created' => 'VPS plan draft version created',
    'vps.plan.version.published' => 'VPS plan version published',
    'vps.plan.version.discarded' => 'VPS plan draft version discarded',

    'vps.plan_change.requested' => 'VPS plan change requested',
    'vps.plan_change.denied' => 'VPS plan change denied',
    'vps.plan_change.completed' => 'VPS plan change completed',
    'vps.plan_change.failed' => 'VPS plan change failed',
    'vps.plan_change.cancelled' => 'VPS plan change cancelled',
    'vps.plan_change.resolved' => 'VPS plan change manually resolved',

    'ssh_key.created' => 'SSH public key added',
    'ssh_key.deleted' => 'SSH public key deleted',

    'instance.access.provisioned' => 'Instance access provisioned',
    'instance.access.failed' => 'Instance access provisioning failed',
    'instance.access.sshd_installed' => 'OpenSSH server installed inside instance',
    'instance.access.password_reset' => 'Instance password reset',
    'instance.access.ssh_keys_changed' => 'Instance SSH keys updated',

    'service_token.created' => 'API service token created',
    'service_token.updated' => 'API service token updated',
    'service_token.revoked' => 'API service token revoked',
    'service_token.auth_failed' => 'API service token authentication failed',
    'service_token.ability_denied' => 'API service token permission denied',

    'webhook.created' => 'Outbound webhook endpoint created',
    'webhook.updated' => 'Outbound webhook endpoint updated',
    'webhook.deleted' => 'Outbound webhook endpoint deleted',
    'webhook.secret_rotated' => 'Webhook signing secret rotated',
    'webhook.test_dispatched' => 'Test webhook delivery dispatched',

    'drift.resolved' => 'Drift report manually dismissed',
    'drift.state_synced' => 'VM state synchronized from hypervisor drift',

    'setup.completed' => 'Initial setup wizard completed',
    'setup.dismissed' => 'Initial setup wizard dismissed',

    'storage.volume.created' => 'Custom storage volume created',
    'storage.volume.attached' => 'Custom storage volume attached to instance',
    'storage.volume.detached' => 'Custom storage volume detached from instance',
    'storage.volume.resized' => 'Custom storage volume resized',
    'storage.volume.deleted' => 'Custom storage volume deleted',
    'storage.volume.admin_confirmed_deletion' => 'Storage volume deletion confirmed by admin',
];

$nested = [];
foreach ($actions as $key => $label) {
    data_set($nested, 'actions.'.$key, $label);
}

return array_merge($actions, $nested);
