<?php

declare(strict_types=1);

namespace App\States\StorageVolume;

/**
 * State representing a custom storage volume whose last lifecycle operation failed.
 */
final class Failed extends StorageVolumeState
{
    public static string $name = 'failed';
}
