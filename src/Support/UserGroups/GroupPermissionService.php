<?php

declare(strict_types=1);

namespace CorePanel\Support\UserGroups;

use CorePanel\Support\Permissions\PermissionService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Guard;

final class GroupPermissionService
{
    public function __construct(private readonly UserGroupModelManager $groups) {}

    public function enabled(): bool
    {
        $permission = app(PermissionService::class)->permissionModelClass();

        return ! config('permission.teams', false)
            && (new $permission)->getConnection() === $this->groups->newModel()->getConnection()
            && $this->hasStorage();
    }

    private function hasStorage(): bool
    {
        return $this->groups->newModel()->getConnection()->getSchemaBuilder()->hasTable('user_group_permissions');
    }

    public function canManage(?Authenticatable $actor): bool
    {
        return $actor !== null && $this->enabled()
            && app(PermissionService::class)->userHas($actor, 'roles.update');
    }

    /** @return list<array{label:string,value:string,color:string,disabled?:bool}> */
    public function groupOptions(?Authenticatable $actor): array
    {
        $groups = $this->groups->modelClass()::query()->orderBy('name')->get(['id', 'name', 'color']);
        $protectedIds = [];
        if ($this->hasStorage() && ($actor === null || ! app(PermissionService::class)->userHas($actor, 'roles.update'))) {
            $protectedIds = $this->groups->newModel()->getConnection()->table('user_group_permissions')
                ->distinct()->pluck('user_group_id')->map(static fn (mixed $id): string => (string) $id)->all();
        }

        return $groups->map(static function (Model $group) use ($protectedIds): array {
            $option = [
                'label' => (string) $group->getAttribute('name'),
                'value' => (string) $group->getKey(),
                'color' => (string) ($group->getAttribute('color') ?: '#6366F1'),
            ];

            if (in_array($option['value'], $protectedIds, true)) {
                $option['disabled'] = true;
            }

            return $option;
        })->values()->all();
    }

    /** @return Collection<int, Model> */
    public function catalog(): Collection
    {
        return app(PermissionService::class)->permissions()
            ->where('guard_name', (string) config('auth.defaults.guard', 'web'))->values();
    }

    /**
     * @param  list<int|string>  $groupIds
     * @return array<string, list<string>>
     */
    public function namesByGroup(array $groupIds): array
    {
        if ($groupIds === [] || ! $this->enabled()) {
            return [];
        }

        $group = $this->groups->newModel();
        $table = (string) config('permission.table_names.permissions', 'permissions');
        $rows = $group->getConnection()->table('user_group_permissions')
            ->join($table, $table.'.id', '=', 'user_group_permissions.permission_id')
            ->whereIn('user_group_permissions.user_group_id', $groupIds)
            ->where($table.'.guard_name', (string) config('auth.defaults.guard', 'web'))
            ->select('user_group_permissions.user_group_id', $table.'.name')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->user_group_id][] = (string) $row->name;
        }

        return $result;
    }

    private function userPermissionQuery(Authenticatable $user, ?string $guard = null): ?Builder
    {
        if (! $user instanceof Model || ! method_exists($user, 'userGroups') || ! $this->enabled()) {
            return null;
        }

        $guard ??= Guard::getDefaultName($user);
        if (! Guard::getNames($user)->contains($guard)) {
            return null;
        }

        $relation = $user->userGroups();
        if (! $relation instanceof BelongsToMany || $relation->getRelated()->getConnection() !== $this->groups->newModel()->getConnection()) {
            return null;
        }

        $group = $relation->getRelated();
        $table = (string) config('permission.table_names.permissions', 'permissions');
        $groupIds = $relation->getQuery()->reorder()->select($group->getQualifiedKeyName());

        return $group->getConnection()->table('user_group_permissions')
            ->join($table, $table.'.id', '=', 'user_group_permissions.permission_id')
            ->whereIn('user_group_permissions.user_group_id', $groupIds)
            ->where($table.'.guard_name', $guard);
    }

    /** @return list<string> */
    public function namesForUser(Authenticatable $user, ?string $guard = null): array
    {
        $table = (string) config('permission.table_names.permissions', 'permissions');

        return $this->userPermissionQuery($user, $guard)?->distinct()->pluck($table.'.name')
            ->map(static fn (mixed $name): string => (string) $name)->values()->all() ?? [];
    }

    public function allows(Authenticatable $user, string $permission, ?string $guard = null): bool
    {
        $table = (string) config('permission.table_names.permissions', 'permissions');

        return $this->userPermissionQuery($user, $guard)?->where($table.'.name', $permission)->exists() ?? false;
    }

    /** @param list<string> $names */
    public function sync(Model $group, array $names): void
    {
        $connection = $group->getConnection();
        $connection->transaction(function () use ($group, $names, $connection): void {
            $group->newQuery()->whereKey($group->getKey())->lockForUpdate()->firstOrFail();
            $ids = $this->catalog()->whereIn('name', $names)->map(static fn (Model $permission) => $permission->getKey())->all();
            if (count($ids) !== count(array_unique($names))) {
                throw ValidationException::withMessages(['permissions' => __('page-user-groups.invalid_permissions')]);
            }
            $connection->table('user_group_permissions')->where('user_group_id', $group->getKey())->delete();
            foreach ($ids as $id) {
                $connection->table('user_group_permissions')->insert([
                    'user_group_id' => $group->getKey(),
                    'permission_id' => $id,
                ]);
            }
        });
    }

    /** @param list<int|string> $requestedIds */
    public function authorizeMembershipChanges(Authenticatable $actor, Model $user, array $requestedIds): void
    {
        if (! $this->hasStorage() || app(PermissionService::class)->userHas($actor, 'roles.update') || ! method_exists($user, 'userGroups')) {
            return;
        }

        $relation = $user->userGroups();
        if (! $relation instanceof BelongsToMany) {
            return;
        }

        $currentIds = $relation->newPivotQuery()->pluck($relation->getRelatedPivotKeyName())->map(static fn (mixed $id): string => (string) $id)->all();
        $requestedIds = array_map('strval', $requestedIds);
        $changedIds = [...array_diff($currentIds, $requestedIds), ...array_diff($requestedIds, $currentIds)];
        $this->authorizeProtectedGroups($actor, array_values($changedIds));
    }

    /** @param list<int|string> $ids */
    public function authorizeProtectedGroups(?Authenticatable $actor, array $ids): void
    {
        if ($ids === [] || ! $this->hasStorage() || ($actor !== null && app(PermissionService::class)->userHas($actor, 'roles.update'))) {
            return;
        }

        $group = $this->groups->newModel();
        $group->newQueryWithoutScopes()->whereKey($ids)->lockForUpdate()->get();
        abort_if($group->getConnection()->table('user_group_permissions')->whereIn('user_group_id', $ids)->exists(), 403);
    }
}
