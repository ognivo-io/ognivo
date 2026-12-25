<?php

declare(strict_types=1);

namespace App\Pipelines\Instances\Provisioning;

use App\DTO\Vm\CreateVmDTO;
use App\Enums\Vm\InstanceType;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\User;
use App\Models\VpsPlanVersion;
use App\Services\Access\InitialAccessPlan;

/**
 * Immutable context passed through the pre-lock instance provisioning pipeline.
 */
final readonly class ProvisioningContext
{
    /**
     * @param  list<int>  $ipFamilies
     */
    public function __construct(
        public User $user,
        public CreateVmDTO $dto,
        public array $ipFamilies = [4],
        public int $cpuCores = 0,
        public int $ramMb = 0,
        public int $diskGb = 0,
        public InstanceType $instanceType = InstanceType::VirtualMachine,
        public ?int $netDownloadMbps = null,
        public ?int $netUploadMbps = null,
        public bool $requiresNetworkLimits = false,
        public ?VpsPlanVersion $vpsPlanVersion = null,
        public ?int $vpsPlanVersionId = null,
        public ?Image $allowedImage = null,
        public ?ImageTypeProfile $profile = null,
        public ?InitialAccessPlan $accessPlan = null,
        public ?int $hostId = null,
        public ?int $hostStoragePoolId = null,
    ) {}

    /**
     * @param  list<int>  $ipFamilies
     */
    public function withIpFamilies(array $ipFamilies): self
    {
        return clone ($this, ['ipFamilies' => $ipFamilies]);
    }

    public function withResolvedSpec(
        int $cpuCores,
        int $ramMb,
        int $diskGb,
        InstanceType $instanceType,
        ?int $netDownloadMbps,
        ?int $netUploadMbps,
        bool $requiresNetworkLimits,
        ?VpsPlanVersion $vpsPlanVersion,
        ?int $vpsPlanVersionId,
    ): self {
        return clone ($this, [
            'cpuCores' => $cpuCores,
            'ramMb' => $ramMb,
            'diskGb' => $diskGb,
            'instanceType' => $instanceType,
            'netDownloadMbps' => $netDownloadMbps,
            'netUploadMbps' => $netUploadMbps,
            'requiresNetworkLimits' => $requiresNetworkLimits,
            'vpsPlanVersion' => $vpsPlanVersion,
            'vpsPlanVersionId' => $vpsPlanVersionId,
        ]);
    }

    public function withImageAndAccessPlan(
        Image $allowedImage,
        ImageTypeProfile $profile,
        InitialAccessPlan $accessPlan,
    ): self {
        return clone ($this, [
            'allowedImage' => $allowedImage,
            'profile' => $profile,
            'accessPlan' => $accessPlan,
        ]);
    }

    public function withHostId(int $hostId): self
    {
        return clone ($this, ['hostId' => $hostId]);
    }

    public function withHostStoragePoolId(int $hostStoragePoolId): self
    {
        return clone ($this, ['hostStoragePoolId' => $hostStoragePoolId]);
    }

    /**
     * Redact nested secret-bearing DTO and access plan fields in debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'userId' => $this->user->id,
            'dto' => $this->dto->__debugInfo(),
            'ipFamilies' => $this->ipFamilies,
            'cpuCores' => $this->cpuCores,
            'ramMb' => $this->ramMb,
            'diskGb' => $this->diskGb,
            'instanceType' => $this->instanceType->value,
            'netDownloadMbps' => $this->netDownloadMbps,
            'netUploadMbps' => $this->netUploadMbps,
            'requiresNetworkLimits' => $this->requiresNetworkLimits,
            'vpsPlanVersionId' => $this->vpsPlanVersionId,
            'allowedImageId' => $this->allowedImage?->id,
            'profileId' => $this->profile?->id,
            'accessPlan' => $this->accessPlan?->__debugInfo(),
            'hostId' => $this->hostId,
            'hostStoragePoolId' => $this->hostStoragePoolId,
        ];
    }
}
