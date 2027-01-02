<?php

declare(strict_types=1);

namespace App\Services\Vps;

use App\DTO\Vps\PlanChangeTargetDTO;
use App\Enums\Hypervisor\ResourceKind;
use App\Enums\Hypervisor\ResourceUpdateVerdict;
use App\Exceptions\DriverUnavailableException;
use App\Exceptions\NoHypervisorAvailableException;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\SystemSetting;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanChange;
use App\Models\VpsPlanVersion;
use App\Services\HostCapacityGuard;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Host\Ok as HostOk;
use App\States\Vm\Running as VmRunning;
use App\States\Vm\Stopped as VmStopped;
use App\States\VpsPlan\Published as PlanPublished;
use App\States\VpsPlanChange\VpsPlanChangeState;
use App\States\VpsPlanVersion\Draft as VersionDraft;
use App\States\VpsPlanVersion\Published as VersionPublished;
use App\Support\Cast;
use App\ValueObjects\Hypervisor\InstanceResourceSpec;
use App\ValueObjects\Hypervisor\NetworkLimitsSpec;

/**
 * Shared preflight validator evaluating whether a virtual machine can transition
 * to a target VPS plan version (used by targets, preview, and request flows).
 */
final class VpsPlanChangeValidator
{
    public function __construct(
        private readonly HostCapacityGuard $capacityGuard = new HostCapacityGuard,
        private readonly ResourceReservationService $reservationService = new ResourceReservationService,
        private readonly HypervisorManager $hypervisorManager = new HypervisorManager,
    ) {}

    /**
     * Evaluate plan-change eligibility against the VM's actual columns, quotas, capacity,
     * IP pool networking mode, and (unless skipped) hypervisor driver capability assessment.
     *
     * @return array{
     *     can_submit: bool,
     *     requires_shutdown: bool,
     *     changes: array{
     *         cpu: string,
     *         ram: string,
     *         disk: string,
     *         net_download: string,
     *         net_upload: string,
     *         auto_snapshots: string,
     *     },
     *     blocking_reasons: list<array{code: string, message: string, kind?: string}>,
     *     warnings: list<string>,
     * }
     */
    public function validate(
        VirtualMachine $vm,
        VpsPlanVersion|PlanChangeTargetDTO $target,
        bool $isAdmin = false,
        bool $skipDriverAssessment = false,
        ?int $excludeChangeId = null,
        bool $useLocks = false,
    ): array {
        $resolvedTarget = $target instanceof PlanChangeTargetDTO
            ? $target
            : PlanChangeTargetDTO::fromVersion($target);

        /** @var list<array{code: string, message: string, kind?: string}> $blockingReasons */
        $blockingReasons = [];
        /** @var list<string> $warnings */
        $warnings = [];
        $requiresShutdown = false;

        $fromVersion = $vm->vps_plan_version_id !== null
            ? ($vm->relationLoaded('vpsPlanVersion') ? $vm->vpsPlanVersion : $vm->vpsPlanVersion()->first())
            : null;
        [$autoSnapshotsDiff, $autoWarning] = $this->evaluateAutoSnapshots($fromVersion, $resolvedTarget);

        $changes = [
            ResourceKind::Cpu->value => $this->compareInt((int) $vm->cpu_cores, $resolvedTarget->cpuCores),
            ResourceKind::Ram->value => $this->compareInt((int) $vm->ram_mb, $resolvedTarget->ramMb),
            ResourceKind::Disk->value => $this->compareInt((int) $vm->disk_gb, $resolvedTarget->diskGb),
            ResourceKind::NetDownload->value => $this->compareNullableInt($vm->net_download_mbps, $resolvedTarget->netDownloadMbps),
            ResourceKind::NetUpload->value => $this->compareNullableInt($vm->net_upload_mbps, $resolvedTarget->netUploadMbps),
            'auto_snapshots' => $autoSnapshotsDiff,
        ];

        if ($resolvedTarget->diskGb > (int) $vm->disk_gb) {
            $warnings[] = 'DISK_GUEST_RESIZE_MAY_BE_REQUIRED';
        }
        if ($autoWarning !== null) {
            $warnings[] = $autoWarning;
        }

        // 1. VM administrative suspension & lifecycle state check
        if ($vm->isSuspended()) {
            $blockingReasons[] = ['code' => 'VM_ADMINISTRATIVELY_SUSPENDED', 'message' => Cast::string(__('messages.vm.administratively_suspended'))];
        }
        $vmStateSupported = $vm->status->equals(VmRunning::class) || $vm->status->equals(VmStopped::class);
        if (! $vmStateSupported) {
            $blockingReasons[] = ['code' => 'VM_STATE_NOT_SUPPORTED', 'message' => 'Plan changes are only supported when the virtual machine is running or stopped.'];
        }

        // 2. Single active plan change per VM
        $activeChangeQuery = VpsPlanChange::query()
            ->where('virtual_machine_id', $vm->id)
            ->whereIn('status', VpsPlanChangeState::activeValues());

        if ($excludeChangeId !== null) {
            $activeChangeQuery->where('id', '!=', $excludeChangeId);
        }

        if ($activeChangeQuery->exists()) {
            $blockingReasons[] = [
                'code' => 'ANOTHER_CHANGE_IN_PROGRESS',
                'message' => 'Another plan change is already in progress for this virtual machine.',
            ];
        }

        // 3 & 4. Mode isolation & plan/version availability
        if ($resolvedTarget->isCustom()) {
            if ($vm->vps_plan_version_id !== null) {
                $blockingReasons[] = [
                    'code' => 'PLAN_TO_CUSTOM_NOT_ALLOWED',
                    'message' => 'Plan-based instances cannot be switched to custom resources.',
                ];
            } elseif (! $isAdmin && ! SystemSetting::isTenantCustomResourcesAllowed()) {
                $blockingReasons[] = [
                    'code' => 'CUSTOM_RESOURCES_NOT_ALLOWED',
                    'message' => 'Custom resource changes are currently disabled for tenant accounts.',
                ];
            }

            $isNoChange = $resolvedTarget->cpuCores === (int) $vm->cpu_cores
                && $resolvedTarget->ramMb === (int) $vm->ram_mb
                && $resolvedTarget->diskGb === (int) $vm->disk_gb
                && $resolvedTarget->instanceType === $vm->instance_type;

            if ($isNoChange) {
                $blockingReasons[] = [
                    'code' => 'NO_CHANGE',
                    'message' => 'The virtual machine already matches the target resources.',
                ];
            }
        } else {
            /** @var VpsPlanVersion $targetVersion */
            $targetVersion = $resolvedTarget->version;

            if ($vm->vps_plan_version_id === null) {
                $blockingReasons[] = [
                    'code' => 'CUSTOM_TO_PLAN_NOT_ALLOWED',
                    'message' => 'Custom-resource instances cannot be switched to a VPS plan.',
                ];
            }

            /** @var VpsPlan|null $plan */
            $plan = $targetVersion->relationLoaded('vpsPlan')
                ? $targetVersion->getRelation('vpsPlan')
                : $targetVersion->vpsPlan()->first();

            if (! $isAdmin) {
                if ($plan === null || ! $plan->status->equals(PlanPublished::class)) {
                    $blockingReasons[] = [
                        'code' => 'PLAN_NOT_AVAILABLE',
                        'message' => 'The selected VPS plan is not available.',
                    ];
                } elseif (! $targetVersion->status->equals(VersionPublished::class) || $plan->current_version_id !== $targetVersion->id) {
                    $blockingReasons[] = [
                        'code' => 'VERSION_NOT_AVAILABLE',
                        'message' => 'The selected VPS plan version is not currently published.',
                    ];
                }
            } elseif ($plan === null || ! $plan->status->equals(PlanPublished::class)) {
                $blockingReasons[] = [
                    'code' => 'VERSION_NOT_AVAILABLE',
                    'message' => 'The selected VPS plan version does not belong to an active published plan.',
                ];
            } elseif ($targetVersion->status->equals(VersionDraft::class)) {
                $blockingReasons[] = [
                    'code' => 'VERSION_NOT_AVAILABLE',
                    'message' => 'Draft VPS plan versions cannot be applied to a virtual machine.',
                ];
            }

            // 5. No-op change check against actual VM columns and current plan version ID
            $profileMatchesActual = (int) $vm->cpu_cores === $resolvedTarget->cpuCores
                && (int) $vm->ram_mb === $resolvedTarget->ramMb
                && (int) $vm->disk_gb === $resolvedTarget->diskGb
                && $vm->instance_type === $resolvedTarget->instanceType
                && $vm->net_download_mbps === $resolvedTarget->netDownloadMbps
                && $vm->net_upload_mbps === $resolvedTarget->netUploadMbps;

            $isNoChange = $profileMatchesActual && $vm->vps_plan_version_id === $targetVersion->id;
            if ($isNoChange) {
                $blockingReasons[] = [
                    'code' => 'NO_CHANGE',
                    'message' => 'The virtual machine already matches the target plan version.',
                ];
            }
        }

        // 6. Instance type compatibility
        $instanceTypeMismatch = $resolvedTarget->instanceType !== $vm->instance_type;
        if ($instanceTypeMismatch) {
            $blockingReasons[] = [
                'code' => 'INSTANCE_TYPE_MISMATCH',
                'message' => 'Cannot change between virtual-machine and container instance types.',
            ];
        }

        // 7. Disk shrink prohibition
        $isDiskShrink = $resolvedTarget->diskGb < (int) $vm->disk_gb;
        if ($isDiskShrink) {
            $blockingReasons[] = [
                'code' => 'DISK_SHRINK_NOT_SUPPORTED',
                'message' => 'Shrinking root disk storage is not supported.',
            ];
        }

        // 8. Tenant resource quota check (Spec 9.3)
        (new VpsPlanChangeQuotaChecker($this->reservationService))
            ->check($vm, $resolvedTarget, $excludeChangeId, $blockingReasons, $useLocks);

        // 9 & 11. Host reachability and capacity check
        /** @var Host|null $host */
        $host = $vm->relationLoaded('host')
            ? $vm->getRelation('host')
            : $vm->host()->first();

        $hostAvailableInDb = $host !== null && $host->is_active && $host->status->equals(HostOk::class);
        if (! $hostAvailableInDb) {
            $blockingReasons[] = [
                'code' => 'HOST_UNREACHABLE',
                'message' => Cast::string(__('messages.host.not_active_or_available')),
            ];
        }

        $targetNetwork = ($resolvedTarget->netDownloadMbps !== null || $resolvedTarget->netUploadMbps !== null)
            ? new NetworkLimitsSpec(
                downloadMbps: $resolvedTarget->netDownloadMbps,
                uploadMbps: $resolvedTarget->netUploadMbps,
            )
            : null;

        $targetSpec = new InstanceResourceSpec(
            cpuCores: $resolvedTarget->cpuCores,
            ramMb: $resolvedTarget->ramMb,
            diskGb: $resolvedTarget->diskGb,
            instanceType: $resolvedTarget->instanceType->value,
            network: $targetNetwork,
        );

        if ($host !== null) {
            $capacityResult = $this->capacityGuard->checkChange($host, $vm, $targetSpec, $excludeChangeId, lock: $useLocks);
            if (! $capacityResult->allowed) {
                $blockingReasons[] = [
                    'code' => 'HOST_CAPACITY_EXCEEDED',
                    'message' => $capacityResult->message ?? Cast::string(__('messages.host.insufficient_capacity')),
                ];
            }
        }

        // 10. Manual/macvlan IP pool network-limit restriction
        if ($targetNetwork !== null) {
            /** @var IpAllocation|null $primaryAllocation */
            $primaryAllocation = $vm->relationLoaded('primaryAllocation')
                ? $vm->getRelation('primaryAllocation')
                : $vm->primaryAllocation()->with('pool')->first();

            /** @var IpPool|null $pool */
            $pool = $primaryAllocation !== null
                ? ($primaryAllocation->relationLoaded('pool')
                    ? $primaryAllocation->getRelation('pool')
                    : $primaryAllocation->pool()->first())
                : null;

            // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
            if ($pool !== null && ! $pool->network_mode->supportsBandwidthLimits()) {
                $blockingReasons[] = [
                    'code' => 'NETWORK_LIMIT_NOT_SUPPORTED_MODE',
                    'message' => sprintf('Network bandwidth limits are not supported when the instance uses a %s-mode IP pool.', $pool->network_mode->value),
                ];
            }
        }

        // 12. Hypervisor driver capability assessment
        if (! $skipDriverAssessment && $hostAvailableInDb && $vmStateSupported && ! $instanceTypeMismatch && ! $isNoChange) {
            try {
                $driver = $this->hypervisorManager->driverForVm($vm);
                $assessment = $driver->assessResourceUpdate($vm, $targetSpec);

                if ($assessment->requiresStop()) {
                    $requiresShutdown = true;
                    $blockingReasons[] = [
                        'code' => 'REQUIRES_SHUTDOWN_NOT_SUPPORTED',
                        'message' => 'This resource change requires stopping the instance first.',
                    ];
                }

                $addedNoNic = false;
                foreach ($assessment->verdicts as $kind => $verdict) {
                    if ($verdict !== ResourceUpdateVerdict::Unsupported) {
                        continue;
                    }

                    $reason = $assessment->reasons[$kind] ?? null;

                    if ($reason === 'DISK_SHRINK' && $isDiskShrink) {
                        continue;
                    }

                    if ($reason === 'NETWORK_LIMIT_NO_NIC') {
                        if (! $addedNoNic) {
                            $addedNoNic = true;
                            $blockingReasons[] = [
                                'code' => 'NETWORK_LIMIT_NO_NIC',
                                'message' => 'Network bandwidth limits require a local NIC device on the instance.',
                            ];
                        }

                        continue;
                    }

                    $blockingReasons[] = [
                        'code' => 'DRIVER_OPERATION_UNSUPPORTED',
                        'kind' => $kind,
                        'message' => $reason !== null && $reason !== ''
                            ? sprintf('Hypervisor driver does not support updating %s (%s).', $kind, $reason)
                            : sprintf('Hypervisor driver does not support updating %s.', $kind),
                    ];
                }
            } catch (DriverUnavailableException|NoHypervisorAvailableException) {
                $blockingReasons[] = [
                    'code' => 'HOST_UNREACHABLE',
                    'message' => 'The compute host is currently unreachable.',
                ];
            }
        }

        return [
            'can_submit' => $blockingReasons === [],
            'requires_shutdown' => $requiresShutdown,
            'changes' => $changes,
            'blocking_reasons' => $blockingReasons,
            'warnings' => $warnings,
        ];
    }

    private function compareInt(int $current, int $target): string
    {
        return match (true) {
            $target > $current => 'increase',
            $target < $current => 'decrease',
            default => 'unchanged',
        };
    }

    private function compareNullableInt(?int $current, ?int $target): string
    {
        if ($current === null) {
            return $target === null ? 'unchanged' : 'set';
        }

        return $target === null ? 'remove' : $this->compareInt($current, $target);
    }

    /** @return array{0: string, 1: string|null} */
    private function evaluateAutoSnapshots(?VpsPlanVersion $fromVersion, PlanChangeTargetDTO $target): array
    {
        $fromFreq = $fromVersion?->auto_snapshot_frequency?->value;
        $fromRet = $fromVersion?->auto_snapshot_retention;
        $toFreq = $target->autoSnapshotFrequency?->value;
        $toRet = $target->autoSnapshotRetention;
        $fromEnabled = $fromFreq !== null && $fromRet !== null;
        $toEnabled = $toFreq !== null && $toRet !== null;

        if (! $fromEnabled && ! $toEnabled) {
            return ['unchanged', null];
        }
        if (! $fromEnabled) {
            return ['added', null];
        }
        if (! $toEnabled) {
            return ['removed', 'AUTO_SNAPSHOTS_DISABLED'];
        }
        $warning = $toRet < $fromRet ? 'AUTO_SNAPSHOTS_RETENTION_REDUCED' : null;

        return [$fromFreq === $toFreq && $fromRet === $toRet ? 'unchanged' : 'changed', $warning];
    }
}
