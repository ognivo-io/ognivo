<?php

declare(strict_types=1);

namespace App\Actions\Host;

use App\DTO\Host\HostOnboardingDTO;
use App\Models\Host;
use App\Services\HostNodeService;
use App\Services\IncusConnectionChecker;
use App\Services\PanelCertificateService;
use LogicException;

/**
 * Create a new compute node via trust token onboarding, certificate pinning, or direct creation.
 */
final readonly class CreateHostAction
{
    public function __construct(
        private PanelCertificateService $certService,
        private ConnectHostWithTokenAction $connectWithToken,
        private AddHostWithCertificateAction $addWithCertificate,
        private HostNodeService $hostNodeService,
        private IncusConnectionChecker $connectionChecker,
    ) {}

    public function handle(HostOnboardingDTO $dto): Host
    {
        if ($this->certService->getActiveCertificate() === null) {
            $this->certService->generate();
        }

        if ($this->isTrustToken($dto)) {
            return $this->connectWithToken->handle($dto);
        }

        if ($dto->expectedFingerprint !== null && $dto->expectedFingerprint !== '' && $dto->driver !== 'fake') {
            return $this->addWithCertificate->handle($dto);
        }

        $createDto = $dto->directCreateDto ?? throw new LogicException('Direct create DTO is required.');
        $host = $this->hostNodeService->create($createDto);

        if ($dto->driver === 'fake') {
            $this->connectionChecker->check($host);
        }

        return $host;
    }

    private function isTrustToken(HostOnboardingDTO $dto): bool
    {
        if ($dto->token === null || $dto->token === '' || $dto->driver === 'fake') {
            return false;
        }

        $decoded = base64_decode($dto->token, true);

        return $decoded !== false && json_validate($decoded);
    }
}
