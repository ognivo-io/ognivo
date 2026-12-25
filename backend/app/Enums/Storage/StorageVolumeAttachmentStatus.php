<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Lifecycle status of a custom storage volume attachment on an instance.
 */
enum StorageVolumeAttachmentStatus: string
{
    case Attaching = 'attaching';
    case Attached = 'attached';
    case Detaching = 'detaching';
    case Failed = 'failed';

    /**
     * Determine whether transitioning from this status to the target status is permitted.
     */
    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Attaching => in_array($target, [self::Attached, self::Failed], true),
            self::Attached => in_array($target, [self::Detaching, self::Failed], true),
            self::Detaching => in_array($target, [self::Failed], true),
            self::Failed => in_array($target, [self::Attaching, self::Detaching, self::Attached], true),
        };
    }

    /**
     * Whether the attachment is currently in an active in-flight hypervisor transition.
     */
    public function isInFlight(): bool
    {
        return $this === self::Attaching || $this === self::Detaching;
    }
}
