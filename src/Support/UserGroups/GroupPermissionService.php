<?php

declare(strict_types=1);

namespace CorePanel\Support\UserGroups;

use CorePanel\Support\Permissions\CorePanelPermissions;
use CorePanel\Support\Permissions\PermissionService;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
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
        return $actor !== null && $this->enabled() && (
            $this->canManageAllPermissions($actor)
            || app(PermissionService::class)->userHas($actor, CorePanelPermissions::MANAGE_USER_GROUP_PERMISSIONS)
        );
    }

    public function canManageAllPermissions(Authenticatable $actor): bool
    {
        $permissions = app(PermissionService::class);

        return $permissions->userHas($actor, 'user-groups.update')
            && $permissions->userHas($actor, 'roles.update');
    }

    public function inspectManagement(Authenticatable $actor, Model $group): Response
    {
        if (! $this->canManage($actor)) {
            return Response::deny();
        }

        $gate = Gate::forUser($actor);
        if ($this->canManageAllPermissions($actor)) {
            return $gate->inspect('update', $group);
        }

        $view = $gate->inspect('view', $group);

        return $view->allowed() ? $gate->inspect('updatePermissions', $group) : $view;
    }

    /** @return Collection<int, Model> */
    public function manageableCatalog(Authenticatable $actor): Collection
    {
        if (! $this->canManage($actor)) {
            return collect();
        }

        return $this->manageablePermissions($actor, $this->catalog())->values();
    }

    /**
     * @template TKey of array-key
     *
     * @param  Collection<TKey, Model>  $catalog
     * @return Collection<TKey, Model>
     */
    private function manageablePermissions(Authenticatable $actor, Collection $catalog): Collection
    {
        if ($this->canManageAllPermissions($actor)) {
            return $catalog;
        }

        $permissions = app(PermissionService::class);

        return $catalog->filter(static function (Model $permission) use ($actor, $permissions): bool {
            $name = (string) $permission->getAttribute('name');

            return $name !== CorePanelPermissions::MANAGE_USER_GROUP_PERMISSIONS
                && $permissions->userHas($actor, $name);
        });
    }

    /** @return list<array{label:string,value:string,color:string,disabled?:bool}> */
    public function groupOptions(?Authenticatable $actor): array
    {
        $groups = $this->groups->modelClass()::query()->orderBy('name')->get(['id', 'name', 'color']);
        $protectedIds = $this->protectedGroupIds($actor);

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

    /** @return list<string> */
    public function protectedGroupIds(?Authenticatable $actor): array
    {
        if (! $this->hasStorage() || ($actor !== null && app(PermissionService::class)->userHas($actor, 'roles.update'))) {
            return [];
        }

        return $this->groups->newModel()->getConnection()->table('user_group_permissions')
            ->distinct()->pluck('user_group_id')->map(static fn (mixed $id): string => (string) $id)->values()->all();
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

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public function sync(Model $group, array $names, ?Authenticatable $actor = null): array
    {
        $connection = $group->getConnection();

        return $connection->transaction(function () use ($group, $names, $connection, $actor): array {
            $lockedGroup = $group->newQuery()->withCount('users')->whereKey($group->getKey())->lockForUpdate()->firstOrFail();
            if ($actor !== null) {
                $this->inspectManagement($actor, $lockedGroup)->authorize();
            }
            $catalog = $this->catalog()->keyBy(static fn (Model $permission): string => (string) $permission->getAttribute('name'));
            if (array_diff($names, $catalog->keys()->all()) !== []) {
                throw ValidationException::withMessages(['permissions' => __('page-user-groups.invalid_permissions')]);
            }

            $assignments = $connection->table('user_group_permissions')->where('user_group_id', $group->getKey());
            $assignedIds = $assignments->pluck('permission_id');
            $current = $catalog->filter(static fn (Model $permission): bool => $assignedIds->contains($permission->getKey()));
            $affected = $catalog->only([...$names, ...$current->keys()->all()]);
            $manageable = $actor === null ? $affected : $this->manageablePermissions($actor, $affected);
            $preserved = $current->diffKeys($manageable);
            abort_if(array_diff($names, $manageable->keys()->all(), $preserved->keys()->all()) !== [], 403);

            $selected = $manageable->only($names);
            $assignments->whereIn('permission_id', $manageable->map(static fn (Model $permission) => $permission->getKey())->all())->delete();
            foreach ($selected as $permission) {
                $connection->table('user_group_permissions')->insert([
                    'user_group_id' => $group->getKey(),
                    'permission_id' => $permission->getKey(),
                ]);
            }

            return [...$selected->keys()->all(), ...$preserved->keys()->all()];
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
    public function authorizeProtectedGroups(?Authenticatable $actor, array $ids, bool $lock = true): void
    {
        if ($ids === [] || ! $this->hasStorage() || ($actor !== null && app(PermissionService::class)->userHas($actor, 'roles.update'))) {
            return;
        }

        $group = $this->groups->newModel();
        if ($lock) {
            $group->newQueryWithoutScopes()->whereKey($ids)->lockForUpdate()->get();
        }
        abort_if($group->getConnection()->table('user_group_permissions')->whereIn('user_group_id', $ids)->exists(), 403);
    }
}
