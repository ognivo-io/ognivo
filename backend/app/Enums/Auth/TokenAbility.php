<?php

declare(strict_types=1);

namespace App\Enums\Auth;

/**
 * Explicit API permission scopes assignable to ServiceToken records.
 */
enum TokenAbility: string
{
    case UsersRead = 'users:read';
    case UsersWrite = 'users:write';
    case PlansRead = 'plans:read';
    case HostsRead = 'hosts:read';
    case ImagesRead = 'images:read';
    case IpsRead = 'ips:read';
    case VmsRead = 'vms:read';
    case VmsProvision = 'vms:provision';
    case VmsLifecycle = 'vms:lifecycle';
    case VmsPlanChange = 'vms:plan_change';
    case VmsAccess = 'vms:access';
    case SnapshotsRead = 'snapshots:read';
    case SnapshotsWrite = 'snapshots:write';
    case VolumesRead = 'volumes:read';
    case VolumesWrite = 'volumes:write';
    case MetricsRead = 'metrics:read';

    /**
     * Return all valid ability scope strings.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $ability): string => $ability->value,
            self::cases(),
        );
    }
}
