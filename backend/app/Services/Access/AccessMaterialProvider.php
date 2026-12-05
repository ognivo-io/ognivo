<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\AccessProvision;
use App\Support\Cast;

/**
 * Provides and scrubs ephemeral encrypted guest access material stored in access_provisions.
 */
final class AccessMaterialProvider
{
    private const int PURGE_CHUNK_SIZE = 1000;

    /**
     * Return the decrypted hashed password for the latest unexpired provision of a VM, or null.
     */
    public function getHashedPassword(int $vmId, ?int $credentialRevision = null): ?string
    {
        $provision = $this->getActiveProvision($vmId, $credentialRevision);
        if ($provision === null) {
            return null;
        }

        $hashedPassword = $provision->hashed_password;

        return is_string($hashedPassword) && $hashedPassword !== '' ? $hashedPassword : null;
    }

    /**
     * Query the latest unexpired AccessProvision with non-null hashed_password for a VM.
     */
    public function getActiveProvision(int $vmId, ?int $credentialRevision = null): ?AccessProvision
    {
        $query = AccessProvision::query()
            ->where('vm_id', $vmId)
            ->whereNotNull('hashed_password')
            ->where('expires_at', '>', now());

        if ($credentialRevision !== null) {
            $query->where('credential_revision', $credentialRevision);
        }

        return $query->orderByDesc('id')->first();
    }

    /**
     * Extend the expiration of unconsumed password material for a VM revision when a hash is still present.
     */
    public function extendTtl(int $vmId, int $revision): void
    {
        $ttlMinutes = Cast::int(config('provisioning.access_material_ttl_minutes', 30), 30);

        AccessProvision::query()
            ->where('vm_id', $vmId)
            ->where('credential_revision', $revision)
            ->whereNotNull('hashed_password')
            ->update([
                'expires_at' => now()->addMinutes($ttlMinutes),
            ]);
    }

    /**
     * Scrub hashed_password and record consumed_at on matching non-consumed rows for a VM.
     */
    public function consumeForVm(int $vmId, ?int $credentialRevision = null): void
    {
        $query = AccessProvision::query()
            ->where('vm_id', $vmId)
            ->whereNull('consumed_at');

        if ($credentialRevision !== null) {
            $query->where('credential_revision', $credentialRevision);
        }

        $query->update([
            'hashed_password' => null,
            'consumed_at' => now(),
        ]);
    }

    /**
     * Scrub hashed_password and ensure consumed_at is set on all provision rows for a VM.
     */
    public function clearForVm(int $vmId): void
    {
        $now = now();

        AccessProvision::query()
            ->where('vm_id', $vmId)
            ->whereNull('consumed_at')
            ->update([
                'hashed_password' => null,
                'consumed_at' => $now,
            ]);

        AccessProvision::query()
            ->where('vm_id', $vmId)
            ->whereNotNull('hashed_password')
            ->update([
                'hashed_password' => null,
            ]);
    }

    /**
     * Nullify expired hashed_password values in bounded chunks and return the cleared row count.
     */
    public function purgeExpired(): int
    {
        $cutoff = now();
        $totalCleared = 0;

        do {
            $ids = AccessProvision::query()
                ->where('expires_at', '<=', $cutoff)
                ->whereNotNull('hashed_password')
                ->orderBy('id')
                ->limit(self::PURGE_CHUNK_SIZE)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            /** @var list<int> $idList */
            $idList = $ids->map(static fn (mixed $id): int => Cast::int($id))->values()->all();

            $cleared = Cast::int(
                AccessProvision::query()
                    ->whereIn('id', $idList)
                    ->whereNotNull('hashed_password')
                    ->update(['hashed_password' => null])
            );

            $totalCleared += $cleared;
        } while ($ids->count() === self::PURGE_CHUNK_SIZE && $cleared > 0);

        return $totalCleared;
    }
}
