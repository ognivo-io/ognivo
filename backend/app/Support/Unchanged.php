<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Sentinel for partial-update DTOs to distinguish an omitted field from an explicit null.
 */
enum Unchanged
{
    case Value;
}
