<?php

declare(strict_types=1);

namespace App\Actions\Ipam;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Network\CreateIpPoolDTO;
use App\Models\Host;
use App\Models\IpPool;
use App\Queries\Ipam\CheckPoolOverlapQuery;
use App\Services\Network\IpPoolConfigValidator;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\Support\Network\NetworkConstants;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create a new IP subnet pool (routed, bridged, macvlan, or manual).
 *
 * Lock order:
 * 1. Host row (Host lockForUpdate) to serialize pool creation and overlap checks per host.
 */
final readonly class CreatePoolAction
{
    public function __construct(
        private CheckPoolOverlapQuery $overlapQuery,
        private ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * @throws ValidationException|\Throwable
     */
    public function handle(CreateIpPoolDTO $dto): IpPool
    {
        return DB::transaction(function () use ($dto): IpPool {
            Host::where('id', $dto->hostId)->lockForUpdate()->first();

            $configErrors = IpPoolConfigValidator::validate(
                $dto->networkMode,
                $dto->cidr,
                $dto->gateway,
                $dto->excludedIps ?? [],
                $dto->firstUsable,
                $dto->lastUsable,
                $dto->ipVersion,
            );
            if ($configErrors !== []) {
                throw ValidationException::withMessages($configErrors);
            }

            $parsedCidr = Cidr::fromString($dto->cidr);
            $canonicalCidr = $parsedCidr->toString();

            $conflictingPool = $this->overlapQuery->findConflict($canonicalCidr, $dto->hostId, $dto->isPublic);
            if ($conflictingPool !== null) {
                throw ValidationException::withMessages([
                    'cidr' => [sprintf(
                        "Subnet '%s' overlaps with existing pool '%s' (ID #%d, CIDR %s).",
                        $canonicalCidr,
                        $conflictingPool->name,
                        $conflictingPool->id,
                        $conflictingPool->cidr,
                    )],
                ]);
            }

            $pool = $this->createPoolRecord($dto, $parsedCidr, $canonicalCidr);
            $this->recordAudit($pool);

            return $pool->fresh(['host']) ?? $pool;
        });
    }

    private function createPoolRecord(CreateIpPoolDTO $dto, Cidr $parsedCidr, string $canonicalCidr): IpPool
    {
        $defaultRange = $parsedCidr->defaultUsableRange();
        $firstUsable = ($dto->firstUsable !== null && trim($dto->firstUsable) !== '')
            ? IpAddress::fromString($dto->firstUsable)->toString()
            : $defaultRange['first']->toString();
        $lastUsable = ($dto->lastUsable !== null && trim($dto->lastUsable) !== '')
            ? IpAddress::fromString($dto->lastUsable)->toString()
            : $defaultRange['last']->toString();
        $gateway = ($dto->gateway !== null && trim($dto->gateway) !== '')
            ? IpAddress::fromString($dto->gateway)->toString()
            : null;

        /** @var IpPool $pool */
        $pool = IpPool::create([
            'name' => $dto->name,
            'host_id' => $dto->hostId,
            'ip_version' => $dto->ipVersion,
            'cidr' => $canonicalCidr,
            'first_usable' => $firstUsable,
            'last_usable' => $lastUsable,
            'network_mode' => $dto->networkMode,
            'parent_interface' => $dto->parentInterface,
            'gateway' => $gateway,
            'dns_servers' => $this->resolveDnsServers($dto->dnsServers, $dto->ipVersion),
            'excluded_ips' => $this->normalizeExcludedIps($dto->excludedIps),
            'cooldown_seconds' => $dto->cooldownSeconds,
            'is_public' => $dto->isPublic,
            'active' => $dto->active,
            'description' => $dto->description,
            'subnet' => $canonicalCidr,
        ]);

        return $pool;
    }

    /**
     * @param  list<string>|null  $excludedIps
     * @return list<string>
     */
    private function normalizeExcludedIps(?array $excludedIps): array
    {
        $excluded = [];
        foreach ($excludedIps ?? [] as $entry) {
            if (trim($entry) !== '') {
                $excluded[] = IpAddress::fromString($entry)->toString();
            }
        }

        return array_values(array_unique($excluded));
    }

    /**
     * @param  list<string>|null  $dnsServers
     * @return list<string>
     */
    private function resolveDnsServers(?array $dnsServers, int $ipVersion): array
    {
        if ($dnsServers === null || $dnsServers === []) {
            return NetworkConstants::defaultDnsServersForFamily($ipVersion);
        }

        return array_map(
            static function (string $dns): string {
                $trimmed = trim($dns);

                try {
                    return IpAddress::fromString($trimmed)->toString();
                } catch (InvalidIpAddressException) {
                    return $trimmed;
                }
            },
            $dnsServers,
        );
    }

    private function recordAudit(IpPool $pool): void
    {
        ($this->auditLogger ?? app(AuditLogger::class))->record(new AuditEntry(
            action: AuditAction::IpPoolCreated,
            outcome: AuditOutcome::Success,
            subject: $pool,
            tenantUserId: null,
            visibility: 'admin',
            context: [
                'name' => $pool->name,
                'cidr' => $pool->cidr,
                'host_id' => $pool->host_id,
                'ip_version' => $pool->ip_version,
            ],
        ));
    }
}
