<?php

declare(strict_types=1);

namespace App\Enums\Vm;

/**
 * Credential delivery method used to provision access on a VirtualMachine.
 */
enum AccessMethod: string
{
    case Exec = 'exec';
    case CloudInit = 'cloud_init';
    case None = 'none';
}
