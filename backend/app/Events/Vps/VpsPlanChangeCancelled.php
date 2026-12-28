<?php

declare(strict_types=1);

namespace App\Events\Vps;

use App\Events\AbstractOgnivoEvent;
use Override;

/**
 * Domain event emitted when a pending VPS plan change is cancelled before execution.
 *
 * @experimental This event is in Developer Preview and may evolve in minor 1.x releases based on feedback from real reference implementations. It will be frozen under full SemVer once proven with core-integrated modules.
 */
final class VpsPlanChangeCancelled extends AbstractOgnivoEvent
{
    /**
     * @param  array{type: string, id: string|null, label: string|null}|null  $actor
     */
    public function __construct(
        public readonly int $planChangeId,
        public readonly string $publicId,
        public readonly int $virtualMachineId,
        public readonly int $userId,
        public readonly ?int $fromVersionId,
        public readonly ?int $toVersionId,
        ?array $actor = null,
    ) {
        parent::__construct(actor: $actor);
    }

    #[Override]
    public function getEventName(): string
    {
        return 'vps.plan_change.cancelled';
    }

    /**
     * @return array{
     *     vps_plan_change_id: int,
     *     public_id: string,
     *     virtual_machine_id: int,
     *     user_id: int,
     *     from_version_id: int|null,
     *     to_version_id: int|null,
     * }
     */
    #[Override]
    public function getPayload(): array
    {
        return [
            'vps_plan_change_id' => $this->planChangeId,
            'public_id' => $this->publicId,
            'virtual_machine_id' => $this->virtualMachineId,
            'user_id' => $this->userId,
            'from_version_id' => $this->fromVersionId,
            'to_version_id' => $this->toVersionId,
        ];
    }
}
