<?php

declare(strict_types=1);

namespace App\Services\Hypervisor;

use App\Enums\Storage\VolumeContentType;
use App\Support\Cast;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Focused collaborator encapsulating Incus/LXD custom storage volume CRUD
 * and optimistic-concurrency GET -> mutate -> PUT + If-Match device attachment updates.
 */
final class IncusVolumeClient
{
    /**
     * List custom volumes in a tenant project on a specific storage pool.
     *
     * @return list<array{name: string, content_type: string, config: array<string, mixed>, used_by: list<string>}>
     */
    public function listCustomVolumes(PendingRequest $client, string $poolName, string $project): array
    {
        /** @var Response $response */
        $response = (clone $client)
            ->withQueryParameters(['project' => $project, 'recursion' => 1])
            ->get(sprintf('/1.0/storage-pools/%s/volumes/custom', rawurlencode($poolName)));

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Failed to list custom volumes on pool [%s] (HTTP %d): %s',
                $poolName,
                $response->status(),
                substr(trim($response->body()), 0, 200),
            ));
        }

        $metadata = $response->json('metadata');
        if (! is_array($metadata)) {
            throw new RuntimeException('Malformed custom volumes response: missing metadata array.');
        }

        $volumes = [];
        foreach ($metadata as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = Cast::string($entry['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $usedBy = [];
            foreach (Cast::arrayOrNull($entry['used_by'] ?? null) ?? [] as $u) {
                if (is_string($u)) {
                    $usedBy[] = $u;
                }
            }
            /** @var array<string, mixed> $config */
            $config = Cast::arrayOrNull($entry['config'] ?? null) ?? [];
            $volumes[] = [
                'name' => $name,
                'content_type' => Cast::string($entry['content_type'] ?? 'filesystem'),
                'config' => $config,
                'used_by' => $usedBy,
            ];
        }

        return $volumes;
    }

    /**
     * Create a custom storage volume (never sets security.shared=true).
     */
    public function createCustomVolume(PendingRequest $client, string $poolName, string $project, string $name, VolumeContentType $contentType, int $sizeGb): Response
    {
        /** @var Response $response */
        $response = (clone $client)
            ->withQueryParameters(['project' => $project])
            ->post(sprintf('/1.0/storage-pools/%s/volumes', rawurlencode($poolName)), [
                'name' => $name,
                'type' => 'custom',
                'content_type' => $contentType->value,
                'config' => ['size' => sprintf('%dGiB', $sizeGb)],
            ]);

        return $response;
    }

    /**
     * Scale up a custom storage volume size via PATCH.
     */
    public function resizeCustomVolume(PendingRequest $client, string $poolName, string $project, string $name, int $sizeGb): Response
    {
        /** @var Response $response */
        $response = (clone $client)
            ->withQueryParameters(['project' => $project])
            ->patch(sprintf('/1.0/storage-pools/%s/volumes/custom/%s', rawurlencode($poolName), rawurlencode($name)), [
                'config' => ['size' => sprintf('%dGiB', $sizeGb)],
            ]);

        return $response;
    }

    /**
     * Delete a detached custom storage volume.
     */
    public function deleteCustomVolume(PendingRequest $client, string $poolName, string $project, string $name): Response
    {
        /** @var Response $response */
        $response = (clone $client)
            ->withQueryParameters(['project' => $project])
            ->delete(sprintf('/1.0/storage-pools/%s/volumes/custom/%s', rawurlencode($poolName), rawurlencode($name)));

        return $response;
    }

    /**
     * Attach a custom storage volume device to an instance via GET -> mutate -> PUT + If-Match (retry 412 up to 3x).
     * Never uses PATCH and never sets dependent=true.
     */
    public function attachVolumeDevice(
        PendingRequest $client,
        string $project,
        string $instanceName,
        string $deviceName,
        string $poolName,
        string $sourceVolume,
        ?string $mountPath,
        bool $readonly,
    ): Response {
        return $this->mutateInstanceDevicesWithEtag(
            $client,
            $project,
            $instanceName,
            static function (array $devices) use ($deviceName, $poolName, $sourceVolume, $mountPath, $readonly): array {
                $spec = [
                    'type' => 'disk',
                    'pool' => $poolName,
                    'source' => $sourceVolume,
                ];
                if ($mountPath !== null && trim($mountPath) !== '') {
                    $spec['path'] = trim($mountPath);
                }
                if ($readonly) {
                    $spec['readonly'] = 'true';
                }
                $devices[$deviceName] = $spec;

                return $devices;
            },
        );
    }

    /**
     * Detach a custom storage volume device from an instance via GET -> mutate -> PUT + If-Match (retry 412 up to 3x).
     */
    public function detachVolumeDevice(PendingRequest $client, string $project, string $instanceName, string $deviceName): Response
    {
        return $this->mutateInstanceDevicesWithEtag(
            $client,
            $project,
            $instanceName,
            static function (array $devices) use ($deviceName): array {
                unset($devices[$deviceName]);

                return $devices;
            },
        );
    }

    /**
     * Reconcile desired custom volume devices and optional root.size via GET -> mutate -> PUT + If-Match.
     *
     * @param  array<string, array<string, string>>  $desiredVolumeDevices
     */
    public function reconcileInstanceDevices(
        PendingRequest $client,
        string $project,
        string $instanceName,
        array $desiredVolumeDevices,
        ?int $rootSizeGb = null,
    ): Response {
        return $this->mutateInstanceDevicesWithEtag(
            $client,
            $project,
            $instanceName,
            static function (array $devices) use ($desiredVolumeDevices, $rootSizeGb): array {
                foreach ($devices as $key => $dev) {
                    if ($key === 'root' || ! is_array($dev)) {
                        continue;
                    }
                    if (Cast::string($dev['type'] ?? '') === 'disk' && Cast::string($dev['source'] ?? '') !== '') {
                        unset($devices[$key]);
                    }
                }
                foreach ($desiredVolumeDevices as $key => $spec) {
                    $devices[$key] = $spec;
                }
                if ($rootSizeGb !== null && isset($devices['root']) && is_array($devices['root'])) {
                    $devices['root']['size'] = sprintf('%dGiB', $rootSizeGb);
                }

                return $devices;
            },
        );
    }

    /**
     * Execute GET -> mutate devices -> PUT with If-Match ETag, retrying HTTP 412 up to 3 times.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutator
     */
    private function mutateInstanceDevicesWithEtag(PendingRequest $client, string $project, string $instanceName, callable $mutator): Response
    {
        $url = sprintf('/1.0/instances/%s', rawurlencode($instanceName));
        $lastResponse = null;

        for ($attempt = 0; $attempt < 4; $attempt++) {
            /** @var Response $getRes */
            $getRes = (clone $client)->withQueryParameters(['project' => $project])->get($url);
            if (! $getRes->successful()) {
                throw new RuntimeException(sprintf('Failed to fetch instance [%s/%s] for device update (HTTP %d).', $project, $instanceName, $getRes->status()));
            }

            $metadata = $getRes->json('metadata');
            if (! is_array($metadata)) {
                throw new RuntimeException(sprintf('Malformed instance metadata for [%s/%s].', $project, $instanceName));
            }

            $etag = $getRes->header('ETag');
            /** @var array<string, mixed> $devices */
            $devices = Cast::arrayOrNull($metadata['devices'] ?? null) ?? [];
            $devices = $mutator($devices);
            /** @var array<string, mixed> $payload */
            $payload = $metadata;
            $payload['devices'] = $devices;

            $req = (clone $client)->withQueryParameters(['project' => $project]);
            if ($etag !== '') {
                $req = $req->withHeaders(['If-Match' => $etag]);
            }

            /** @var Response $putRes */
            $putRes = $req->put($url, $payload);
            if ($putRes->status() !== 412) {
                return $putRes;
            }

            $lastResponse = $putRes;
            if ($attempt < 3) {
                usleep(random_int(40_000, 120_000));
            }
        }

        return $lastResponse;
    }
}
