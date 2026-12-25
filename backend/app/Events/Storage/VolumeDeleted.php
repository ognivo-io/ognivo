<?php

declare(strict_types=1);

namespace App\Events\Storage;

use App\Events\AbstractOgnivoEvent;
use Override;

/**
 * Domain event emitted when a custom storage volume deletion is confirmed.
 *
 * @experimental
 */
final class VolumeDeleted extends AbstractOgnivoEvent
{
    /**
     * @param  array{type: string, id: string|null, label: string|null}|null  $actor
     *
     * @throws \DateMalformedStringException
     */
    public function __construct(
        public readonly int $volumeId,
        public readonly string $name,
        public readonly string $pool,
        ?array $actor = null,
    ) {
        parent::__construct(actor: $actor);
    }

    #[Override]
    public function getEventName(): string
    {
        return 'storage.volume_deleted';
    }

    /**
     * @return array{volume_id: int, name: string, pool: string}
     */
    #[Override]
    public function getPayload(): array
    {
        return [
            'volume_id' => $this->volumeId,
            'name' => $this->name,
            'pool' => $this->pool,
        ];
    }
}
