<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpPool;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Support\Cast;
use Illuminate\Validation\ValidationException;

/**
 * Validates image capability profiles for admin updates, instance creation, and guest access options.
 */
final class ImageProfileValidator
{
    public function __construct(
        private readonly GuestOsResolver $guestOsResolver = new GuestOsResolver,
    ) {}

    /**
     * Validate raw or persisted capability profile data for an image and instance type.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function validateProfileData(Image $image, string $instanceType, array $data): void
    {
        $normalizedType = $this->normalizeInstanceType($instanceType);
        if (! in_array($normalizedType, ['container', 'virtual-machine'], true)) {
            throw ValidationException::withMessages([
                'instance_type' => ['Instance type must be container or virtual-machine.'],
            ]);
        }

        $hasCloudInit = Cast::bool($data['has_cloud_init'] ?? false);
        $hasAgent = $normalizedType === 'virtual-machine' && Cast::bool($data['has_agent'] ?? false);
        $canExec = $normalizedType === 'container' || $hasAgent;

        $sshServer = $data['ssh_server'] ?? SshServerMode::Absent;
        if (! $sshServer instanceof SshServerMode) {
            $sshServer = SshServerMode::tryFrom(Cast::string($sshServer));
        }

        if ($sshServer === null) {
            throw ValidationException::withMessages([
                'ssh_server' => ['The selected ssh_server mode is invalid.'],
            ]);
        }

        $defaultUser = isset($data['default_user']) && is_string($data['default_user']) && trim($data['default_user']) !== ''
            ? trim($data['default_user'])
            : null;

        $source = $data['capabilities_source'] ?? CapabilitiesSource::Declared;
        if (! $source instanceof CapabilitiesSource) {
            $source = CapabilitiesSource::tryFrom(Cast::string($source));
        }

        if ($source === null) {
            throw ValidationException::withMessages([
                'capabilities_source' => ['The selected capabilities_source is invalid.'],
            ]);
        }

        // Rule 1 (Spec 5.1): A profile cannot be saved as usable when capabilities_source is unknown.
        if ($source === CapabilitiesSource::Unknown) {
            throw ValidationException::withMessages([
                'capabilities_source' => ['A profile with capabilities_source "unknown" cannot be saved as usable.'],
            ]);
        }

        // Rule 2 (Spec 5.5, Decision U7): VMs require either cloud-init or incus-agent; no admin override.
        if ($normalizedType === 'virtual-machine' && ! $hasCloudInit && ! $hasAgent) {
            throw ValidationException::withMessages([
                'has_cloud_init' => [
                    'Virtual machine profiles require either cloud-init (has_cloud_init) or incus-agent (has_agent) to provision access.',
                ],
            ]);
        }

        // Rule 3 (Spec 5.5, Decision SC-2): Exec-capable profiles require default_user; cloud-init-only VMs allow null.
        if ($canExec && $defaultUser === null) {
            throw ValidationException::withMessages([
                'default_user' => [
                    'A default_user is required whenever exec access is enabled (containers or agent-enabled virtual machines).',
                ],
            ]);
        }

        // Rule 4 (Spec 5.5): ssh_server=install requires a known guest OS adapter with an sshInstallSpec and provisioning support.
        if ($sshServer === SshServerMode::Install) {
            if ($this->guestOsResolver->resolveKnown($image->name)?->sshInstallSpec() === null) {
                throw ValidationException::withMessages([
                    'ssh_server' => ['Automatic SSH server installation is not supported for this distribution.'],
                ]);
            }

            if (! $canExec && ! $hasCloudInit) {
                throw ValidationException::withMessages([
                    'ssh_server' => ['Automatic SSH server installation requires either exec access or cloud-init.'],
                ]);
            }
        }
    }

    /**
     * Validate that an image has a usable capability profile compatible with instance creation options and pools.
     *
     * @throws ValidationException
     */
    public function validateProfileForCreation(
        Image $image,
        string $instanceType,
        ?IpPool $ipv4Pool = null,
        ?IpPool $ipv6Pool = null,
        bool $hasTenantCloudInit = false,
    ): ImageTypeProfile {
        $normalizedType = $this->normalizeInstanceType($instanceType);
        $profile = $image->profileForType($normalizedType);

        if ($profile === null || ! $profile->isUsable()) {
            throw ValidationException::withMessages([
                'os_image' => [
                    "Image \"{$image->name}\" has no usable capability profile for instance type \"{$normalizedType}\".",
                ],
            ]);
        }

        $this->validateProfileData($image, $profile->instance_type, [
            'has_cloud_init' => $profile->has_cloud_init,
            'has_agent' => $profile->has_agent,
            'ssh_server' => $profile->ssh_server,
            'default_user' => $profile->default_user,
            'capabilities_source' => $profile->capabilities_source,
        ]);

        if ($this->requiresCloudInit($normalizedType, $ipv4Pool, $ipv6Pool, $hasTenantCloudInit) && ! $profile->has_cloud_init) {
            $message = "Image \"{$image->name}\" requires cloud-init (has_cloud_init) for the selected network mode or cloud-init configuration.";
            $exception = ValidationException::withMessages([
                'os_image' => [$message],
            ]);
            $exception->response = response()->json([
                'message' => $message,
                'code' => 'IMAGE_CLOUD_INIT_REQUIRED',
                'errors' => $exception->errors(),
            ], 422);

            throw $exception;
        }

        return $profile;
    }

    /**
     * Validate SSH key and password mode choices against the image profile's SSH server capability.
     *
     * @param  array<array-key, mixed>  $sshKeyIds
     *
     * @throws ValidationException
     */
    public function validateAccessRequestOptions(ImageTypeProfile $profile, array $sshKeyIds, string $passwordMode): void
    {
        if ($sshKeyIds !== [] && $profile->ssh_server === SshServerMode::Absent) {
            throw ValidationException::withMessages([
                'ssh_key_ids' => ['SSH keys cannot be configured when the image profile ssh_server mode is absent.'],
            ]);
        }

        if ($passwordMode === 'none' && $sshKeyIds === []) {
            throw ValidationException::withMessages([
                'password_mode' => ['Password mode "none" requires at least one SSH key and an image profile with SSH server support.'],
            ]);
        }
    }

    /**
     * Normalize instance type aliases such as 'vm' to 'virtual-machine'.
     */
    private function normalizeInstanceType(string $instanceType): string
    {
        return $instanceType === 'vm' ? 'virtual-machine' : $instanceType;
    }

    /**
     * Determine whether cloud-init is required for the requested instance type, IP pools, or tenant user-data.
     */
    private function requiresCloudInit(
        string $instanceType,
        ?IpPool $ipv4Pool,
        ?IpPool $ipv6Pool,
        bool $hasTenantCloudInit,
    ): bool {
        if ($hasTenantCloudInit) {
            return true;
        }

        foreach ([$ipv4Pool, $ipv6Pool] as $pool) {
            if ($pool === null) {
                continue;
            }

            if ($pool->network_mode === 'manual') {
                return true;
            }

            if ($instanceType === 'virtual-machine' && $pool->network_mode === 'routed') {
                return true;
            }
        }

        return false;
    }
}
