<?php

declare(strict_types=1);

namespace App\Support\Storage;

use App\Models\StorageVolumeAttachment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Validates and normalizes guest mount paths for filesystem custom storage volumes.
 */
final class MountPathValidator
{
    /**
     * @var list<string>
     */
    private const array DENYLIST = [
        '/', '/bin', '/boot', '/dev', '/etc', '/lib', '/lib64',
        '/proc', '/root', '/run', '/sbin', '/sys', '/usr', '/var/run',
    ];

    public static function normalize(string $path): string
    {
        $trimmed = trim($path);
        $collapsed = preg_replace('#/+#', '/', $trimmed);
        $normalized = is_string($collapsed) ? $collapsed : $trimmed;
        if ($normalized === '/') {
            return '/';
        }

        return rtrim($normalized, '/');
    }

    /**
     * @throws ValidationException
     */
    public static function validate(string $rawPath, ?int $vmId = null, ?int $excludeVolumeId = null): string
    {
        if (str_contains($rawPath, "\0") || preg_match('/[\x00-\x1F\x7F]/', $rawPath) === 1) {
            throw ValidationException::withMessages(['mount_path' => [__('messages.storage.mount_path_invalid')]]);
        }

        $path = self::normalize($rawPath);
        if ($path === '' || ! str_starts_with($path, '/') || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1) {
            throw ValidationException::withMessages(['mount_path' => [__('messages.storage.mount_path_invalid')]]);
        }

        foreach (self::DENYLIST as $denied) {
            if ($denied === '/' && $path === '/') {
                throw ValidationException::withMessages(['mount_path' => [__('messages.storage.mount_path_denied')]]);
            }
            if ($denied !== '/' && ($path === $denied || str_starts_with($path, $denied.'/'))) {
                throw ValidationException::withMessages(['mount_path' => [__('messages.storage.mount_path_denied')]]);
            }
        }

        if ($vmId !== null) {
            $duplicate = StorageVolumeAttachment::query()
                ->where('virtual_machine_id', $vmId)
                ->where('mount_path', $path)
                ->when($excludeVolumeId !== null, fn (Builder $q): Builder => $q->where('storage_volume_id', '!=', $excludeVolumeId))
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['mount_path' => [__('messages.storage.mount_path_duplicate')]]);
            }
        }

        return $path;
    }
}
