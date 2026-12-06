<?php

declare(strict_types=1);

namespace App\Actions\Ipam;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\Network\NetworkMode;
use App\Models\IpPool;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Network\IpPoolConfigValidator;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\ValueObjects\Network\PoolPreflightResult;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Run connectivity, interface, range, gateway, and advisory readiness checks for an IP pool.
 */
final readonly class PreflightPoolAction
{
    public function __construct(
        private ?HypervisorGateway $gateway = null,
        private ?AuditLogger $auditLogger = null,
    ) {}

    public function handle(IpPool $pool): PoolPreflightResult
    {
        $pool->loadMissing('host');
        $ipVersion = $pool->ip_version === 6 ? 6 : 4;
        $networkMode = $pool->network_mode;
        $parentInterface = trim($pool->parent_interface);

        [$hostReachable, $networks, $reachabilityCheck] = $this->probeHostNetworks($pool);

        /** @var list<array{name: string, ok: bool, hint: string, advisory: bool}> $checks */
        $checks = [
            $reachabilityCheck,
            $this->evaluateParentInterfaceExists($pool, $networkMode, $parentInterface, $hostReachable, $networks),
            $this->evaluateParentInterfaceTypeCheck($networkMode, $parentInterface, $hostReachable, $networks[$parentInterface] ?? null),
        ];

        $this->appendRangeAndGatewayChecks($checks, $pool, $networkMode, $ipVersion);
        $this->appendFamilyReadinessChecks($checks, $networkMode, $parentInterface, $ipVersion);

        $overallOk = $this->computeOverallOk($checks);
        $this->recordAudit($pool, $overallOk, $checks);

        return new PoolPreflightResult($overallOk, $checks);
    }

    /**
     * @return array{0: bool, 1: array<string, array{type: string|null, managed: bool}>, 2: array{name: string, ok: bool, hint: string, advisory: bool}}
     */
    private function probeHostNetworks(IpPool $pool): array
    {
        try {
            $gateway = $this->gateway ?? app(HypervisorGateway::class);
            /** @var Response $res */
            $res = $gateway->client($pool->host)->withQueryParameters(['recursion' => 1])->get('/1.0/networks');

            if ($res->successful()) {
                return [
                    true,
                    $this->parseNetworkMetadata($res->json('metadata')),
                    [
                        'name' => 'Host reachable',
                        'ok' => true,
                        'hint' => sprintf("Hypervisor host '%s' responded successfully via Incus API.", $pool->host->name),
                        'advisory' => false,
                    ],
                ];
            }

            return [
                false,
                [],
                [
                    'name' => 'Host reachable',
                    'ok' => false,
                    'hint' => sprintf('Host returned HTTP status %d: %s', $res->status(), $res->body()),
                    'advisory' => false,
                ],
            ];
        } catch (Throwable $e) {
            return [
                false,
                [],
                [
                    'name' => 'Host reachable',
                    'ok' => false,
                    'hint' => sprintf("Failed to connect to host '%s': %s", $pool->host->name, $e->getMessage()),
                    'advisory' => false,
                ],
            ];
        }
    }

    /**
     * @return array<string, array{type: string|null, managed: bool}>
     */
    private function parseNetworkMetadata(mixed $metadata): array
    {
        if (! is_array($metadata)) {
            return [];
        }

        /** @var array<string, array{type: string|null, managed: bool}> $networks */
        $networks = [];
        foreach ($metadata as $item) {
            $this->appendNetworkItem($networks, $item);
        }

        return $networks;
    }

    /**
     * @param  array<string, array{type: string|null, managed: bool}>  $networks
     */
    private function appendNetworkItem(array &$networks, mixed $item): void
    {
        if (is_string($item)) {
            $name = basename($item);
            if ($name !== '') {
                $networks[$name] = ['type' => null, 'managed' => false];
            }

            return;
        }

        if (! is_array($item) || ! isset($item['name']) || ! is_string($item['name']) || $item['name'] === '') {
            return;
        }

        $rawType = isset($item['type']) && is_string($item['type']) ? trim($item['type']) : '';
        $type = ($rawType !== '' && $rawType !== 'unknown') ? $rawType : null;
        $managed = isset($item['managed']) && (bool) $item['managed'];
        $networks[$item['name']] = ['type' => $type, 'managed' => $managed];
    }

    /**
     * @param  array<string, array{type: string|null, managed: bool}>  $networks
     * @return array{name: string, ok: bool, hint: string, advisory: bool}
     */
    private function evaluateParentInterfaceExists(
        IpPool $pool,
        NetworkMode $networkMode,
        string $parentInterface,
        bool $hostReachable,
        array $networks,
    ): array {
        if ($networkMode->isManual()) {
            return [
                'name' => 'Parent interface exists',
                'ok' => true,
                'hint' => 'Parent interface is not used in manual network mode.',
                'advisory' => false,
            ];
        }

        if ($parentInterface === '') {
            return [
                'name' => 'Parent interface exists',
                'ok' => false,
                'hint' => sprintf("Parent interface is required for '%s' network mode and is currently empty.", $networkMode->value),
                'advisory' => false,
            ];
        }

        if (! $hostReachable) {
            return [
                'name' => 'Parent interface exists',
                'ok' => false,
                'hint' => sprintf("Cannot verify parent interface '%s' because host is unreachable.", $parentInterface),
                'advisory' => false,
            ];
        }

        if (array_key_exists($parentInterface, $networks)) {
            return [
                'name' => 'Parent interface exists',
                'ok' => true,
                'hint' => sprintf("Parent interface '%s' confirmed on host '%s'.", $parentInterface, $pool->host->name),
                'advisory' => false,
            ];
        }

        return [
            'name' => 'Parent interface exists',
            'ok' => false,
            'hint' => sprintf("Parent interface '%s' not found on host '%s'. Available networks: %s.", $parentInterface, $pool->host->name, implode(', ', array_keys($networks)) ?: 'none'),
            'advisory' => false,
        ];
    }

    /**
     * @param  list<array{name: string, ok: bool, hint: string, advisory: bool}>  $checks
     */
    private function appendRangeAndGatewayChecks(
        array &$checks,
        IpPool $pool,
        NetworkMode $networkMode,
        int $ipVersion,
    ): void {
        $cidrPrefix = null;
        try {
            $cidrPrefix = Cidr::fromString((string) $pool->cidr)->prefix();
        } catch (InvalidCidrException) {
            // Leave null; validator below reports CIDR error.
        }

        $requiresGateway = $networkMode->requiresGatewayForPrefix($ipVersion, $cidrPrefix);
        $validationErrors = IpPoolConfigValidator::validate(
            $networkMode,
            (string) $pool->cidr,
            $pool->gateway,
            is_array($pool->excluded_ips) ? $pool->excluded_ips : [],
            $pool->first_usable,
            $pool->last_usable,
            $ipVersion,
        );

        $checks[] = $this->buildRangeConsistencyCheck($validationErrors);

        $gatewayIp = $pool->gateway !== null ? trim($pool->gateway) : '';
        $gatewayErrors = $validationErrors['gateway'] ?? [];
        if ($requiresGateway || $gatewayIp !== '' || $gatewayErrors !== []) {
            $checks[] = $this->buildGatewayCheck($gatewayErrors, $gatewayIp, (string) $pool->cidr, $ipVersion);
        }
    }

    /**
     * @param  array<string, list<string>>  $validationErrors
     * @return array{name: string, ok: bool, hint: string, advisory: bool}
     */
    private function buildRangeConsistencyCheck(array $validationErrors): array
    {
        $rangeHints = [];
        foreach (['cidr', 'first_usable', 'last_usable', 'excluded_ips'] as $field) {
            foreach ($validationErrors[$field] ?? [] as $msg) {
                $rangeHints[] = $msg;
            }
        }

        if ($rangeHints === []) {
            return [
                'name' => 'Pool range consistent',
                'ok' => true,
                'hint' => 'Usable IP range is consistent with CIDR block.',
                'advisory' => false,
            ];
        }

        return [
            'name' => 'Pool range consistent',
            'ok' => false,
            'hint' => implode(' ', $rangeHints),
            'advisory' => false,
        ];
    }

    /**
     * @param  list<string>  $gatewayErrors
     * @return array{name: string, ok: bool, hint: string, advisory: bool}
     */
    private function buildGatewayCheck(array $gatewayErrors, string $gatewayIp, string $cidr, int $ipVersion): array
    {
        if ($gatewayErrors !== []) {
            return [
                'name' => 'Gateway configured',
                'ok' => false,
                'hint' => implode(' ', $gatewayErrors),
                'advisory' => false,
            ];
        }

        return [
            'name' => 'Gateway configured',
            'ok' => true,
            'hint' => $this->formatValidGatewayHint($gatewayIp, $cidr, $ipVersion),
            'advisory' => false,
        ];
    }

    /**
     * @param  list<array{name: string, ok: bool, hint: string, advisory: bool}>  $checks
     */
    private function appendFamilyReadinessChecks(
        array &$checks,
        NetworkMode $networkMode,
        string $parentInterface,
        int $ipVersion,
    ): void {
        if ($ipVersion === 6) {
            foreach ($this->buildIpv6AdvisoryChecks($networkMode, $parentInterface) as $advisoryCheck) {
                $checks[] = $advisoryCheck;
            }

            return;
        }

        $checks[] = [
            'name' => 'Host sysctl & proxy ARP',
            'ok' => true,
            'hint' => 'Host sysctl (net.ipv4.ip_forward=1, proxy_arp) cannot be verified remotely via Incus API. The operator must ensure IP forwarding and proxy ARP are configured on the hypervisor host.',
            'advisory' => false,
        ];
    }

    /**
     * @param  list<array{name: string, ok: bool, hint: string, advisory: bool}>  $checks
     */
    private function computeOverallOk(array $checks): bool
    {
        foreach ($checks as $check) {
            if (! $check['advisory'] && ! $check['ok']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{name: string, ok: bool, hint: string, advisory: bool}>  $checks
     */
    private function recordAudit(IpPool $pool, bool $overallOk, array $checks): void
    {
        $auditChecks = array_map(static fn (array $c): array => [
            'name' => $c['name'],
            'ok' => (bool) $c['ok'],
            'advisory' => (bool) $c['advisory'],
        ], $checks);

        ($this->auditLogger ?? app(AuditLogger::class))->record(new AuditEntry(
            action: AuditAction::IpPoolPreflightRun,
            outcome: AuditOutcome::Success,
            subject: $pool,
            tenantUserId: null,
            visibility: 'admin',
            context: [
                'ok' => $overallOk,
                'checks' => $auditChecks,
            ],
        ));
    }

    private function formatValidGatewayHint(string $gatewayIp, string $cidr, int $ipVersion): string
    {
        if ($ipVersion !== 6 || $gatewayIp === '') {
            return sprintf("Gateway IP '%s' is configured and within CIDR %s.", $gatewayIp, $cidr);
        }

        try {
            if (IpAddress::fromString($gatewayIp)->isLinkLocal()) {
                return sprintf("Link-local gateway IP '%s' is configured for CIDR %s.", $gatewayIp, $cidr);
            }
        } catch (InvalidIpAddressException) {
            // Fall back to standard hint below.
        }

        return sprintf("Gateway IP '%s' is configured and within CIDR %s.", $gatewayIp, $cidr);
    }

    /**
     * @return list<array{name: string, ok: bool, hint: string, advisory: bool}>
     */
    private function buildIpv6AdvisoryChecks(NetworkMode $networkMode, string $parentInterface): array
    {
        if ($networkMode->isRouted()) {
            $iface = $parentInterface !== '' ? $parentInterface : '<parent>';

            return [
                [
                    'name' => 'Host IPv6 sysctls & proxy NDP',
                    'ok' => false,
                    'hint' => sprintf(
                        'Ognivo cannot read host sysctls via the Incus API and cannot verify host IPv6 readiness. Ensure on the hypervisor host: net.ipv6.conf.all.forwarding=1, net.ipv6.conf.%s.forwarding=1, net.ipv6.conf.all.proxy_ndp=1, net.ipv6.conf.%s.proxy_ndp=1.',
                        $iface,
                        $iface,
                    ),
                    'advisory' => true,
                ],
            ];
        }

        if ($networkMode->isBridged()) {
            return [
                [
                    'name' => 'Upstream IPv6 & Neighbor Discovery',
                    'ok' => false,
                    'hint' => 'Ognivo cannot verify upstream L2 IPv6 readiness via the Incus API. Ensure the upstream network carries IPv6 and Neighbor Discovery. Anti-spoofing (security.ipv6_filtering / security.mac_filtering) is unverified pending Spike S1 and is not applied to bridged NICs.',
                    'advisory' => true,
                ],
            ];
        }

        if ($networkMode->isMacvlan()) {
            return [
                [
                    'name' => 'Upstream IPv6 & Neighbor Discovery',
                    'ok' => false,
                    'hint' => 'Ognivo cannot verify upstream L2 IPv6 readiness via the Incus API. Ensure the upstream network carries IPv6 and Neighbor Discovery. Macvlan does not support Incus security.* filtering; L2 tenant isolation (port security / VLAN design) is the operator\'s responsibility.',
                    'advisory' => true,
                ],
            ];
        }

        return [];
    }

    /**
     * @param  array{type: string|null, managed: bool}|null  $interfaceInfo
     * @return array{name: string, ok: bool, hint: string, advisory: bool}
     */
    private function evaluateParentInterfaceTypeCheck(
        NetworkMode $networkMode,
        string $parentInterface,
        bool $hostReachable,
        ?array $interfaceInfo,
    ): array {
        $checkName = 'Parent interface type matches mode';

        if ($networkMode->isManual()) {
            return [
                'name' => $checkName,
                'ok' => true,
                'hint' => 'Parent interface type check is not applicable in manual network mode.',
                'advisory' => false,
            ];
        }

        if ($parentInterface === '') {
            return [
                'name' => $checkName,
                'ok' => false,
                'hint' => sprintf("Cannot verify parent interface type because parent_interface is empty for '%s' network mode.", $networkMode->value),
                'advisory' => false,
            ];
        }

        if (! $hostReachable) {
            return [
                'name' => $checkName,
                'ok' => false,
                'hint' => sprintf("Cannot verify parent interface '%s' type because host is unreachable.", $parentInterface),
                'advisory' => false,
            ];
        }

        if ($interfaceInfo === null) {
            return [
                'name' => $checkName,
                'ok' => false,
                'hint' => sprintf("Cannot verify interface type because parent interface '%s' was not found on the host.", $parentInterface),
                'advisory' => false,
            ];
        }

        $type = $interfaceInfo['type'];
        if ($type === null) {
            return [
                'name' => $checkName,
                'ok' => true,
                'hint' => sprintf("Interface type for '%s' could not be verified from hypervisor response; ensure it matches '%s' mode.", $parentInterface, $networkMode->value),
                'advisory' => false,
            ];
        }

        if ($networkMode->isBridged()) {
            return $this->evaluateBridgedTypeCheck($checkName, $parentInterface, $type, $interfaceInfo['managed']);
        }

        if ($networkMode->isMacvlan()) {
            return $this->evaluateMacvlanTypeCheck($checkName, $parentInterface, $type);
        }

        if (in_array($type, ['physical', 'bond', 'vlan', 'bridge'], true)) {
            return [
                'name' => $checkName,
                'ok' => true,
                'hint' => sprintf("Parent interface '%s' has type '%s', which is supported in 'routed' mode.", $parentInterface, $type),
                'advisory' => false,
            ];
        }

        return [
            'name' => $checkName,
            'ok' => true,
            'hint' => sprintf("Parent interface '%s' reports type '%s'. Routed mode typically uses 'physical', 'bond', 'vlan', or 'bridge' interfaces; verify host routing.", $parentInterface, $type),
            'advisory' => false,
        ];
    }

    /**
     * @return array{name: string, ok: bool, hint: string, advisory: bool}
     */
    private function evaluateBridgedTypeCheck(string $checkName, string $parentInterface, string $type, bool $managed): array
    {
        if ($type === 'bridge') {
            $bridgeKind = $managed ? 'an Incus managed bridge' : 'a Linux bridge';

            return [
                'name' => $checkName,
                'ok' => true,
                'hint' => sprintf("Parent interface '%s' is %s (type 'bridge'), compatible with 'bridged' mode.", $parentInterface, $bridgeKind),
                'advisory' => false,
            ];
        }

        $recommendation = in_array($type, ['physical', 'bond', 'vlan'], true)
            ? sprintf("Use 'macvlan' or 'routed' mode for '%s' interfaces, or select a 'bridge' interface.", $type)
            : "Select a 'bridge' interface for 'bridged' mode.";

        return [
            'name' => $checkName,
            'ok' => false,
            'hint' => sprintf("Parent interface '%s' has type '%s', which is incompatible with 'bridged' mode (requires 'bridge'). %s", $parentInterface, $type, $recommendation),
            'advisory' => false,
        ];
    }

    /**
     * @return array{name: string, ok: bool, hint: string, advisory: bool}
     */
    private function evaluateMacvlanTypeCheck(string $checkName, string $parentInterface, string $type): array
    {
        if (in_array($type, ['physical', 'bond', 'vlan'], true)) {
            return [
                'name' => $checkName,
                'ok' => true,
                'hint' => sprintf("Parent interface '%s' has type '%s', compatible with 'macvlan' mode.", $parentInterface, $type),
                'advisory' => false,
            ];
        }

        $recommendation = $type === 'bridge'
            ? "Use 'bridged' or 'routed' mode for 'bridge' interfaces, or select a 'physical', 'bond', or 'vlan' interface."
            : "Select a 'physical', 'bond', or 'vlan' interface for 'macvlan' mode.";

        return [
            'name' => $checkName,
            'ok' => false,
            'hint' => sprintf("Parent interface '%s' has type '%s', which is incompatible with 'macvlan' mode (requires 'physical', 'bond', or 'vlan'). %s", $parentInterface, $type, $recommendation),
            'advisory' => false,
        ];
    }
}
