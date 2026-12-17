<?php

declare(strict_types=1);

namespace CorePanel\Domain\UserGroup\Policies;

use CorePanel\Support\Permissions\PermissionService;
use CorePanel\Support\UserGroups\GroupPermissionService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final readonly class UserGroupPolicy
{
    public function __construct(
        private PermissionService $permissions,
        private GroupPermissionService $groupPermissions,
    ) {}

    public function viewAny(Authenticatable $user): bool
    {
        return $this->permissions->userHas($user, 'user-groups.view');
    }

    public function view(Authenticatable $user, Model $userGroup): bool
    {
        return $this->permissions->userHas($user, 'user-groups.view');
    }

    public function create(Authenticatable $user): bool
    {
        return $this->permissions->userHas($user, 'user-groups.create');
    }

    public function import(Authenticatable $user): bool
    {
        return $this->permissions->userHas($user, 'user-groups.import');
    }

    public function update(Authenticatable $user, Model $userGroup): bool
    {
        return $this->permissions->userHas($user, 'user-groups.update');
    }

    public function updatePermissions(Authenticatable $user, Model $userGroup): bool
    {
        $ability = $this->groupPermissions->canManageAllPermissions($user) ? 'update' : 'view';

        return $this->groupPermissions->canManage($user) && Gate::forUser($user)->allows($ability, $userGroup);
    }

    public function delete(Authenticatable $user, Model $userGroup): bool
    {
        return $this->permissions->userHas($user, 'user-groups.delete');
    }

    public function restore(Authenticatable $user, Model $userGroup): bool
    {
        return $this->permissions->userHas($user, 'user-groups.update');
    }
}
