<?php

declare(strict_types=1);

namespace App\Services\Hypervisor;

use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Support\Cast;
use App\Support\Vps\ResourceBounds;
use App\ValueObjects\Hypervisor\AttachedDeviceInfo;
use App\ValueObjects\Hypervisor\DiscoveredStoragePool;
use App\ValueObjects\Hypervisor\InstanceStorageLayout;
use App\ValueObjects\Hypervisor\StoragePoolResources;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/**
 * Focused collaborator encapsulating Incus/LXD storage pool discovery, resource inspection,
 * allowlisted driver configuration filtering, and instance storage layout parsing.
 */
final class IncusStorageClient
{
    /**
     * Strict allowlist of non-secret Incus storage pool configuration keys.
     *
     * @var list<string>
     */
    public const array ALLOWED_DRIVER_CONFIG_KEYS = [
        'zfs.pool_name',
        'lvm.vg_name',
        'source',
        'volume.zfs.remove_snapshots',
        'volume.zfs.use_refquota',
    ];

    /**
     * Discover all storage pools and their current physical resources from an Incus/LXD node.
     *
     * Throws on non-2xx or malformed responses so callers never treat a failed call as an empty pool list.
     *
     * @return list<DiscoveredStoragePool>
     */
    public function discoverPools(PendingRequest $client): array
    {
        /** @var Response $response */
        $response = (clone $client)->get('/1.0/storage-pools', ['recursion' => 1]);
        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Failed to list storage pools (HTTP %d): %s',
                $response->status(),
                substr(trim($response->body()), 0, 200),
            ));
        }

        /** @var mixed $rawBody */
        $rawBody = $response->json();
        if (! is_array($rawBody) || ! array_key_exists('metadata', $rawBody) || ! is_array($rawBody['metadata'])) {
            throw new RuntimeException('Malformed storage pools response: missing metadata array.');
        }

        /** @var list<DiscoveredStoragePool> $discovered */
        $discovered = [];

        foreach ($rawBody['metadata'] as $entry) {
            if (! is_array($entry)) {
                throw new RuntimeException('Malformed storage pools response: pool entry is not an object.');
            }

            $name = Cast::string($entry['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $driver = StorageDriver::fromTolerant(Cast::stringOrNull($entry['driver'] ?? null));
            $status = StoragePoolStatus::fromIncus(Cast::stringOrNull($entry['status'] ?? null));
            $rawConfig = Cast::arrayOrNull($entry['config'] ?? null) ?? [];
            $driverConfig = self::filterDriverConfig($rawConfig);

            $resources = $this->tryGetPoolResources($client, $name, $status);

            $discovered[] = new DiscoveredStoragePool(
                name: $name,
                driver: $driver,
                status: $status,
                driverConfig: $driverConfig,
                totalGb: $resources->totalGb,
                usedGb: $resources->usedGb,
            );
        }

        return $discovered;
    }

    /**
     * Fetch live physical space totals for a single storage pool.
     */
    public function getPoolResources(PendingRequest $client, string $poolName): StoragePoolResources
    {
        /** @var Response $response */
        $response = (clone $client)->get(sprintf('/1.0/storage-pools/%s/resources', rawurlencode($poolName)));
        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Failed to retrieve storage pool resources for pool [%s] (HTTP %d): %s',
                $poolName,
                $response->status(),
                substr(trim($response->body()), 0, 200),
            ));
        }

        /** @var mixed $metadata */
        $metadata = $response->json('metadata');
        $poolData = is_array($metadata) ? $metadata : [];
        $spaceData = Cast::arrayOrNull($poolData['space'] ?? null) ?? [];

        $totalBytes = max(0, Cast::int($spaceData['total'] ?? 0));
        $usedBytes = max(0, Cast::int($spaceData['used'] ?? 0));

        $totalGb = intdiv($totalBytes, ResourceBounds::BYTES_PER_GIB);
        $usedGb = $usedBytes > 0
            ? (int) ceil($usedBytes / ResourceBounds::BYTES_PER_GIB)
            : 0;

        return new StoragePoolResources(totalGb: $totalGb, usedGb: $usedGb);
    }

    /**
     * Verify that the specified storage pool exists and is healthy on the hypervisor.
     */
    public function poolExists(PendingRequest $client, string $poolName): bool
    {
        /** @var Response $response */
        $response = (clone $client)->get(sprintf('/1.0/storage-pools/%s', rawurlencode($poolName)));
        if (! $response->successful()) {
            return false;
        }

        $status = Cast::stringOrNull($response->json('metadata.status'));

        return StoragePoolStatus::fromIncus($status)->isHealthy();
    }

    /**
     * Read and parse the live root pool, root size, and attached custom disk volumes of an instance.
     */
    public function getInstanceStorageLayout(PendingRequest $client, string $project, string $instanceName): InstanceStorageLayout
    {
        /** @var Response $response */
        $response = (clone $client)
            ->withQueryParameters(['project' => $project])
            ->get(sprintf('/1.0/instances/%s', rawurlencode($instanceName)));

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Failed to inspect instance storage layout for [%s/%s] (HTTP %d): %s',
                $project,
                $instanceName,
                $response->status(),
                substr(trim($response->body()), 0, 200),
            ));
        }

        /** @var mixed $metadata */
        $metadata = $response->json('metadata');
        if (! is_array($metadata)) {
            throw new RuntimeException(sprintf('Malformed instance response for [%s/%s]: missing metadata.', $project, $instanceName));
        }

        /** @var array<string, mixed> $normalized */
        $normalized = $metadata;

        return self::parseInstanceStorageLayout($normalized);
    }

    /**
     * Filter raw Incus storage pool config strictly to the non-secret allowlist.
     *
     * @param  array<array-key, mixed>  $rawConfig
     * @return array<string, string>
     */
    public static function filterDriverConfig(array $rawConfig): array
    {
        $filtered = [];

        foreach (self::ALLOWED_DRIVER_CONFIG_KEYS as $key) {
            if (! array_key_exists($key, $rawConfig)) {
                continue;
            }

            $value = Cast::stringOrNull($rawConfig[$key]);
            if ($value === null || trim($value) === '') {
                continue;
            }

            $filtered[$key] = $key === 'source'
                ? self::sanitizeSourceValue($value)
                : trim($value);
        }

        return $filtered;
    }

    /**
     * Parse Incus instance metadata devices/expanded_devices into an InstanceStorageLayout.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function parseInstanceStorageLayout(array $metadata): InstanceStorageLayout
    {
        $localDevices = Cast::arrayOrNull($metadata['devices'] ?? null) ?? [];
        $expandedDevices = Cast::arrayOrNull($metadata['expanded_devices'] ?? null) ?? [];

        $rootDevice = Cast::arrayOrNull($localDevices['root'] ?? null)
            ?? Cast::arrayOrNull($expandedDevices['root'] ?? null)
            ?? [];

        $rootPool = Cast::stringOrNull($rootDevice['pool'] ?? null);
        $rootPool = ($rootPool !== null && trim($rootPool) !== '') ? trim($rootPool) : null;
        $rootSizeGb = self::parseSizeToGb(Cast::stringOrNull($rootDevice['size'] ?? null));

        /** @var list<AttachedDeviceInfo> $attached */
        $attached = [];

        foreach ($localDevices as $deviceName => $device) {
            if ($deviceName === 'root' || ! is_array($device)) {
                continue;
            }

            if (Cast::string($device['type'] ?? '') !== 'disk') {
                continue;
            }

            $source = trim(Cast::string($device['source'] ?? ''));
            $pool = trim(Cast::string($device['pool'] ?? ''));
            if ($source === '' || $pool === '') {
                continue;
            }

            $path = Cast::stringOrNull($device['path'] ?? null);
            $readonly = strtolower(trim(Cast::string($device['readonly'] ?? 'false'))) === 'true';

            $attached[] = new AttachedDeviceInfo(
                deviceName: $deviceName,
                pool: $pool,
                source: $source,
                path: ($path !== null && trim($path) !== '') ? trim($path) : null,
                readonly: $readonly,
            );
        }

        return new InstanceStorageLayout(
            rootPool: $rootPool,
            rootSizeGb: $rootSizeGb,
            attachedVolumes: $attached,
        );
    }

    private function tryGetPoolResources(PendingRequest $client, string $name, StoragePoolStatus $status): StoragePoolResources
    {
        if (! $status->isHealthy()) {
            return new StoragePoolResources(totalGb: 0, usedGb: 0);
        }

        try {
            return $this->getPoolResources($client, $name);
        } catch (Throwable) {
            return new StoragePoolResources(totalGb: 0, usedGb: 0);
        }
    }

    private static function sanitizeSourceValue(string $value): string
    {
        $trimmed = trim($value);
        $withoutQuery = explode('?', $trimmed, 2)[0];
        $withoutFragment = explode('#', $withoutQuery, 2)[0];

        return preg_replace('#//[^/@\s]+@#', '//', $withoutFragment) ?? $withoutFragment;
    }

    private static function parseSizeToGb(?string $rawSize): ?int
    {
        if ($rawSize === null || trim($rawSize) === '') {
            return null;
        }

        if (preg_match('/^(\d+)\s*(GiB|GB|MiB|MB|TiB|TB)$/i', trim($rawSize), $matches) !== 1) {
            return null;
        }

        $value = (int) $matches[1];
        $unit = strtolower($matches[2]);

        return match ($unit) {
            'gib', 'gb' => $value,
            'tib', 'tb' => $value * 1024,
            'mib', 'mb' => intdiv($value, 1024),
            default => null,
        };
    }
}
