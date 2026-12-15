<?php

declare(strict_types=1);

namespace App\Actions\Host;

use App\DTO\Host\HostOnboardingDTO;
use App\Models\Host;
use App\Services\ImageAttachmentService;
use App\Services\IncusTrustService;
use App\Support\Host\HostOnboardingAttributes;

/**
 * Onboard and verify a new compute node using a pre-trusted TLS certificate fingerprint.
 */
final readonly class AddHostWithCertificateAction
{
    public function __construct(
        private IncusTrustService $trustService,
        private ImageAttachmentService $imageAttachmentService,
    ) {}

    public function handle(HostOnboardingDTO $dto): Host
    {
        $host = $this->trustService->addHostWithCertificate(
            $dto->name,
            (string) $dto->address,
            (string) $dto->expectedFingerprint,
            HostOnboardingAttributes::fromDTO($dto),
        );

        if ($dto->images !== null) {
            $this->imageAttachmentService->apply($host, $dto->images);
        }

        return $host;
    }
}
