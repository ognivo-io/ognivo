<?php

declare(strict_types=1);

namespace App\Events\Instance;

use App\Events\AbstractOgnivoEvent;
use Override;

/**
 * Domain event emitted when a virtual machine instance is rebooted.
 */
final class InstanceRebooted extends AbstractOgnivoEvent
{
    /**
     * @param  array{type: string, id: string|null, label: string|null}|null  $actor
     *
     * @throws \DateMalformedStringException
     */
    public function __construct(
        public readonly int $instanceId,
        public readonly string $name,
        public readonly string $status = 'running',
        ?array $actor = null,
    ) {
        parent::__construct(actor: $actor);
    }

    #[Override]
    public function getEventName(): string
    {
        return 'instance.rebooted';
    }

    /**
     * @return array{instance_id: int, name: string, status: string}
     */
    #[Override]
    public function getPayload(): array
    {
        return [
            'instance_id' => $this->instanceId,
            'name' => $this->name,
            'status' => $this->status,
        ];
    }
}
