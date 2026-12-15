<?php

declare(strict_types=1);

namespace App\Events\Access;

use App\Events\AbstractOgnivoEvent;
use Override;

/**
 * Domain event emitted when a service token is revoked.
 */
final class ServiceTokenRevoked extends AbstractOgnivoEvent
{
    /**
     * @param  array{type: string, id: string|null, label: string|null}|null  $actor
     *
     * @throws \DateMalformedStringException
     */
    public function __construct(
        public readonly int $tokenId,
        public readonly string $name,
        public readonly ?string $tokenPrefix = null,
        public readonly ?int $revokedByUserId = null,
        ?array $actor = null,
    ) {
        parent::__construct(actor: $actor);
    }

    #[Override]
    public function getEventName(): string
    {
        return 'access.service_token_revoked';
    }

    /**
     * @return array{
     *     token_id: int,
     *     name: string,
     *     token_prefix: string|null,
     *     revoked_by_user_id: int|null,
     * }
     */
    #[Override]
    public function getPayload(): array
    {
        return [
            'token_id' => $this->tokenId,
            'name' => $this->name,
            'token_prefix' => $this->tokenPrefix,
            'revoked_by_user_id' => $this->revokedByUserId,
        ];
    }
}
