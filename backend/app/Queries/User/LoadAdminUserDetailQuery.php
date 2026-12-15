<?php

declare(strict_types=1);

namespace App\Queries\User;

use App\Models\User;
use App\Services\UserService;

/**
 * Read-only query loading detail relations and workload counts on a User model.
 */
final readonly class LoadAdminUserDetailQuery
{
    public function handle(User $user): User
    {
        $user->loadMissing(['roles:id,name', 'quota', 'quotaGroup'])
            ->loadCount(UserService::workloadCountRelations());

        return $user;
    }
}
