<?php

declare(strict_types=1);

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Contracts\Data\VpsAuthorizationInitiator;
use App\Contracts\Data\VpsProvisioningAuthorizationRequest;
use App\Contracts\Data\VpsProvisioningAuthorizationResult;
use App\Contracts\VpsProvisioningAuthorizerInterface;
use App\Enums\Image\SshServerMode;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Enums\Vps\VpsAuthorizationStatus;
use App\Exceptions\IpPoolExhaustedException;
use App\Exceptions\Ipv6OnlyNotSupportedException;
use App\Exceptions\Ipv6PoolUnavailableException;
use App\Jobs\ProvisionVmJob;
use App\Models\AccessProvision;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\SshKey;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Access\GuestPasswordHasher;
use App\Services\Hypervisor\CloudConfigComposer;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Services\Vps\ResourceReservationService;
use App\States\Host\Ok as HostOk;
use App\States\User\Active as UserActive;
use App\States\Vm\Provisioning;
use App\States\VpsPlan\Published as PlanPublished;
use App\States\VpsPlanVersion\Published as VersionPublished;
use App\Support\Cast;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Service orchestrating race-free validation, quota enforcement, IPAM allocation, and VM provisioning.
 */
final class VmProvisioningService
{
    public function __construct(
        private readonly IpManagementService $ipService,
        private readonly HostSelector $hostSelector,
        private readonly ?AuditLogger $auditLogger = null,
        private readonly HostCapacityGuard $capacityGuard = new HostCapacityGuard,
        private readonly ResourceReservationService $reservationService = new ResourceReservationService,
        private readonly ?VpsProvisioningAuthorizerInterface $authorizer = null,
        private readonly ?ImageProfileValidator $profileValidator = null,
        private readonly ?GuestPasswordHasher $passwordHasher = null,
        private readonly ?CloudConfigComposer $cloudConfigComposer = null,
        private readonly ?GuestOsResolver $guestOsResolver = null,
    ) {}

    private function logger(): AuditLogger
    {
        return $this->auditLogger ?? app(AuditLogger::class);
    }

    private function authorizer(): VpsProvisioningAuthorizerInterface
    {
        return $this->authorizer ?? app(VpsProvisioningAuthorizerInterface::class);
    }

    private function profileValidator(): ImageProfileValidator
    {
        return $this->profileValidator ?? app(ImageProfileValidator::class);
    }

    private function passwordHasher(): GuestPasswordHasher
    {
        return $this->passwordHasher ?? app(GuestPasswordHasher::class);
    }

    private function cloudConfigComposer(): CloudConfigComposer
    {
        return $this->cloudConfigComposer ?? app(CloudConfigComposer::class);
    }

    private function guestOsResolver(): GuestOsResolver
    {
        return $this->guestOsResolver ?? app(GuestOsResolver::class);
    }

    /**
     * Provision a new virtual machine or container under strict quota constraints and dynamic IPAM.
     *
     * @param array{
     *     name: string,
     *     cpu_cores?: int|null,
     *     ram_mb?: int|null,
     *     disk_gb?: int|null,
     *     os_image: string,
     *     instance_type?: string|null,
     *     host_id?: int|null,
     *     cloud_init?: array<string, mixed>|null,
     *     vps_plan_id?: int|null,
     *     ip_families?: mixed,
     *     ssh_key_ids?: list<int>|array<array-key, mixed>|null,
     *     password_mode?: string|null,
     *     password?: string|null
     * } $data
     *
     * @throws ValidationException
     * @throws Ipv6OnlyNotSupportedException
     * @throws Ipv6PoolUnavailableException
     */
    public function provision(User $user, array $data): VirtualMachine
    {
        return $this->provisionWithAccess($user, $data)['vm'];
    }

    /**
     * Provision a new virtual machine or container with initial guest access material.
     *
     * @param array{
     *     name: string,
     *     cpu_cores?: int|null,
     *     ram_mb?: int|null,
     *     disk_gb?: int|null,
     *     os_image: string,
     *     instance_type?: string|null,
     *     host_id?: int|null,
     *     cloud_init?: array<string, mixed>|null,
     *     vps_plan_id?: int|null,
     *     ip_families?: mixed,
     *     ssh_key_ids?: list<int>|array<array-key, mixed>|null,
     *     password_mode?: string|null,
     *     password?: string|null
     * } $data
     * @return array{vm: VirtualMachine, generated_password: ?string}
     *
     * @throws ValidationException
     * @throws Ipv6OnlyNotSupportedException
     * @throws Ipv6PoolUnavailableException
     */
    public function provisionWithAccess(User $user, array $data): array
    {
        if (! $user->status->equals(UserActive::class)) {
            throw ValidationException::withMessages([
                'user' => [__($user->status->inactiveMessageKey())],
            ]);
        }

        $ipFamilies = $this->extractAndValidateIpFamilies($data);

        $rawPasswordMode = $data['password_mode'] ?? null;
        $passwordMode = is_string($rawPasswordMode) && $rawPasswordMode !== ''
            ? $rawPasswordMode
            : 'generate';

        if (! in_array($passwordMode, ['generate', 'custom', 'none'], true)) {
            throw ValidationException::withMessages([
                'password_mode' => ['The selected password_mode is invalid.'],
            ]);
        }

        $rawPassword = $data['password'] ?? null;
        if ($passwordMode === 'custom') {
            if (! is_string($rawPassword) || $rawPassword === '') {
                throw ValidationException::withMessages([
                    'password' => ['The password field is required when password_mode is custom.'],
                ]);
            }

            $passwordLength = mb_strlen($rawPassword);
            if ($passwordLength < 12 || $passwordLength > 128) {
                throw ValidationException::withMessages([
                    'password' => ['The password field must be between 12 and 128 characters.'],
                ]);
            }
        }

        $sshKeyIds = $this->extractSshKeyIds($data);

        // 1. Resolve plan snapshot or custom resource specifications
        $vpsPlanId = $data['vps_plan_id'] ?? null;
        $vpsPlanVersion = null;
        $vpsPlanVersionId = null;
        $netDownloadMbps = null;
        $netUploadMbps = null;

        if ($vpsPlanId !== null) {
            /** @var VpsPlan|null $plan */
            $plan = VpsPlan::with('currentVersion')->find($vpsPlanId);
            if ($plan === null || ! $plan->status->equals(PlanPublished::class)) {
                throw $this->validationExceptionWithCode(
                    'vps_plan_id',
                    'The selected VPS plan is not available.',
                    'PLAN_NOT_AVAILABLE',
                );
            }

            /** @var VpsPlanVersion|null $version */
            $version = $plan->currentVersion;
            if ($version === null || ! $version->status->equals(VersionPublished::class)) {
                throw $this->validationExceptionWithCode(
                    'vps_plan_id',
                    'The selected VPS plan does not have a published version available.',
                    'VERSION_NOT_AVAILABLE',
                );
            }

            $cpuCores = (int) $version->cpu_cores;
            $ramMb = (int) $version->ram_mb;
            $diskGb = (int) $version->disk_gb;
            $instanceType = (string) $version->instance_type;
            $netDownloadMbps = $version->net_download_mbps;
            $netUploadMbps = $version->net_upload_mbps;
            $vpsPlanVersion = $version;
            $vpsPlanVersionId = $version->id;
        } else {
            $cpuCores = Cast::int($data['cpu_cores'] ?? 0);
            $ramMb = Cast::int($data['ram_mb'] ?? 0);
            $diskGb = Cast::int($data['disk_gb'] ?? 0);
            $rawInstanceType = $data['instance_type'] ?? null;
            $instanceType = is_string($rawInstanceType) && $rawInstanceType !== ''
                ? $rawInstanceType
                : (SystemSetting::isVmEnabled() ? 'virtual-machine' : 'container');
        }

        $requiresNetworkLimits = ($netDownloadMbps !== null || $netUploadMbps !== null);

        // 2. Validate platform virtualization mode support
        if ($instanceType === 'virtual-machine' && ! SystemSetting::isVmEnabled()) {
            /** @var string $msg */
            $msg = __('messages.vm.vm_mode_disabled');
            throw ValidationException::withMessages([
                'instance_type' => [$msg],
            ]);
        }

        if ($instanceType === 'container' && ! SystemSetting::isContainerEnabled()) {
            /** @var string $msg */
            $msg = __('messages.vm.container_mode_disabled');
            throw ValidationException::withMessages([
                'instance_type' => [$msg],
            ]);
        }

        // 3. Enforce admin-approved image allowlist
        $allowedImage = Image::where('name', $data['os_image'])->where('enabled', true)->first();
        if ($allowedImage === null) {
            throw ValidationException::withMessages([
                'os_image' => ['The selected image is not in the allowlist or is disabled.'],
            ]);
        }

        // 4. Enforce that containers (LXC) can only run Linux images
        if ($instanceType === 'container' && $allowedImage->os_type !== 'linux') {
            throw ValidationException::withMessages([
                'instance_type' => ['Containers (LXC) can only run Linux operating system images.'],
            ]);
        }

        // 4b. Enforce usable image capability profile and tenant cloud-init compatibility before host selection
        $cloudInit = $data['cloud_init'] ?? null;
        $hasTenantCloudInit = is_array($cloudInit) && array_filter(
            $cloudInit,
            static fn (mixed $value): bool => $value !== null && $value !== ''
        ) !== [];
        $tenantUserData = is_array($cloudInit) && isset($cloudInit['user-data']) && is_string($cloudInit['user-data']) && $cloudInit['user-data'] !== ''
            ? $cloudInit['user-data']
            : null;

        $profile = $this->profileValidator()->validateProfileForCreation(
            $allowedImage,
            $instanceType,
            hasTenantCloudInit: $hasTenantCloudInit,
        );

        $this->profileValidator()->validateAccessRequestOptions($profile, $sshKeyIds, $passwordMode);

        /** @var list<string> $sshPublicKeys */
        $sshPublicKeys = [];
        if ($sshKeyIds !== []) {
            /** @var Collection<int, SshKey> $sshKeyModels */
            $sshKeyModels = SshKey::query()
                ->where('user_id', $user->id)
                ->whereIn('id', $sshKeyIds)
                ->orderBy('id')
                ->get(['id', 'public_key']);

            if ($sshKeyModels->count() !== count($sshKeyIds)) {
                throw ValidationException::withMessages([
                    'ssh_key_ids' => ['One or more selected SSH keys do not belong to the authenticated user.'],
                ]);
            }

            foreach ($sshKeyModels as $sshKeyModel) {
                if ($sshKeyModel->public_key !== '') {
                    $sshPublicKeys[] = $sshKeyModel->public_key;
                }
            }
        }

        $accessMethod = $profile->initialAccessMethod();
        $defaultUser = $profile->default_user;
        $guestPasswordSet = $passwordMode !== 'none';
        $sshPasswordAuth = $guestPasswordSet && $sshKeyIds === [] && $profile->ssh_server !== SshServerMode::Absent;

        $hasher = $this->passwordHasher();
        $generatedPassword = null;
        $hashedPassword = null;

        if ($passwordMode === 'generate') {
            $generatedPassword = $hasher->generatePlaintext();
            $hashedPassword = $hasher->hash($generatedPassword);
        } elseif ($passwordMode === 'custom') {
            $hashedPassword = $hasher->hash(Cast::string($rawPassword));
        }

        /** @var list<string> $warnings */
        $warnings = [];
        if ($tenantUserData !== null || $accessMethod === 'cloud_init') {
            $osAdapter = $this->guestOsResolver()->resolve($allowedImage);
            $sshInstallSpec = $profile->ssh_server === SshServerMode::Install
                ? $osAdapter->sshInstallSpec()
                : null;

            $composed = $this->cloudConfigComposer()->compose(
                tenantUserData: $tenantUserData,
                accessMethod: $accessMethod,
                defaultUser: $defaultUser,
                hashedPassword: $hashedPassword,
                sshPublicKeys: $sshPublicKeys,
                sshInstallSpec: $sshInstallSpec,
                osAdapter: $osAdapter,
                instanceType: $instanceType,
                sshPasswordAuth: $sshPasswordAuth,
            );
            $warnings = $composed->warnings;
        }

        // 5. Optimistic Host selection / validation before entering transaction
        $hostId = $data['host_id'] ?? null;
        if ($hostId === null) {
            $chosenHost = $this->hostSelector->select([
                'os_image' => $data['os_image'],
                'instance_type' => $instanceType,
                'cpu_cores' => $cpuCores,
                'ram_mb' => $ramMb,
                'disk_gb' => $diskGb,
                'requires_network_limits' => $requiresNetworkLimits,
            ], $ipFamilies);

            if ($chosenHost === null) {
                if ($requiresNetworkLimits) {
                    $hostWithoutLimits = $this->hostSelector->select([
                        'os_image' => $data['os_image'],
                        'instance_type' => $instanceType,
                        'cpu_cores' => $cpuCores,
                        'ram_mb' => $ramMb,
                        'disk_gb' => $diskGb,
                        'requires_network_limits' => false,
                    ], $ipFamilies);

                    if ($hostWithoutLimits !== null) {
                        // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
                        throw $this->validationExceptionWithCode(
                            'ip_pool',
                            'Network bandwidth limits are not supported on hosts with only manual or macvlan IP pools.',
                            'NETWORK_LIMIT_NOT_SUPPORTED_MODE',
                        );
                    }
                }

                if (in_array(6, $ipFamilies, true)) {
                    $hostWithIpv4Only = $this->hostSelector->select([
                        'os_image' => $data['os_image'],
                        'instance_type' => $instanceType,
                        'cpu_cores' => $cpuCores,
                        'ram_mb' => $ramMb,
                        'disk_gb' => $diskGb,
                        'requires_network_limits' => $requiresNetworkLimits,
                    ], [4]);

                    if ($hostWithIpv4Only !== null) {
                        throw new Ipv6PoolUnavailableException;
                    }
                }

                $hasAnyActiveHost = Host::where('is_active', true)->where('status', HostOk::$name)->exists();
                $errorMsg = $hasAnyActiveHost
                    ? __('messages.host.no_capacity')
                    : __('messages.host.no_active_host');

                throw ValidationException::withMessages([
                    'host_id' => [$errorMsg],
                ]);
            }
            $hostId = $chosenHost->id;
        } else {
            $chosenHost = Host::find($hostId);
            if ($chosenHost === null) {
                throw ValidationException::withMessages([
                    'host_id' => [__('messages.host.not_active_or_available')],
                ]);
            }

            $this->hostSelector->validateHost($chosenHost, [
                'os_image' => $data['os_image'],
                'instance_type' => $instanceType,
                'cpu_cores' => $cpuCores,
                'ram_mb' => $ramMb,
                'disk_gb' => $diskGb,
                'requires_network_limits' => $requiresNetworkLimits,
            ], $ipFamilies);
        }

        if ($vpsPlanVersion !== null) {
            $authRequest = new VpsProvisioningAuthorizationRequest(
                requestId: strtolower((string) Str::ulid()),
                userId: (int) $user->id,
                toVersionId: (int) $vpsPlanVersion->id,
                initiator: new VpsAuthorizationInitiator(
                    id: (int) $user->id,
                    isAdmin: $user->hasRole('admin'),
                ),
                virtualMachineId: null,
                fromVersionId: null,
                oldResources: [],
                newResources: [
                    'cpu_cores' => $cpuCores,
                    'ram_mb' => $ramMb,
                    'disk_gb' => $diskGb,
                    'net_download_mbps' => $netDownloadMbps !== null ? (int) $netDownloadMbps : null,
                    'net_upload_mbps' => $netUploadMbps !== null ? (int) $netUploadMbps : null,
                ],
            );

            $authResult = $this->authorizeProvisioning($authRequest);

            if ($authResult->status !== VpsAuthorizationStatus::Allowed) {
                $message = ($authResult->safeMessage !== null && trim($authResult->safeMessage) !== '')
                    ? trim($authResult->safeMessage)
                    : ($authResult->status === VpsAuthorizationStatus::Pending
                        ? 'Pending authorization is not supported for synchronous VPS provisioning.'
                        : 'Provisioning request was denied by the authorization provider.');

                throw $this->validationExceptionWithCode(
                    'vps_plan_id',
                    $message,
                    'EXTENSION_AUTHORIZATION_DENIED',
                );
            }
        }

        // Acquire distributed lock to eliminate row lock contention across concurrent requests
        $lock = Cache::lock(sprintf('user_quota_lock:%d', $user->id), 10);

        try {
            /** @var VirtualMachine $provisionedVm */
            $provisionedVm = $lock->block(5, function () use (
                $user,
                $data,
                $allowedImage,
                $hasTenantCloudInit,
                $instanceType,
                $hostId,
                $cpuCores,
                $ramMb,
                $diskGb,
                $vpsPlanVersionId,
                $netDownloadMbps,
                $netUploadMbps,
                $requiresNetworkLimits,
                $ipFamilies,
                $accessMethod,
                $defaultUser,
                $warnings,
                $sshKeyIds,
                $hashedPassword,
                $guestPasswordSet,
                $sshPasswordAuth,
            ): VirtualMachine {
                return DB::transaction(function () use (
                    $user,
                    $data,
                    $allowedImage,
                    $hasTenantCloudInit,
                    $instanceType,
                    $hostId,
                    $cpuCores,
                    $ramMb,
                    $diskGb,
                    $vpsPlanVersionId,
                    $netDownloadMbps,
                    $netUploadMbps,
                    $requiresNetworkLimits,
                    $ipFamilies,
                    $accessMethod,
                    $defaultUser,
                    $warnings,
                    $sshKeyIds,
                    $hashedPassword,
                    $guestPasswordSet,
                    $sshPasswordAuth,
                ): VirtualMachine {
                    // Lock quota row to prevent race conditions during concurrent requests
                    $quota = UserQuota::firstOrCreate(
                        ['user_id' => $user->id],
                        SystemSetting::getDefaultQuota()
                    );

                    // Re-fetch with lock
                    /** @var UserQuota $lockedQuota */
                    $lockedQuota = UserQuota::where('id', $quota->id)->lockForUpdate()->firstOrFail();

                    // Calculate active resource usage
                    /** @var object{cpu: int|float|string, ram: int|float|string, disk: int|float|string, vms: int|string} $usage */
                    $usage = VirtualMachine::where('user_id', $user->id)
                        ->whereNotIn('status', ['failed', 'deleted'])
                        ->selectRaw('COALESCE(SUM(cpu_cores), 0) as cpu,
                                     COALESCE(SUM(ram_mb), 0) as ram,
                                     COALESCE(SUM(disk_gb), 0) as disk,
                                     COUNT(*) as vms')
                        ->firstOrFail();

                    $reservations = $this->reservationService->getUserReservations($user->id);

                    $currentVms = (int) $usage->vms;
                    $currentCpu = (int) $usage->cpu + $reservations['cpu'];
                    $currentRam = (int) $usage->ram + $reservations['ram'];
                    $currentDisk = (int) $usage->disk + $reservations['disk'];

                    // Enforce quota limits (values of -1 represent infinite / unlimited quota)
                    if ($lockedQuota->max_vms !== -1 && $currentVms + 1 > $lockedQuota->max_vms) {
                        throw ValidationException::withMessages([
                            'quota' => [__('messages.quota.vms_exceeded')],
                        ]);
                    }

                    if ($lockedQuota->max_cpu_cores !== -1 && $currentCpu + $cpuCores > $lockedQuota->max_cpu_cores) {
                        throw ValidationException::withMessages([
                            'cpu_cores' => [__('messages.quota.cpu_exceeded')],
                        ]);
                    }

                    if ($lockedQuota->max_ram_mb !== -1 && $currentRam + $ramMb > $lockedQuota->max_ram_mb) {
                        throw ValidationException::withMessages([
                            'ram_mb' => [__('messages.quota.ram_exceeded')],
                        ]);
                    }

                    if ($lockedQuota->max_storage_gb !== -1 && $currentDisk + $diskGb > $lockedQuota->max_storage_gb) {
                        throw ValidationException::withMessages([
                            'disk_gb' => [__('messages.quota.storage_exceeded')],
                        ]);
                    }

                    // Check public IP quota (values of -1 represent infinite / unlimited quota)
                    $ipCountNeeded = count($ipFamilies);
                    $currentIps = IpAllocation::where('user_id', $user->id)
                        ->where('status', IpAllocationStatus::Allocated->value)
                        ->count();
                    if ($lockedQuota->max_ips !== -1 && $currentIps + $ipCountNeeded > $lockedQuota->max_ips) {
                        throw ValidationException::withMessages([
                            'ip_quota' => [__('messages.quota.ips_exceeded')],
                        ]);
                    }

                    // LOCK ORDER:
                    // 1. user quota lock (distributed cache lock: user_quota_lock:{id})
                    // 2. user quota row (UserQuota lockForUpdate)
                    // 3. host row (Host lockForUpdate)
                    // No other code path in the system acquires these locks in reverse order.
                    /** @var Host $lockedHost */
                    $lockedHost = Host::where('id', $hostId)->lockForUpdate()->firstOrFail();

                    if (! $lockedHost->is_active || ! $lockedHost->status->equals(HostOk::class)) {
                        throw ValidationException::withMessages([
                            'host_id' => [__('messages.host.not_active_or_available')],
                        ]);
                    }

                    $duplicateActiveName = VirtualMachine::where('user_id', $user->id)
                        ->where('host_id', $hostId)
                        ->where('name', $data['name'])
                        ->where('status', '!=', 'deleted')
                        ->lockForUpdate()
                        ->exists();

                    if ($duplicateActiveName) {
                        throw ValidationException::withMessages([
                            'name' => [__('validation.unique', ['attribute' => 'name'])],
                        ]);
                    }

                    // Authoritative capacity check under host row lock
                    $this->capacityGuard->check($lockedHost, $cpuCores, $ramMb, $diskGb);

                    // Select eligible pool(s) explicitly filtered by ip_version under the host row lock
                    $selectedPools = $this->selectProvisioningPools($hostId, $ipFamilies, $requiresNetworkLimits);

                    $v4Pool = null;
                    $v6Pool = null;
                    foreach ($selectedPools as $selectedPool) {
                        if ($selectedPool->ip_version === 4 && $v4Pool === null) {
                            $v4Pool = $selectedPool;
                        } elseif ($selectedPool->ip_version === 6 && $v6Pool === null) {
                            $v6Pool = $selectedPool;
                        }
                    }

                    $this->profileValidator()->validateProfileForCreation(
                        $allowedImage,
                        $instanceType,
                        $v4Pool,
                        $v6Pool,
                        $hasTenantCloudInit,
                    );

                    // Tenant isolation project name per user (UUID-based project assigned to user)
                    $incusProject = $user->ensureProjectName();

                    $vm = new VirtualMachine([
                        'user_id' => $user->id,
                        'host_id' => $hostId,
                        'name' => $data['name'],
                        'incus_project' => $incusProject,
                        'instance_type' => $instanceType,
                        'status' => Provisioning::class,
                        'network_status' => NetworkStatus::Assigned,
                        'ipv6_network_status' => in_array(6, $ipFamilies, true) ? NetworkStatus::Assigned : null,
                        'cpu_cores' => $cpuCores,
                        'ram_mb' => $ramMb,
                        'disk_gb' => $diskGb,
                        'os_image' => $data['os_image'],
                        'cloud_init' => $data['cloud_init'] ?? null,
                        'access_method' => AccessMethod::from($accessMethod),
                        'access_status' => AccessStatus::Pending,
                        'default_user' => $defaultUser,
                        'credential_revision' => 1,
                        'access_warnings' => $warnings !== [] ? $warnings : null,
                        'guest_password_set' => $guestPasswordSet,
                        'ssh_password_auth' => $sshPasswordAuth,
                    ]);
                    $vm->vps_plan_version_id = $vpsPlanVersionId;
                    $vm->net_download_mbps = $netDownloadMbps;
                    $vm->net_upload_mbps = $netUploadMbps;
                    $vm->save();

                    if ($sshKeyIds !== []) {
                        $vm->sshKeys()->sync($sshKeyIds);
                    }

                    if ($hashedPassword !== null) {
                        AccessProvision::create([
                            'vm_id' => $vm->id,
                            'credential_revision' => 1,
                            'hashed_password' => $hashedPassword,
                            'expires_at' => now()->addMinutes(Cast::int(config('provisioning.access_material_ttl_minutes', 30), 30)),
                        ]);
                    }

                    $spec = [
                        'name' => $data['name'],
                        'instance_type' => $instanceType,
                        'cpu_cores' => $cpuCores,
                        'ram_mb' => $ramMb,
                        'disk_gb' => $diskGb,
                        'os_image' => $data['os_image'],
                        'host_id' => $hostId,
                        'vps_plan_version_id' => $vpsPlanVersionId,
                        'net_download_mbps' => $netDownloadMbps,
                        'net_upload_mbps' => $netUploadMbps,
                    ];

                    $this->logger()->record(new AuditEntry(
                        action: AuditAction::VmCreateRequested,
                        outcome: AuditOutcome::Success,
                        subject: $vm,
                        tenantUserId: $vm->user_id,
                        visibility: 'tenant',
                        context: ['spec' => $spec],
                    ));

                    // Dynamically allocate IP address(es) synchronously with one shared NIC MAC (I5, I6)
                    $sharedMac = $this->ipService->generateMacAddress();
                    /** @var list<int> $allocationIds */
                    $allocationIds = [];
                    $v4Allocation = null;

                    foreach ($selectedPools as $selectedPool) {
                        try {
                            $allocation = $this->ipService->allocateIp($selectedPool, $vm, $user, $sharedMac);
                        } catch (IpPoolExhaustedException) {
                            if ($selectedPool->ip_version === 6) {
                                throw new Ipv6PoolUnavailableException;
                            }

                            throw ValidationException::withMessages([
                                'ip_pool' => ['no free IP on this compute node (No available IP addresses in pool)'],
                            ]);
                        }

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

                    // Dispatch async creation job after database transaction commits
                    ProvisionVmJob::dispatch($vm->id, $v4Allocation->id, $allocationIds)->afterCommit();

                    return $vm->fresh(['ipv4Allocation.pool', 'ipv6Allocation.pool', 'primaryAllocation.pool', 'host', 'vpsPlanVersion.vpsPlan', 'sshKeys']) ?? $vm;
                });
            });

            return [
                'vm' => $provisionedVm,
                'generated_password' => $generatedPassword,
            ];
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'quota' => ['A provisioning request is already being processed for your account. Please retry in a moment.'],
            ]);
        }
    }

    /**
     * Invoke the provisioning authorizer outside any database transaction or lock, bounded by the configured timeout.
     */
    private function authorizeProvisioning(VpsProvisioningAuthorizationRequest $authRequest): VpsProvisioningAuthorizationResult
    {
        $timeoutSeconds = max(1, Cast::int(config('vps.authorizer_timeout_seconds', 3), 3));
        $startedAtNs = hrtime(true);
        $hasPcntl = function_exists('pcntl_alarm')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal_get_handler');

        $previousAsync = false;
        $previousHandler = SIG_DFL;

        if ($hasPcntl) {
            $previousAsync = pcntl_async_signals(true);
            $previousHandler = pcntl_signal_get_handler(SIGALRM);
            pcntl_signal(SIGALRM, static function (): never {
                throw new RuntimeException('Provisioning authorizer timed out.');
            });
            pcntl_alarm($timeoutSeconds);
        }

        try {
            $result = $this->authorizer()->authorize($authRequest);
            $elapsedSeconds = (hrtime(true) - $startedAtNs) / 1_000_000_000;
            if ($elapsedSeconds > (float) $timeoutSeconds) {
                throw new RuntimeException('Provisioning authorizer exceeded configured timeout.');
            }

            return $result;
        } catch (Throwable $e) {
            throw new class('External authorization service is currently unavailable. (EXTENSION_AUTHORIZATION_UNAVAILABLE)', $e) extends HttpException
            {
                public function __construct(string $message, ?Throwable $previous = null)
                {
                    parent::__construct(503, $message, $previous);
                }

                public function render(): JsonResponse
                {
                    return response()->json([
                        'message' => $this->getMessage(),
                        'code' => 'EXTENSION_AUTHORIZATION_UNAVAILABLE',
                    ], 503);
                }
            };
        } finally {
            if ($hasPcntl) {
                pcntl_alarm(0);
                if ($previousHandler === SIG_IGN) {
                    pcntl_signal(SIGALRM, SIG_IGN);
                } elseif (is_callable($previousHandler)) {
                    pcntl_signal(SIGALRM, $previousHandler);
                } else {
                    pcntl_signal(SIGALRM, SIG_DFL);
                }
                pcntl_async_signals($previousAsync);
            }
        }
    }

    /**
     * Validate and normalize requested IP families (`[4]` or `[4, 6]`).
     *
     * @param  array<string, mixed>  $data
     * @return list<int>
     *
     * @throws ValidationException
     * @throws Ipv6OnlyNotSupportedException
     */
    private function extractAndValidateIpFamilies(array $data): array
    {
        if (! array_key_exists('ip_families', $data) || $data['ip_families'] === null) {
            return [4];
        }

        $raw = $data['ip_families'];
        if (! is_array($raw) || $raw === []) {
            throw ValidationException::withMessages([
                'ip_families' => ['The ip_families field must be a non-empty list containing 4 or [4, 6].'],
            ]);
        }

        $families = [];
        foreach ($raw as $family) {
            if (! is_int($family) || ! in_array($family, [4, 6], true)) {
                throw ValidationException::withMessages([
                    'ip_families' => ['The ip_families field only supports IP versions 4 and 6.'],
                ]);
            }

            if (in_array($family, $families, true)) {
                throw ValidationException::withMessages([
                    'ip_families' => ['Duplicate IP families are not allowed in ip_families.'],
                ]);
            }

            $families[] = $family;
        }

        sort($families);

        if ($families === [6]) {
            throw new Ipv6OnlyNotSupportedException;
        }

        return $families;
    }

    /**
     * Extract and deduplicate integer SSH key IDs from provisioning input.
     *
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function extractSshKeyIds(array $data): array
    {
        $raw = $data['ssh_key_ids'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $ids[] = $value;
            } elseif (is_string($value) && ctype_digit($value)) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Select eligible IP pool(s) for provisioning under the host lock, explicitly filtered by ip_version.
     *
     * @param  list<int>  $ipFamilies
     * @return list<IpPool>
     *
     * @throws ValidationException
     * @throws Ipv6PoolUnavailableException
     */
    private function selectProvisioningPools(int $hostId, array $ipFamilies, bool $requiresNetworkLimits): array
    {
        /** @var Collection<int, IpPool> $v4Pools */
        $v4Pools = IpPool::where('host_id', $hostId)
            ->where('active', true)
            ->where('ip_version', 4)
            ->orderBy('id', 'asc')
            ->get();

        $this->ipService->attachUtilizationToPools($v4Pools);

        /** @var list<IpPool> $eligibleV4 */
        $eligibleV4 = [];
        /** @var list<IpPool> $unsupportedLimitV4 */
        $unsupportedLimitV4 = [];

        foreach ($v4Pools as $candidate) {
            /** @var array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}|null $util */
            $util = $candidate->utilization;
            if ($util === null || ! $util['has_free']) {
                continue;
            }

            // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
            if ($requiresNetworkLimits && in_array($candidate->network_mode, ['manual', 'macvlan'], true)) {
                $unsupportedLimitV4[] = $candidate;

                continue;
            }

            $eligibleV4[] = $candidate;
        }

        if ($ipFamilies === [4]) {
            if ($eligibleV4 === []) {
                if ($requiresNetworkLimits && $unsupportedLimitV4 !== []) {
                    throw $this->validationExceptionWithCode(
                        'ip_pool',
                        'Network bandwidth limits are not supported by manual or macvlan IP pools.',
                        'NETWORK_LIMIT_NOT_SUPPORTED_MODE',
                    );
                }

                throw ValidationException::withMessages([
                    'ip_pool' => ['no free IP on this compute node (No available IP addresses in pool)'],
                ]);
            }

            return [$eligibleV4[0]];
        }

        if ($eligibleV4 === [] && ! ($requiresNetworkLimits && $unsupportedLimitV4 !== [])) {
            throw ValidationException::withMessages([
                'ip_pool' => ['no free IP on this compute node (No available IP addresses in pool)'],
            ]);
        }

        /** @var Collection<int, IpPool> $v6Pools */
        $v6Pools = IpPool::where('host_id', $hostId)
            ->where('active', true)
            ->where('ip_version', 6)
            ->orderBy('id', 'asc')
            ->get();

        $this->ipService->attachUtilizationToPools($v6Pools);

        /** @var list<IpPool> $eligibleV6 */
        $eligibleV6 = [];
        /** @var list<IpPool> $unsupportedLimitV6 */
        $unsupportedLimitV6 = [];

        foreach ($v6Pools as $candidate) {
            /** @var array{total: int, allocated: int, cooling: int, free: int, percent: float, has_free: bool, capped: bool}|null $util */
            $util = $candidate->utilization;
            if ($util === null || ! $util['has_free']) {
                continue;
            }

            // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
            if ($requiresNetworkLimits && in_array($candidate->network_mode, ['manual', 'macvlan'], true)) {
                $unsupportedLimitV6[] = $candidate;

                continue;
            }

            $eligibleV6[] = $candidate;
        }

        foreach ($eligibleV4 as $v4Pool) {
            foreach ($eligibleV6 as $v6Pool) {
                if (
                    $v4Pool->network_mode === $v6Pool->network_mode
                    && $v4Pool->parent_interface === $v6Pool->parent_interface
                ) {
                    return [$v4Pool, $v6Pool];
                }
            }
        }

        if ($requiresNetworkLimits && $unsupportedLimitV4 !== [] && $unsupportedLimitV6 !== []) {
            foreach ($unsupportedLimitV4 as $v4Pool) {
                foreach ($unsupportedLimitV6 as $v6Pool) {
                    if (
                        $v4Pool->network_mode === $v6Pool->network_mode
                        && $v4Pool->parent_interface === $v6Pool->parent_interface
                    ) {
                        throw $this->validationExceptionWithCode(
                            'ip_pool',
                            'Network bandwidth limits are not supported by manual or macvlan IP pools.',
                            'NETWORK_LIMIT_NOT_SUPPORTED_MODE',
                        );
                    }
                }
            }
        }

        if ($eligibleV4 === []) {
            throw $this->validationExceptionWithCode(
                'ip_pool',
                'Network bandwidth limits are not supported by manual or macvlan IP pools.',
                'NETWORK_LIMIT_NOT_SUPPORTED_MODE',
            );
        }

        throw new Ipv6PoolUnavailableException;
    }

    /**
     * Build a ValidationException with a structured JSON error code for HTTP 422 responses.
     */
    private function validationExceptionWithCode(string $field, string $message, string $code): ValidationException
    {
        $exception = ValidationException::withMessages([
            $field => [$message],
        ]);
        $exception->response = response()->json([
            'message' => $message,
            'code' => $code,
            'errors' => $exception->errors(),
        ], 422);

        return $exception;
    }
}
