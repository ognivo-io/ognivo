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
use App\Services\Hypervisor\GuestOs\Contracts\GuestOsAdapterInterface;

/**
 * Resolves the appropriate guest OS adapter from an approved Image model or image name string.
 */
final class GuestOsResolver
{
    /**
     * Ordered map of image name keywords to Ognivo's suggested cloud-variant usernames for admin UI discovery.
     *
     * @var array<string, string>
     */
    private const array SUGGESTED_CLOUD_USERNAMES = [
        'alpine' => 'alpine',
        'cachyos' => 'cachyos',
        'archlinux' => 'arch',
        'sles' => 'sles',
        'opensuse' => 'opensuse',
        'suse' => 'opensuse',
        'gentoo' => 'gentoo',
        'freebsd' => 'freebsd',
        'openeuler' => 'root',
        'amazonlinux' => 'ec2-user',
        'amazon' => 'ec2-user',
        'almalinux' => 'almalinux',
        'rocky' => 'rocky',
        'centos' => 'centos',
        'fedora' => 'fedora',
        'oracle' => 'oracle',
        'rhel' => 'rhel',
        'azurelinux' => 'azureuser',
        'mariner' => 'azureuser',
        'kali' => 'kali',
        'devuan' => 'devuan',
        'raspberry-pi-os' => 'pi',
        'raspbian' => 'pi',
        'debian' => 'debian',
        'linuxmint' => 'mint',
        'ubuntu' => 'ubuntu',
        'pop-os' => 'ubuntu',
        'pop_os' => 'ubuntu',
    ];

    /**
     * Resolve a guest OS adapter for the given image model or name, defaulting unknown images to Debian/Ubuntu.
     */
    public function resolve(Image|string|null $image): GuestOsAdapterInterface
    {
        return $this->resolveKnown($image) ?? new DebianOsAdapter;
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
            $this->containsAny($normalized, ['cachyos', 'archlinux'])
            || $this->containsWord($normalized, 'arch')
        ) {
            return new ArchOsAdapter;
        }

        if ($this->containsAny($normalized, ['sles', 'opensuse', 'suse'])) {
            return new SuseOsAdapter;
        }

        if ($this->containsAny($normalized, ['gentoo'])) {
            return new GentooOsAdapter;
        }

        if ($this->containsAny($normalized, ['freebsd'])) {
            return new BsdOsAdapter;
        }

        if ($this->containsAny($normalized, ['openeuler'])) {
            return new RhelOsAdapter(disableSecureBoot: true);
        }

        if ($this->containsAny($normalized, [
            'amazonlinux',
            'amazon',
            'almalinux',
            'rocky',
            'centos',
            'fedora',
            'oracle',
            'rhel',
            'azurelinux',
            'mariner',
        ])) {
            return new RhelOsAdapter;
        }

        if (
            $this->containsAny($normalized, [
                'kali',
                'devuan',
                'raspberry-pi-os',
                'raspbian',
                'debian',
                'linuxmint',
                'ubuntu',
                'pop-os',
                'pop_os',
            ])
            || $this->containsWord($normalized, 'mint')
        ) {
            return new DebianOsAdapter;
        }

        return null;
    }

    /**
     * Suggest the default SSH/cloud-init username for an image based on its name, variant, and source.
     */
    public function suggestDefaultUser(string $imageName, ?string $variant = null, ?string $source = null): ?string
    {
        $normalizedName = strtolower(trim($imageName));
        if ($normalizedName === '') {
            return null;
        }

        $adapter = $this->resolveKnown($normalizedName);
        if ($adapter === null) {
            return null;
        }

        $normalizedVariant = $variant !== null ? strtolower(trim($variant)) : null;
        if ($normalizedVariant === '') {
            $normalizedVariant = null;
        }

        if ($normalizedVariant === null) {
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
            return $this->suggestCloudUsername($normalizedName);
        }

        if (
            $normalizedVariant === null
            && (
                ($source !== null && str_contains(strtolower($source), 'cloud-images.ubuntu.com'))
                || $adapter instanceof SuseOsAdapter
            )
        ) {
            return $this->suggestCloudUsername($normalizedName);
        }

        return null;
    }

    private function suggestCloudUsername(string $normalizedName): ?string
    {
        foreach (self::SUGGESTED_CLOUD_USERNAMES as $keyword => $username) {
            if (str_contains($normalizedName, $keyword)) {
                return $username;
            }
        }

        if ($this->containsWord($normalizedName, 'arch')) {
            return 'arch';
        }

        if ($this->containsWord($normalizedName, 'mint')) {
            return 'mint';
        }

        return null;
    }

    private function containsWord(string $haystack, string $word): bool
    {
        return preg_match('/(^|[^a-z0-9])'.preg_quote($word, '/').'([^a-z0-9]|$)/', $haystack) === 1;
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
