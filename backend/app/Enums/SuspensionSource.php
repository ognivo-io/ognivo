<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Origin actor category for administrative VM suspension locks and user status transitions.
 */
enum SuspensionSource: string
{
    case Admin = 'admin';
    case External = 'external';
    case System = 'system';
}
