<?php

declare(strict_types=1);

$maxVolumesPerInstance = (int) env('STORAGE_MAX_VOLUMES_PER_INSTANCE', 8);

return [
    /*
    |--------------------------------------------------------------------------
    | Maximum Custom Volumes Per Instance
    |--------------------------------------------------------------------------
    |
    | Upper bound on custom storage volumes that may be attached to a single
    | virtual machine or container. Clamped to [1, 32] for safety.
    |
    */
    'max_volumes_per_instance' => max(1, min(32, $maxVolumesPerInstance)),
];
