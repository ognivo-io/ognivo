<?php

declare(strict_types=1);

namespace App\Events\Storage;

use App\Events\AbstractOgnivoEvent;
use Override;

/**
 * Domain event emitted when a custom storage volume is resized.
 *
 * @experimental
 */
final class VolumeResized extends AbstractOgnivoEvent
{
    /**
     * @param  array{type: string, id: string|null, label: string|null}|null  $actor
     *
     * @throws \DateMalformedStringException
     */
    public function __construct(
        public readonly int $volumeId,
        public readonly int $oldSizeGb,
        public readonly int $newSizeGb,
        ?array $actor = null,
    ) {
        parent::__construct(actor: $actor);
    }

    #[Override]
    public function getEventName(): string
    {
        return 'storage.volume_resized';
    }

    /**
     * @return array{volume_id: int, old_size_gb: int, new_size_gb: int}
     */
    #[Override]
    public function getPayload(): array
    {
        return [
            'volume_id' => $this->volumeId,
            'old_size_gb' => $this->oldSizeGb,
            'new_size_gb' => $this->newSizeGb,
        ];
    }
}
