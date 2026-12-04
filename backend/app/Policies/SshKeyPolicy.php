<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SshKey;
use App\Models\User;

/**
 * Authorization policy ensuring tenants manage only their own SSH public keys.
 */
final class SshKeyPolicy
{
    /**
     * Determine whether the user can list their own SSH keys.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the given SSH key.
     */
    public function view(User $user, SshKey $sshKey): bool
    {
        return (int) $sshKey->user_id === (int) $user->id;
    }

    /**
     * Determine whether the user can register a new SSH key.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can delete the given SSH key.
     */
    public function delete(User $user, SshKey $sshKey): bool
    {
        return (int) $sshKey->user_id === (int) $user->id;
    }
}
