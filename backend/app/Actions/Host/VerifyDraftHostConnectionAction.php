<?php

declare(strict_types=1);

namespace App\Actions\Host;

use App\DTO\Host\VerifyHostConnectionDTO;
use App\Models\Host;
use App\Services\IncusConnectionChecker;
use App\ValueObjects\Hypervisor\IncusConnectionResult;

/**
 * Verify connectivity and TLS trust against a saved or draft hypervisor host node.
 */
final readonly class VerifyDraftHostConnectionAction
{
    public function __construct(
        private IncusConnectionChecker $connectionChecker,
    ) {}

    public function handle(VerifyHostConnectionDTO $dto): IncusConnectionResult
    {
        $existingHost = $dto->hostId !== null ? Host::find($dto->hostId) : null;
        if ($existingHost !== null) {
            return $this->connectionChecker->check($existingHost);
        }

        return $this->connectionChecker->checkDynamic(
            endpointUrl: $dto->endpointUrl,
            expectedFingerprint: $dto->expectedFingerprint,
            serverCertificate: $dto->serverCertificate,
            driver: $dto->driver,
        );
    }
}
