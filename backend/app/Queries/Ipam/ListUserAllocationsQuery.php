<?php

declare(strict_types=1);

namespace App\Queries\Ipam;

use App\DTO\Network\ListIpAllocationsFilterDTO;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only query listing or paginating IP allocations visible to a user.
 */
final readonly class ListUserAllocationsQuery
{
    /**
     * @return Collection<int, IpAllocation>
     */
    public function get(User $user, ListIpAllocationsFilterDTO $filter): Collection
    {
        return $this->buildQuery($user, $filter)->get();
    }

    /**
     * @return LengthAwarePaginator<int, IpAllocation>
     */
    public function paginate(User $user, ListIpAllocationsFilterDTO $filter, int $perPage = 10): LengthAwarePaginator
    {
        return $this->buildQuery($user, $filter)->paginate($perPage);
    }

    /**
     * @return Builder<IpAllocation>
     */
    private function buildQuery(User $user, ListIpAllocationsFilterDTO $filter): Builder
    {
        /** @var Builder<IpAllocation> $query */
        $query = IpAllocation::with(['pool.host', 'virtualMachine.host', 'user:id,name,email']);

        $this->applyScopeFilters($query, $user, $filter);

        if ($filter->search !== null) {
            $this->applySearchFilter($query, $filter->search);
        }

        return $query->orderBy('pool_id')->orderBy('address');
    }

    /**
     * @param  Builder<IpAllocation>  $query
     */
    private function applyScopeFilters(Builder $query, User $user, ListIpAllocationsFilterDTO $filter): void
    {
        $isAdmin = $user->hasRole('admin');
        if (! $isAdmin) {
            $query->where('user_id', $user->id);
        }

        if ($isAdmin && $filter->userId !== null) {
            $query->where('user_id', $filter->userId);
        }

        if ($filter->hostId !== null) {
            $query->whereIn('pool_id', IpPool::query()->where('host_id', $filter->hostId)->select('id'));
        }

        if ($filter->poolId !== null) {
            $query->where('pool_id', $filter->poolId);
        }

        if ($filter->ipVersion !== null) {
            $query->where('ip_allocations.ip_version', $filter->ipVersion);
        }

        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }
    }

    /**
     * @param  Builder<IpAllocation>  $query
     */
    private function applySearchFilter(Builder $query, string $search): void
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);

        if (preg_match('/^\d{1,3}(\.\d{1,3}){0,3}\.?$/', $search) === 1) {
            $this->applyEscapedLike($query, 'ip_string', "{$escaped}%");

            return;
        }

        if (str_contains($search, ':') && preg_match('/^[0-9a-fA-F:]+$/', $search) === 1) {
            $this->applyIpv6OrMacSearch($query, $search, $escaped);

            return;
        }

        $contains = "%{$escaped}%";
        $query->where(function (Builder $q) use ($contains): void {
            $q->whereHas('virtualMachine', function (Builder $sub) use ($contains): void {
                $this->applyEscapedLike($sub, 'name', $contains);
            })
                ->orWhereHas('pool', function (Builder $sub) use ($contains): void {
                    $this->applyEscapedLike($sub, 'name', $contains);
                })
                ->orWhereHas('user', function (Builder $uq) use ($contains): void {
                    $this->applyEscapedLike($uq, 'name', $contains);
                    $this->applyEscapedLike($uq, 'email', $contains, true);
                });
        });
    }

    /**
     * @param  Builder<IpAllocation>  $query
     */
    private function applyIpv6OrMacSearch(Builder $query, string $search, string $escaped): void
    {
        $lowerPrefix = strtolower($escaped).'%';
        $exactCanonicalIpv6 = null;

        try {
            $parsed = IpAddress::fromString($search);
            if ($parsed->family() === 6) {
                $exactCanonicalIpv6 = $parsed->toString();
            }
        } catch (InvalidIpAddressException) {
            $exactCanonicalIpv6 = null;
        }

        $query->where(function (Builder $q) use ($exactCanonicalIpv6, $lowerPrefix): void {
            $this->applyIpv6OrMacClause($q, $exactCanonicalIpv6, $lowerPrefix);
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function applyIpv6OrMacClause(Builder $query, ?string $exactCanonicalIpv6, string $lowerPrefix): void
    {
        if ($exactCanonicalIpv6 !== null) {
            $query->getQuery()->where('ip_string', $exactCanonicalIpv6);
            $this->applyEscapedLike($query, 'mac_address', $lowerPrefix, true);

            return;
        }

        $this->applyEscapedLike($query, 'ip_string', $lowerPrefix);
        $this->applyEscapedLike($query, 'mac_address', $lowerPrefix, true);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $column
     */
    private function applyEscapedLike(Builder $query, string $column, string $pattern, bool $booleanOr = false): void
    {
        $connection = $query->getConnection();
        $isSqlite = $connection instanceof Connection && $connection->getDriverName() === 'sqlite';

        if ($isSqlite) {
            $this->applySqliteEscapedLike($query, $column, $pattern, $booleanOr);

            return;
        }

        if ($booleanOr) {
            $query->getQuery()->orWhere($column, 'like', $pattern);

            return;
        }

        $query->getQuery()->where($column, 'like', $pattern);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $column
     */
    private function applySqliteEscapedLike(Builder $query, string $column, string $pattern, bool $booleanOr): void
    {
        $sql = "{$column} LIKE ? ESCAPE '\\'";
        if ($booleanOr) {
            $query->orWhereRaw($sql, [$pattern]);

            return;
        }

        $query->whereRaw($sql, [$pattern]);
    }
}
