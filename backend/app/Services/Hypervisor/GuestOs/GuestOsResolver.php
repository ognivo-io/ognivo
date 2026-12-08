<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs;

use App\Models\Image;
use App\Services\Hypervisor\GuestOs\Adapters\AlpineOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\ArchOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\BsdOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\DebianOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\GentooOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\RhelOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\SuseOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\UbuntuOsAdapter;
use App\Services\Hypervisor\GuestOs\Contracts\GuestOsAdapterInterface;

/**
 * Resolves the appropriate guest OS adapter from an approved Image model or image name string.
 */
final class GuestOsResolver
{
    /**
     * Map of RHEL-family image keywords to their default cloud-init usernames.
     *
     * @var array<string, string>
     */
    private const array RHEL_FAMILY_USERNAMES = [
        'almalinux' => 'almalinux',
        'rocky' => 'rocky',
        'centos' => 'centos',
        'fedora' => 'fedora',
        'oracle' => 'cloud-user',
        'rhel' => 'cloud-user',
    ];

    /**
     * Resolve a guest OS adapter for the given image model or name, defaulting unknown images to Ubuntu.
     */
    public function resolve(Image|string|null $image): GuestOsAdapterInterface
    {
        return $this->resolveKnown($image) ?? new UbuntuOsAdapter;
    }

    /**
     * Resolve a guest OS adapter for a known image model or name, returning null when unrecognized.
     */
    public function resolveKnown(Image|string|null $image): ?GuestOsAdapterInterface
    {
        $normalized = strtolower(trim($image instanceof Image ? $image->name : (string) $image));

        if ($normalized === '') {
            return null;
        }

        if ($this->containsAny($normalized, ['alpine'])) {
            return new AlpineOsAdapter;
        }

        if (
            $this->containsAny($normalized, ['archlinux', 'cachyos'])
            || preg_match('/(^|[^a-z0-9])arch([^a-z0-9]|$)/', $normalized) === 1
        ) {
            return new ArchOsAdapter;
        }

        if ($this->containsAny($normalized, ['opensuse', 'sles', 'suse'])) {
            return new SuseOsAdapter;
        }

        if ($this->containsAny($normalized, ['gentoo'])) {
            return new GentooOsAdapter;
        }

        if ($this->containsAny($normalized, ['freebsd', 'openbsd', 'netbsd'])) {
            return new BsdOsAdapter;
        }

        if ($this->containsAny($normalized, ['openeuler'])) {
            return new RhelOsAdapter('root', disableSecureBoot: true);
        }

        if ($this->containsAny($normalized, ['amazonlinux', 'amazon'])) {
            return new RhelOsAdapter('ec2-user');
        }

        foreach (self::RHEL_FAMILY_USERNAMES as $keyword => $username) {
            if (str_contains($normalized, $keyword)) {
                return new RhelOsAdapter($username);
            }
        }

        if ($this->containsAny($normalized, ['debian', 'kali', 'devuan'])) {
            return new DebianOsAdapter;
        }

        if ($this->containsAny($normalized, ['ubuntu', 'linuxmint', 'pop-os', 'pop_os'])) {
            return new UbuntuOsAdapter;
        }

        return null;
    }

    /**
     * Suggest the default SSH/cloud-init username for an image based on its name, variant, and source.
     */
    public function suggestDefaultUser(string $imageName, ?string $variant = null, ?string $source = null): ?string
    {
        $adapter = $this->resolveKnown($imageName);
        if ($adapter === null) {
            return null;
        }

        $normalizedVariant = $variant !== null ? strtolower(trim($variant)) : null;
        if ($normalizedVariant === '') {
            $normalizedVariant = null;
        }

        if ($normalizedVariant === null) {
            $normalizedName = strtolower(trim($imageName));
            if (str_ends_with($normalizedName, '/cloud')) {
                $normalizedVariant = 'cloud';
            } elseif (str_ends_with($normalizedName, '/default')) {
                $normalizedVariant = 'default';
            }
        }

        if ($normalizedVariant === 'default') {
            return 'root';
        }

        if ($normalizedVariant === 'cloud') {
            if (
                str_contains(strtolower($imageName), 'rocky')
                && $source !== null
                && str_contains(strtolower($source), 'images.linuxcontainers.org')
            ) {
                return 'cloud-user';
            }

            return $adapter->defaultUsername();
        }

        if (
            $normalizedVariant === null
            && (
                ($source !== null && str_contains(strtolower($source), 'cloud-images.ubuntu.com'))
                || $adapter instanceof SuseOsAdapter
            )
        ) {
            return $adapter->defaultUsername();
        }

        return null;
    }

    /**
     * Check whether the normalized image string contains any of the given keywords.
     *
     * @param  list<string>  $keywords
     */
    private function containsAny(string $haystack, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
