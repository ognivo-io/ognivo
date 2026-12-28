<?php

declare(strict_types=1);

namespace App\Jobs\Concerns;

use App\Enums\NetworkStatus;
use App\Models\IpAllocation;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared hypervisor network observation and transient failure helpers for VM jobs.
 */
trait InteractsWithHypervisorNetwork
{
    /**
     * Evaluate observed hypervisor network state per requested IP family against assigned addresses and pool modes.
     *
     * @param  list<int>|int|null  $allocationIds
     * @param  array<string, mixed>  $state
     * @return array{
     *     status: NetworkStatus,
     *     observed_ip: string|null,
     *     elapsed: int,
     *     wait_limit: int,
     *     poll_interval: int,
     *     all_terminal: bool,
     *     ipv4: array{requested: bool, status: NetworkStatus|null, observed_ip: string|null, observed_ips: list<string>, elapsed: int},
     *     ipv6: array{requested: bool, status: NetworkStatus|null, observed_ip: string|null, observed_ips: list<string>, elapsed: int},
     * }
     */
    protected function evaluateNetworkObservation(VirtualMachine $vm, array|int|null $allocationIds, array $state): array
    {
        /** @var array<string, mixed> $network */
        $network = isset($state['network']) && is_array($state['network']) ? $state['network'] : [];
        $observedByFamily = $this->extractObservedAddressesByFamily($vm, $network);

        $waitLimitConfig = config('provisioning.network_wait_seconds');
        $waitLimit = is_numeric($waitLimitConfig) ? (int) $waitLimitConfig : 120;

        $pollIntervalConfig = config('provisioning.poll_interval_seconds');
        $pollInterval = is_numeric($pollIntervalConfig) ? (int) $pollIntervalConfig : 10;

        $allocationsByFamily = $this->resolveAllocationsByFamily($vm, $allocationIds);
        $waitTimestampsDirty = false;

        $ipv4Result = $this->evaluateFamilyObservation(
            vm: $vm,
            family: 4,
            assignedIp: $this->normalizeIpAddress($vm->ipv4_address),
            allocation: $allocationsByFamily[4],
            observedIps: $observedByFamily[4],
            waitLimit: $waitLimit,
            waitTimestampsDirty: $waitTimestampsDirty,
        );

        $ipv6Result = $this->evaluateFamilyObservation(
            vm: $vm,
            family: 6,
            assignedIp: $this->normalizeIpAddress($vm->ipv6_address),
            allocation: $allocationsByFamily[6],
            observedIps: $observedByFamily[6],
            waitLimit: $waitLimit,
            waitTimestampsDirty: $waitTimestampsDirty,
        );

        if ($waitTimestampsDirty) {
            $vm->save();
        }

        $allTerminal = (! $ipv4Result['requested'] || $this->isTerminalNetworkStatus($ipv4Result['status']))
            && (! $ipv6Result['requested'] || $this->isTerminalNetworkStatus($ipv6Result['status']));

        if ($ipv4Result['requested'] && $ipv4Result['status'] !== null) {
            $primaryStatus = $ipv4Result['status'];
            $primaryObservedIp = $ipv4Result['observed_ip'];
            $primaryElapsed = $ipv4Result['elapsed'];
        } elseif ($ipv6Result['requested'] && $ipv6Result['status'] !== null) {
            $primaryStatus = $ipv6Result['status'];
            $primaryObservedIp = $ipv6Result['observed_ip'];
            $primaryElapsed = $ipv6Result['elapsed'];
        } else {
            $primaryStatus = NetworkStatus::Unverified;
            $primaryObservedIp = $observedByFamily[4][0] ?? null;
            $primaryElapsed = 0;
        }

        return [
            'status' => $primaryStatus,
            'observed_ip' => $primaryObservedIp,
            'elapsed' => $primaryElapsed,
            'wait_limit' => $waitLimit,
            'poll_interval' => $pollInterval,
            'all_terminal' => $allTerminal,
            'ipv4' => $ipv4Result,
            'ipv6' => $ipv6Result,
        ];
    }

    /**
     * Determine whether every requested IP family on the VM has reached a terminal network status.
     */
    protected function areAllRequestedNetworkFamiliesTerminal(VirtualMachine $vm): bool
    {
        $v4Requested = $this->normalizeIpAddress($vm->ipv4_address) !== null;
        $v6Requested = $this->normalizeIpAddress($vm->ipv6_address) !== null;

        if ($v4Requested && ! $this->isTerminalNetworkStatus($vm->network_status)) {
            return false;
        }

        if ($v6Requested && ! $this->isTerminalNetworkStatus($vm->ipv6_network_status)) {
            return false;
        }

        if (! $v4Requested && ! $v6Requested) {
            return $this->isTerminalNetworkStatus($vm->network_status);
        }

        return true;
    }

    /**
     * Apply per-family terminal statuses from an observation result onto the VM model without saving.
     *
     * Waiting families retain their existing non-terminal status (Assigned/Waiting) until they become terminal.
     *
     * @param  array{
     *     status: NetworkStatus,
     *     observed_ip: string|null,
     *     elapsed: int,
     *     wait_limit: int,
     *     poll_interval: int,
     *     all_terminal: bool,
     *     ipv4: array{requested: bool, status: NetworkStatus|null, observed_ip: string|null, observed_ips: list<string>, elapsed: int},
     *     ipv6: array{requested: bool, status: NetworkStatus|null, observed_ip: string|null, observed_ips: list<string>, elapsed: int},
     * }  $observation
     */
    protected function applyNetworkObservation(VirtualMachine $vm, array $observation): void
    {
        $ipv4 = $observation['ipv4'];
        if ($ipv4['requested'] && $this->isTerminalNetworkStatus($ipv4['status'])) {
            $vm->network_status = $ipv4['status'];
        } elseif (! $ipv4['requested'] && ! $observation['ipv6']['requested'] && $this->isTerminalNetworkStatus($observation['status'])) {
            $vm->network_status = $observation['status'];
        }

        $ipv6 = $observation['ipv6'];
        if ($ipv6['requested'] && $this->isTerminalNetworkStatus($ipv6['status'])) {
            $vm->ipv6_network_status = $ipv6['status'];
        }

        /** @var array<string, mixed> $metadata */
        $metadata = is_array($vm->metadata) ? $vm->metadata : [];
        /** @var array<string, list<string>> $observedIps */
        $observedIps = isset($metadata['observed_ips']) && is_array($metadata['observed_ips'])
            ? $metadata['observed_ips']
            : [];
        $observedDirty = false;

        foreach ([4 => $ipv4, 6 => $ipv6] as $family => $result) {
            if (! $result['requested'] || ! $this->isTerminalNetworkStatus($result['status'])) {
                continue;
            }

            $key = (string) $family;
            if (in_array($result['status'], [NetworkStatus::Observed, NetworkStatus::Mismatch], true) && $result['observed_ips'] !== []) {
                $observedIps[$key] = $result['observed_ips'];
                $observedDirty = true;
            } elseif (array_key_exists($key, $observedIps)) {
                unset($observedIps[$key]);
                $observedDirty = true;
            }
        }

        if ($observedDirty) {
            if ($observedIps === []) {
                unset($metadata['observed_ips']);
            } else {
                $metadata['observed_ips'] = $observedIps;
            }
            $vm->metadata = $metadata;
        }
    }

    /**
     * Log the terminal observation outcome for each requested family.
     *
     * @param  array{
     *     status: NetworkStatus,
     *     observed_ip: string|null,
     *     elapsed: int,
     *     wait_limit: int,
     *     poll_interval: int,
     *     all_terminal: bool,
     *     ipv4: array{requested: bool, status: NetworkStatus|null, observed_ip: string|null, observed_ips: list<string>, elapsed: int},
     *     ipv6: array{requested: bool, status: NetworkStatus|null, observed_ip: string|null, observed_ips: list<string>, elapsed: int},
     * }  $observation
     */
    protected function logCompletedNetworkObservation(VirtualMachine $vm, array $observation, string $phaseLabel): void
    {
        $families = [
            4 => ['label' => 'IPv4', 'assigned' => $vm->ipv4_address, 'wait_started_at' => $vm->network_wait_started_at, 'result' => $observation['ipv4']],
            6 => ['label' => 'IPv6', 'assigned' => $vm->ipv6_address, 'wait_started_at' => $vm->ipv6_network_wait_started_at, 'result' => $observation['ipv6']],
        ];

        foreach ($families as $entry) {
            $result = $entry['result'];
            if (! $result['requested'] || $result['status'] === null) {
                continue;
            }

            if ($result['status'] === NetworkStatus::Observed) {
                Log::info(sprintf('VM #%d (%s) %s network observed (%s): %s. %s complete.', $vm->id, $vm->name, $entry['label'], $phaseLabel, $result['observed_ip'] ?? '', $phaseLabel));

                continue;
            }

            if ($result['status'] === NetworkStatus::Mismatch) {
                Log::warning(sprintf('VM #%d (%s) %s IP mismatch (%s): expected %s, observed %s.', $vm->id, $vm->name, $entry['label'], $phaseLabel, $entry['assigned'] ?? '', $result['observed_ip'] ?? ''));

                continue;
            }

            if ($entry['wait_started_at'] !== null && $result['elapsed'] >= $observation['wait_limit']) {
                Log::info(sprintf('VM #%d (%s) %s completed (%s) with unverified network status after %ds timeout.', $vm->id, $vm->name, $entry['label'], $phaseLabel, $observation['wait_limit']));
            } else {
                Log::info(sprintf('VM #%d (%s) %s in manual network mode completed (%s) with unverified status.', $vm->id, $vm->name, $entry['label'], $phaseLabel));
            }
        }
    }

    /**
     * Evaluate observation state for a single IP family (4 or 6).
     *
     * @param  4|6  $family
     * @param  list<string>  $observedIps
     * @return array{requested: bool, status: NetworkStatus|null, observed_ip: string|null, observed_ips: list<string>, elapsed: int}
     */
    private function evaluateFamilyObservation(
        VirtualMachine $vm,
        int $family,
        ?string $assignedIp,
        ?IpAllocation $allocation,
        array $observedIps,
        int $waitLimit,
        bool &$waitTimestampsDirty,
    ): array {
        if ($assignedIp === null) {
            return [
                'requested' => false,
                'status' => null,
                'observed_ip' => $observedIps[0] ?? null,
                'observed_ips' => $observedIps,
                'elapsed' => 0,
            ];
        }

        if ($allocation?->pool?->network_mode->isManual()) {
            return [
                'requested' => true,
                'status' => NetworkStatus::Unverified,
                'observed_ip' => $observedIps[0] ?? null,
                'observed_ips' => $observedIps,
                'elapsed' => 0,
            ];
        }

        if (in_array($assignedIp, $observedIps, true)) {
            return [
                'requested' => true,
                'status' => NetworkStatus::Observed,
                'observed_ip' => $assignedIp,
                'observed_ips' => $observedIps,
                'elapsed' => 0,
            ];
        }

        if ($observedIps !== []) {
            if ($allocation?->pool?->network_mode->isLayer2() === true) {
                $elapsed = $this->resolveWaitElapsedSeconds($vm, $family, $waitTimestampsDirty);

                if ($elapsed < $waitLimit) {
                    return [
                        'requested' => true,
                        'status' => NetworkStatus::Waiting,
                        'observed_ip' => $observedIps[0],
                        'observed_ips' => $observedIps,
                        'elapsed' => $elapsed,
                    ];
                }
            }

            return [
                'requested' => true,
                'status' => NetworkStatus::Mismatch,
                'observed_ip' => $observedIps[0],
                'observed_ips' => $observedIps,
                'elapsed' => 0,
            ];
        }

        $elapsed = $this->resolveWaitElapsedSeconds($vm, $family, $waitTimestampsDirty);

        return [
            'requested' => true,
            'status' => $elapsed >= $waitLimit ? NetworkStatus::Unverified : NetworkStatus::Waiting,
            'observed_ip' => null,
            'observed_ips' => [],
            'elapsed' => $elapsed,
        ];
    }

    /**
     * Resolve elapsed wait seconds for a family, initializing its wait timestamp on first observation.
     *
     * @param  4|6  $family
     */
    private function resolveWaitElapsedSeconds(VirtualMachine $vm, int $family, bool &$waitTimestampsDirty): int
    {
        $waitStartedAt = $family === 4 ? $vm->network_wait_started_at : $vm->ipv6_network_wait_started_at;
        if ($waitStartedAt === null) {
            $waitStartedAt = Carbon::now();
            if ($family === 4) {
                $vm->network_wait_started_at = $waitStartedAt;
            } else {
                $vm->ipv6_network_wait_started_at = $waitStartedAt;
            }
            $waitTimestampsDirty = true;
        }

        return max(0, now()->getTimestamp() - $waitStartedAt->getTimestamp());
    }

    /**
     * Resolve active allocations keyed by IP family (4 or 6).
     *
     * @param  list<int>|int|null  $allocationIds
     * @return array{4: IpAllocation|null, 6: IpAllocation|null}
     */
    private function resolveAllocationsByFamily(VirtualMachine $vm, array|int|null $allocationIds): array
    {
        $ids = match (true) {
            is_int($allocationIds) => [$allocationIds],
            is_array($allocationIds) => array_map('intval', $allocationIds),
            default => [],
        };

        /** @var array{4: IpAllocation|null, 6: IpAllocation|null} $byFamily */
        $byFamily = [4 => null, 6 => null];

        if ($ids !== []) {
            $loaded = IpAllocation::with('pool')->whereIn('id', $ids)->get();
            foreach ($loaded as $allocation) {
                $family = $allocation->pool->ip_version;
                if ($family === 4 || $family === 6) {
                    $byFamily[$family] ??= $allocation;
                }
            }
        }

        if ($byFamily[4] === null) {
            $v4 = $vm->relationLoaded('ipv4Allocation')
                ? $vm->getRelation('ipv4Allocation')
                : $vm->ipv4Allocation()->with('pool')->first();
            if ($v4 instanceof IpAllocation) {
                $v4->loadMissing('pool');
                $byFamily[4] = $v4;
            }
        }

        if ($byFamily[6] === null) {
            $v6 = $vm->relationLoaded('ipv6Allocation')
                ? $vm->getRelation('ipv6Allocation')
                : $vm->ipv6Allocation()->with('pool')->first();
            if ($v6 instanceof IpAllocation) {
                $v6->loadMissing('pool');
                $byFamily[6] = $v6;
            }
        }

        return $byFamily;
    }

    private function isTerminalNetworkStatus(?NetworkStatus $status): bool
    {
        return in_array($status, [
            NetworkStatus::Observed,
            NetworkStatus::Unverified,
            NetworkStatus::Mismatch,
        ], true);
    }

    private function normalizeIpAddress(?string $ip): ?string
    {
        if ($ip === null) {
            return null;
        }

        $trimmed = trim($ip);
        if ($trimmed === '') {
            return null;
        }

        try {
            return IpAddress::fromString($trimmed)->toString();
        } catch (InvalidIpAddressException) {
            return $trimmed;
        }
    }

    /**
     * Determine if an exception represents a transient failure that should be retried.
     */
    protected function isTransient(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        if ($e instanceof RequestException) {
            $status = $e->response->status();

            if ($status === 408 || $status === 429) {
                return true;
            }

            return $status >= 500;
        }

        $message = strtolower($e->getMessage());
        foreach (['timeout', 'timed out', 'connection refused', 'connection reset', 'temporarily unavailable', '502 bad gateway', '503 service unavailable', '504 gateway timeout'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        if (str_contains($message, 'permanent') || str_contains($message, 'rejected')) {
            return false;
        }

        return true;
    }

    /**
     * Extract normalized global observed addresses per IP family (4 and 6) from Incus network state.
     *
     * Reads only the guest adapter's primary interface when present in $network, falling back to
     * all non-loopback interfaces only when that primary interface is absent.
     *
     * @param  array<string, mixed>  $network
     * @return array{4: list<string>, 6: list<string>}
     */
    protected function extractObservedAddressesByFamily(VirtualMachine $vm, array $network): array
    {
        $primaryInterface = app(GuestOsResolver::class)
            ->resolve($vm->os_image)
            ->primaryInterfaceName($vm->instance_type);

        if (isset($network[$primaryInterface]) && is_array($network[$primaryInterface])) {
            /** @var array<string, mixed> $primaryInfo */
            $primaryInfo = $network[$primaryInterface];

            return $this->collectGlobalAddressesFromInterfaces([$primaryInterface => $primaryInfo]);
        }

        return $this->collectGlobalAddressesFromInterfaces($network, excludeLoopbackDevice: true);
    }

    /**
     * Extract the primary observed IPv4 address from the Incus network state array.
     *
     * @param  array<string, mixed>  $network
     */
    protected function extractObservedIp(array $network): ?string
    {
        $observed = $this->collectGlobalAddressesFromInterfaces($network, excludeLoopbackDevice: true);

        return $observed[4][0] ?? null;
    }

    /**
     * Collect normalized global IPv4 and IPv6 addresses from a map of interface state entries.
     *
     * @param  array<string, mixed>  $interfaces
     * @return array{4: list<string>, 6: list<string>}
     */
    private function collectGlobalAddressesFromInterfaces(array $interfaces, bool $excludeLoopbackDevice = false): array
    {
        /** @var list<string> $ipv4 */
        $ipv4 = [];
        /** @var list<string> $ipv6 */
        $ipv6 = [];

        foreach ($interfaces as $device => $info) {
            if ($excludeLoopbackDevice && $device === 'lo') {
                continue;
            }

            if (! is_array($info)) {
                continue;
            }

            $addresses = $info['addresses'] ?? [];
            if (! is_array($addresses)) {
                continue;
            }

            foreach ($addresses as $addr) {
                if (! is_array($addr)) {
                    continue;
                }

                $family = $addr['family'] ?? '';
                $ip = $addr['address'] ?? '';
                $scope = $addr['scope'] ?? '';

                if (! is_string($ip) || trim($ip) === '' || $scope !== 'global') {
                    continue;
                }

                if ($family !== 'inet' && $family !== 'inet6') {
                    continue;
                }

                try {
                    $parsed = IpAddress::fromString($ip);
                } catch (InvalidIpAddressException) {
                    continue;
                }

                if ($family === 'inet' && $parsed->family() === 4 && ! $parsed->isLoopback()) {
                    $ipv4[] = $parsed->toString();
                } elseif ($family === 'inet6' && $parsed->family() === 6 && ! $parsed->isLinkLocal() && ! $parsed->isLoopback()) {
                    $ipv6[] = $parsed->toString();
                }
            }
        }

        return [
            4 => array_values(array_unique($ipv4)),
            6 => array_values(array_unique($ipv6)),
        ];
    }
}
