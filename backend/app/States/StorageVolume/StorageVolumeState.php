<?php

declare(strict_types=1);

namespace App\States\StorageVolume;

use App\Models\StorageVolume;
use Override;
use Spatie\ModelStates\State;
use Spatie\ModelStates\StateConfig;

/**
 * Base abstract state for custom storage volumes.
 *
 * @extends State<StorageVolume>
 */
abstract class StorageVolumeState extends State
{
    #[Override]
    public static function config(): StateConfig
    {
        return parent::config()
            ->default(Creating::class)
            ->allowTransition(Creating::class, Available::class)
            ->allowTransition(Creating::class, Failed::class)
            ->allowTransition(Available::class, Resizing::class)
            ->allowTransition(Available::class, Deleting::class)
            ->allowTransition(Resizing::class, Available::class)
            ->allowTransition(Resizing::class, Failed::class)
            ->allowTransition(Deleting::class, Failed::class)
            ->allowTransition(Failed::class, Deleting::class);
    }

    /**
     * Return all valid storage volume state morph values.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return [
            Creating::$name,
            Available::$name,
            Resizing::$name,
            Deleting::$name,
            Failed::$name,
        ];
    }
}
