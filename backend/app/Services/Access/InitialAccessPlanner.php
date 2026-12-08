<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Image\SshServerMode;
use App\Enums\Vm\InstanceType;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\SshKey;
use App\Services\Hypervisor\CloudConfigComposer;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Services\ImageProfileValidator;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Shared planner for initial VM creation and reinstallation guest access material.
 */
final class InitialAccessPlanner
{
    public function __construct(
        private readonly ImageProfileValidator $profileValidator,
        private readonly GuestPasswordHasher $passwordHasher,
        private readonly GuestOsResolver $guestOsResolver,
        private readonly CloudConfigComposer $cloudConfigComposer,
    ) {}

    /**
     * Validate access inputs, resolve SSH keys, hash/generate password, derive SSH policy, and collect warnings.
     *
     * @param  list<int>  $sshKeyIds
     *
     * @throws ValidationException
     */
    public function plan(
        Image $image,
        ImageTypeProfile $profile,
        InstanceType $instanceType,
        int $ownerUserId,
        ?string $rawPasswordMode,
        mixed $rawPassword,
        array $sshKeyIds,
        ?string $tenantUserData,
        string $sshKeyOwnershipErrorMessage = 'One or more selected SSH keys do not belong to the authenticated user.',
    ): InitialAccessPlan {
        $passwordMode = ($rawPasswordMode !== null && $rawPasswordMode !== '')
            ? $rawPasswordMode
            : 'generate';

        if (! in_array($passwordMode, GuestPasswordPolicy::INITIAL_MODES, true)) {
            throw ValidationException::withMessages([
                'password_mode' => ['The selected password_mode is invalid.'],
            ]);
        }

        if ($passwordMode === 'custom') {
            if (! is_string($rawPassword) || $rawPassword === '') {
                throw ValidationException::withMessages([
                    'password' => ['The password field is required when password_mode is custom.'],
                ]);
            }

            $passwordLength = mb_strlen($rawPassword);
            if ($passwordLength < GuestPasswordPolicy::MIN_LENGTH || $passwordLength > GuestPasswordPolicy::MAX_LENGTH) {
                throw ValidationException::withMessages([
                    'password' => [sprintf(
                        'The password field must be between %d and %d characters.',
                        GuestPasswordPolicy::MIN_LENGTH,
                        GuestPasswordPolicy::MAX_LENGTH,
                    )],
                ]);
            }
        }

        $this->profileValidator->validateAccessRequestOptions($profile, $sshKeyIds, $passwordMode);

        /** @var list<string> $sshPublicKeys */
        $sshPublicKeys = [];
        if ($sshKeyIds !== []) {
            /** @var Collection<int, SshKey> $sshKeyModels */
            $sshKeyModels = SshKey::query()
                ->where('user_id', $ownerUserId)
                ->whereIn('id', $sshKeyIds)
                ->orderBy('id')
                ->get(['id', 'public_key']);

            if ($sshKeyModels->count() !== count($sshKeyIds)) {
                throw ValidationException::withMessages([
                    'ssh_key_ids' => [$sshKeyOwnershipErrorMessage],
                ]);
            }

            foreach ($sshKeyModels as $sshKeyModel) {
                if ($sshKeyModel->public_key !== '') {
                    $sshPublicKeys[] = $sshKeyModel->public_key;
                }
            }
        }

        $accessMethod = $profile->initialAccessMethod();
        $defaultUser = $profile->default_user;
        $guestPasswordSet = $passwordMode !== 'none';
        $sshPasswordAuth = $guestPasswordSet && $sshKeyIds === [] && $profile->ssh_server !== SshServerMode::Absent;

        $generatedPassword = null;
        $hashedPassword = null;

        if ($passwordMode === 'generate') {
            $generatedPassword = $this->passwordHasher->generatePlaintext();
            $hashedPassword = $this->passwordHasher->hash($generatedPassword);
        } elseif ($passwordMode === 'custom') {
            $hashedPassword = $this->passwordHasher->hash(Cast::string($rawPassword));
        }

        /** @var list<string> $warnings */
        $warnings = [];
        if ($tenantUserData !== null || $accessMethod === 'cloud_init') {
            $osAdapter = $this->guestOsResolver->resolve($image);
            $sshInstallSpec = $profile->ssh_server === SshServerMode::Install
                ? $osAdapter->sshInstallSpec()
                : null;

            $composed = $this->cloudConfigComposer->compose(
                tenantUserData: $tenantUserData,
                accessMethod: $accessMethod,
                defaultUser: $defaultUser,
                hashedPassword: $hashedPassword,
                sshPublicKeys: $sshPublicKeys,
                sshInstallSpec: $sshInstallSpec,
                osAdapter: $osAdapter,
                instanceType: $instanceType,
                sshPasswordAuth: $sshPasswordAuth,
            );
            $warnings = $composed->warnings;
        }

        return new InitialAccessPlan(
            passwordMode: $passwordMode,
            generatedPassword: $generatedPassword,
            hashedPassword: $hashedPassword,
            sshKeyIds: $sshKeyIds,
            sshPublicKeys: $sshPublicKeys,
            accessMethod: $accessMethod,
            defaultUser: $defaultUser,
            warnings: $warnings,
            guestPasswordSet: $guestPasswordSet,
            sshPasswordAuth: $sshPasswordAuth,
        );
    }
}
