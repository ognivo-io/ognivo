<?php

declare(strict_types=1);

namespace App\Enums\Vm;

/**
 * Lifecycle status of initial credential provisioning on a VirtualMachine.
 */
enum AccessStatus: string
{
    case Pending = 'pending';
    case Applied = 'applied';
    case AppliedUnverified = 'applied_unverified';
    case Failed = 'failed';
}
