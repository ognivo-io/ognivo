<?php

declare(strict_types=1);

namespace App\Actions\Host;

use App\DTO\Host\HostOnboardingDTO;
use App\Models\Host;
use App\Services\ImageAttachmentService;
use App\Services\IncusTrustService;
use App\Support\Host\HostOnboardingAttributes;

/**
 * Onboard and pair a new compute node using a single-use trust token.
 */
final readonly class ConnectHostWithTokenAction
{
    public function __construct(
        private IncusTrustService $trustService,
        private ImageAttachmentService $imageAttachmentService,
    ) {}

    public function handle(HostOnboardingDTO $dto): Host
    {
        $host = $this->trustService->addHostWithToken(
            $dto->name,
            (string) $dto->token,
            HostOnboardingAttributes::fromDTO($dto),
        );

        if ($dto->images !== null) {
            $this->imageAttachmentService->apply($host, $dto->images);
        }

        return $host;
    }
}
