<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StorageVolume;
use App\Models\User;
use App\Models\VirtualMachine;

/**
 * Authorization policy enforcing strict tenant isolation for custom storage volumes.
 */
final class StorageVolumePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, StorageVolume $volume): bool
    {
        return $user->hasRole('admin') || $volume->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function attach(User $user, StorageVolume $volume, VirtualMachine $vm): bool
    {
        if (! $this->view($user, $volume)) {
            return false;
        }

        if (! $user->hasRole('admin') && $vm->isSuspended()) {
            return false;
        }

        return $volume->user_id === $vm->user_id && $volume->host_id === $vm->host_id;
    }

    public function detach(User $user, StorageVolume $volume): bool
    {
        if (! $this->view($user, $volume)) {
            return false;
        }

        if (! $user->hasRole('admin') && $volume->attachment?->virtualMachine?->isSuspended() === true) {
            return false;
        }

        return true;
    }

    public function resize(User $user, StorageVolume $volume): bool
    {
        if (! $this->view($user, $volume)) {
            return false;
        }

        if (! $user->hasRole('admin') && $volume->attachment?->virtualMachine?->isSuspended() === true) {
            return false;
        }

        return true;
    }

    public function delete(User $user, StorageVolume $volume): bool
    {
        return $this->view($user, $volume);
    }

    public function confirmDeletion(User $user, StorageVolume $volume): bool
    {
        return $user->hasRole('admin');
    }
}
