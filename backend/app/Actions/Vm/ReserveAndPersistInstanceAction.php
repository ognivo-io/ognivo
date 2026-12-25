<?php

declare(strict_types=1);

namespace App\Actions\Vm;

use App\Actions\Ipam\AllocateIpAction;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Exceptions\IpPoolExhaustedException;
use App\Exceptions\Ipv6PoolUnavailableException;
use App\Jobs\ProvisionVmJob;
use App\Models\AccessProvision;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Pipelines\Instances\Provisioning\ProvisioningContext;
use App\Services\Access\InitialAccessPlan;
use App\Services\HostCapacityGuard;
use App\Services\ImageProfileValidator;
use App\Services\Network\ProvisioningPoolSelector;
use App\Services\Storage\StoragePoolPlacementSelector;
use App\Services\Vps\ResourceReservationService;
use App\States\Host\Ok as HostOk;
use App\States\Vm\Provisioning;
use App\Support\Cast;
use App\Support\Network\MacAddressGenerator;
use App\ValueObjects\Vm\ProvisionedInstance;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Acquires the distributed user quota lock and executes the canonical DB lock chain
 * before persisting the instance, allocating IPs, recording audit entries, and
 * dispatching ProvisionVmJob after commit.
 *
 * Canonical lock order:
 * 1. Distributed cache lock: user_quota_lock:{id}
 * 2. UserQuota row (lockForUpdate)
 * 3. Host row (lockForUpdate)
 * 4. HostStoragePool row (lockForUpdate)
 * 5. VirtualMachine duplicate active name check (lockForUpdate)
 * 6. IpPool / IpAllocation via AllocateIpAction
 */
final readonly class ReserveAndPersistInstanceAction
{
    public function __construct(
        private HostCapacityGuard $capacityGuard,
        private AllocateIpAction $allocateIpAction,
        private MacAddressGenerator $macGenerator,
        private ResourceReservationService $reservationService,
        private ImageProfileValidator $profileValidator,
        private ProvisioningPoolSelector $poolSelector,
        private AuditLogger $auditLogger,
        private StoragePoolPlacementSelector $storagePoolSelector = new StoragePoolPlacementSelector,
    ) {}

    public function handle(ProvisioningContext $context): ProvisionedInstance
    {
        $lock = Cache::lock(sprintf('user_quota_lock:%d', $context->user->id), 10);

        try {
            /** @var VirtualMachine $provisionedVm */
            $provisionedVm = $lock->block(5, fn (): VirtualMachine => DB::transaction(
                fn (): VirtualMachine => $this->persistInsideTransaction($context),
            ));

            return new ProvisionedInstance(
                instance: $provisionedVm,
                generatedPassword: $context->accessPlan?->generatedPassword,
            );
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'quota' => ['A provisioning request is already being processed for your account. Please retry in a moment.'],
            ]);
        }
    }

    /**
     * @throws Ipv6PoolUnavailableException
     */
    private function persistInsideTransaction(ProvisioningContext $context): VirtualMachine
    {
        $user = $context->user;
        $hostId = $context->hostId ?? throw new LogicException('Host ID must be resolved before persistence.');
        $allowedImage = $context->allowedImage ?? throw new LogicException('Image must be resolved before persistence.');
        $accessPlan = $context->accessPlan ?? throw new LogicException('Access plan must be resolved before persistence.');

        $this->lockAndEnforceUserQuota($user, $context);
        $lockedHost = $this->lockAndValidateHost($hostId);
        $selectedStoragePool = $this->lockAndValidateStoragePool($lockedHost, $context);
        $this->assertHostNameAndCapacity($user, $lockedHost, $context);
        $selectedPools = $this->selectAndValidatePools($context, $hostId, $allowedImage);

        $vm = $this->createVirtualMachine($user, $hostId, $selectedStoragePool->id, $context, $accessPlan);
        $this->persistAccessArtifacts($vm, $accessPlan);
        $this->recordAuditEntry($vm, $hostId, $selectedStoragePool->id, $context);
        $this->allocateIpsAndDispatchJob($selectedPools, $vm, $user);

        return $vm->fresh(['ipv4Allocation.pool', 'ipv6Allocation.pool', 'primaryAllocation.pool', 'host', 'storagePool', 'vpsPlanVersion.vpsPlan', 'sshKeys']) ?? $vm;
    }

    private function lockAndEnforceUserQuota(User $user, ProvisioningContext $context): void
    {
        $quota = UserQuota::firstOrCreate(
            ['user_id' => $user->id],
            SystemSetting::getDefaultQuota(),
        );

        /** @var UserQuota $lockedQuota */
        $lockedQuota = UserQuota::where('id', $quota->id)->lockForUpdate()->firstOrFail();

        /** @var object{cpu: int|float|string, ram: int|float|string, disk: int|float|string, vms: int|string} $usage */
        $usage = VirtualMachine::where('user_id', $user->id)
            ->consumingResources()
            ->selectRaw('COALESCE(SUM(cpu_cores), 0) as cpu,
                         COALESCE(SUM(ram_mb), 0) as ram,
                         COALESCE(SUM(disk_gb), 0) as disk,
                         COUNT(*) as vms')
            ->firstOrFail();

        $reservations = $this->reservationService->getUserReservations($user->id);

        $this->assertWithinQuota(
            $lockedQuota,
            (int) $usage->vms,
            (int) $usage->cpu + $reservations['cpu'] + $context->cpuCores,
            (int) $usage->ram + $reservations['ram'] + $context->ramMb,
            (int) $usage->disk + $reservations['disk'] + $context->diskGb,
            $user->id,
            count($context->ipFamilies),
        );
    }

    private function assertWithinQuota(
        UserQuota $lockedQuota,
        int $currentVms,
        int $projectedCpu,
        int $projectedRam,
        int $projectedDisk,
        int $userId,
        int $ipCountNeeded,
    ): void {
        if ($lockedQuota->max_vms !== -1 && $currentVms + 1 > $lockedQuota->max_vms) {
            throw ValidationException::withMessages(['quota' => [__('messages.quota.vms_exceeded')]]);
        }

        if ($lockedQuota->max_cpu_cores !== -1 && $projectedCpu > $lockedQuota->max_cpu_cores) {
            throw ValidationException::withMessages(['cpu_cores' => [__('messages.quota.cpu_exceeded')]]);
        }

        if ($lockedQuota->max_ram_mb !== -1 && $projectedRam > $lockedQuota->max_ram_mb) {
            throw ValidationException::withMessages(['ram_mb' => [__('messages.quota.ram_exceeded')]]);
        }

        if ($lockedQuota->max_storage_gb !== -1 && $projectedDisk > $lockedQuota->max_storage_gb) {
            throw ValidationException::withMessages(['disk_gb' => [__('messages.quota.storage_exceeded')]]);
        }

        $currentIps = IpAllocation::where('user_id', $userId)
            ->where('status', IpAllocationStatus::Allocated->value)
            ->count();

        if ($lockedQuota->max_ips !== -1 && $currentIps + $ipCountNeeded > $lockedQuota->max_ips) {
            throw ValidationException::withMessages(['ip_quota' => [__('messages.quota.ips_exceeded')]]);
        }
    }

    private function lockAndValidateHost(int $hostId): Host
    {
        /** @var Host $lockedHost */
        $lockedHost = Host::where('id', $hostId)->lockForUpdate()->firstOrFail();

        if (! $lockedHost->is_active || ! $lockedHost->status->equals(HostOk::class)) {
            throw ValidationException::withMessages([
                'host_id' => [__('messages.host.not_active_or_available')],
            ]);
        }

        return $lockedHost;
    }

    private function lockAndValidateStoragePool(Host $lockedHost, ProvisioningContext $context): HostStoragePool
    {
        $poolId = $context->hostStoragePoolId ?? throw new LogicException('Storage pool ID must be resolved before persistence.');

        /** @var HostStoragePool|null $lockedPool */
        $lockedPool = HostStoragePool::query()
            ->where('id', $poolId)
            ->where('host_id', $lockedHost->id)
            ->lockForUpdate()
            ->first();

        if (! $lockedPool instanceof HostStoragePool) {
            throw ValidationException::withMessages([
                'host_storage_pool_id' => ['The selected storage pool does not belong to the chosen compute node.'],
            ]);
        }

        $this->storagePoolSelector->assertPoolEligibleForRoot(
            pool: $lockedPool,
            instanceType: $context->instanceType,
            diskGb: $context->diskGb,
            lock: true,
        );

        return $lockedPool;
    }

    private function assertHostNameAndCapacity(User $user, Host $lockedHost, ProvisioningContext $context): void
    {
        $duplicateActiveName = VirtualMachine::where('user_id', $user->id)
            ->where('host_id', $lockedHost->id)
            ->where('name', $context->dto->name)
            ->where('status', '!=', 'deleted')
            ->lockForUpdate()
            ->exists();

        if ($duplicateActiveName) {
            throw ValidationException::withMessages([
                'name' => [__('validation.unique', ['attribute' => 'name'])],
            ]);
        }

        $this->capacityGuard->check($lockedHost, $context->cpuCores, $context->ramMb, $context->diskGb, lock: true, instanceType: $context->instanceType);
    }

    /**
     * @return list<IpPool>
     *
     * @throws Ipv6PoolUnavailableException
     */
    private function selectAndValidatePools(ProvisioningContext $context, int $hostId, Image $allowedImage): array
    {
        $selectedPools = $this->poolSelector->select($hostId, $context->ipFamilies, $context->requiresNetworkLimits);
        $v4Pool = null;
        $v6Pool = null;

        foreach ($selectedPools as $selectedPool) {
            if ($selectedPool->ip_version === 4 && $v4Pool === null) {
                $v4Pool = $selectedPool;
            }
            if ($selectedPool->ip_version === 6 && $v6Pool === null) {
                $v6Pool = $selectedPool;
            }
        }

        $cloudInit = $context->dto->cloudInit;
        $hasTenantCloudInit = is_array($cloudInit) && array_filter(
            $cloudInit,
            static fn (mixed $value): bool => $value !== null && $value !== ''
        ) !== [];

        $this->profileValidator->validateProfileForCreation(
            $allowedImage,
            $context->instanceType,
            $v4Pool,
            $v6Pool,
            $hasTenantCloudInit,
        );

        return $selectedPools;
    }

    private function createVirtualMachine(
        User $user,
        int $hostId,
        int $hostStoragePoolId,
        ProvisioningContext $context,
        InitialAccessPlan $accessPlan,
    ): VirtualMachine {
        $vm = new VirtualMachine([
            'user_id' => $user->id,
            'host_id' => $hostId,
            'host_storage_pool_id' => $hostStoragePoolId,
            'name' => $context->dto->name,
            'incus_project' => $user->ensureProjectName(),
            'instance_type' => $context->instanceType,
            'status' => Provisioning::class,
            'network_status' => NetworkStatus::Assigned,
            'ipv6_network_status' => in_array(6, $context->ipFamilies, true) ? NetworkStatus::Assigned : null,
            'cpu_cores' => $context->cpuCores,
            'ram_mb' => $context->ramMb,
            'disk_gb' => $context->diskGb,
            'os_image' => $context->dto->osImage,
            'cloud_init' => $context->dto->cloudInit,
            'access_method' => AccessMethod::from($accessPlan->accessMethod),
            'access_status' => AccessStatus::Pending,
            'default_user' => $accessPlan->defaultUser,
            'credential_revision' => 1,
            'access_warnings' => $accessPlan->warnings !== [] ? $accessPlan->warnings : null,
            'guest_password_set' => $accessPlan->guestPasswordSet,
            'ssh_password_auth' => $accessPlan->sshPasswordAuth,
        ]);
        $vm->vps_plan_version_id = $context->vpsPlanVersionId;
        $vm->net_download_mbps = $context->netDownloadMbps;
        $vm->net_upload_mbps = $context->netUploadMbps;
        $vm->save();

        return $vm;
    }

    private function persistAccessArtifacts(VirtualMachine $vm, InitialAccessPlan $accessPlan): void
    {
        if ($accessPlan->sshKeyIds !== []) {
            $vm->sshKeys()->sync($accessPlan->sshKeyIds);
        }

        if ($accessPlan->hashedPassword === null) {
            return;
        }

        AccessProvision::create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => $accessPlan->hashedPassword,
            'expires_at' => now()->addMinutes(Cast::int(config('provisioning.access_material_ttl_minutes', 30), 30)),
        ]);
    }

    private function recordAuditEntry(VirtualMachine $vm, int $hostId, int $hostStoragePoolId, ProvisioningContext $context): void
    {
        $spec = [
            'name' => $context->dto->name,
            'instance_type' => $context->instanceType->value,
            'cpu_cores' => $context->cpuCores,
            'ram_mb' => $context->ramMb,
            'disk_gb' => $context->diskGb,
            'os_image' => $context->dto->osImage,
            'host_id' => $hostId,
            'host_storage_pool_id' => $hostStoragePoolId,
            'vps_plan_version_id' => $context->vpsPlanVersionId,
            'net_download_mbps' => $context->netDownloadMbps,
            'net_upload_mbps' => $context->netUploadMbps,
        ];

        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::VmCreateRequested,
            outcome: AuditOutcome::Success,
            subject: $vm,
            tenantUserId: $vm->user_id,
            visibility: 'tenant',
            context: ['spec' => $spec],
        ));
    }

    /**
     * @param  list<IpPool>  $selectedPools
     *
     * @throws Ipv6PoolUnavailableException|\Throwable
     */
    private function allocateIpsAndDispatchJob(array $selectedPools, VirtualMachine $vm, User $user): void
    {
        $sharedMac = $this->macGenerator->generate();
        /** @var list<int> $allocationIds */
        $allocationIds = [];
        $v4Allocation = null;

        foreach ($selectedPools as $selectedPool) {
            $allocation = $this->allocateSinglePool($selectedPool, $vm, $user, $sharedMac);
            $allocationIds[] = $allocation->id;

            if ($selectedPool->ip_version === 4 && $v4Allocation === null) {
                $v4Allocation = $allocation;
            }
        }

        if ($v4Allocation === null) {
            throw ValidationException::withMessages([
                'ip_pool' => ['no free IP on this compute node (No available IP addresses in pool)'],
            ]);
        }

        ProvisionVmJob::dispatch($vm->id, $v4Allocation->id, $allocationIds)->afterCommit();
    }

    /**
     * @throws \Throwable
     * @throws Ipv6PoolUnavailableException
     */
    private function allocateSinglePool(IpPool $pool, VirtualMachine $vm, User $user, string $sharedMac): IpAllocation
    {
        try {
            return $this->allocateIpAction->handle($pool, $vm, $user, $sharedMac);
        } catch (IpPoolExhaustedException) {
            if ($pool->ip_version === 6) {
                throw new Ipv6PoolUnavailableException;
            }

            throw ValidationException::withMessages([
                'ip_pool' => ['no free IP on this compute node (No available IP addresses in pool)'],
            ]);
        }
    }
}
