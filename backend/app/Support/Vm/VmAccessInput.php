<?php

declare(strict_types=1);

namespace App\Support\Vm;

use App\Support\Cast;

/**
 * Shared input-parsing helpers for VM provisioning and lifecycle action DTOs.
 */
final class VmAccessInput
{
    /**
     * Parse and deduplicate integer SSH key IDs from raw request input.
     *
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    public static function parseSshKeyIds(array $data): array
    {
        if (! array_key_exists('ssh_key_ids', $data) || ! is_array($data['ssh_key_ids'])) {
            return [];
        }

        $seen = [];
        $result = [];
        foreach ($data['ssh_key_ids'] as $value) {
            $id = Cast::int($value);
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                $result[] = $id;
            }
        }

        return $result;
    }

    /**
     * Return a non-empty string value for the given key, or null otherwise.
     *
     * @param  array<string, mixed>  $data
     */
    public static function nonEmptyString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
