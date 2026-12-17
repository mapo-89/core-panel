<?php

declare(strict_types=1);

namespace CorePanel\Domain\Permission\Actions;

use CorePanel\Domain\Permission\DTOs\RoleData;
use CorePanel\Support\Permissions\PermissionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\GuardDoesNotMatch;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

final readonly class SyncRolePermissionsAction
{
    public function __construct(private PermissionService $permissions) {}

    /**
     * @param  list<string>  $permissionNames
     */
    public function execute(Model $role, array $permissionNames): RoleData
    {
        try {
            return $role->getConnection()->transaction(fn (): RoleData => RoleData::fromModel(
                $this->permissions->syncRolePermissions($role, $permissionNames)
            ));
        } catch (PermissionDoesNotExist|GuardDoesNotMatch) {
            throw ValidationException::withMessages(['permissions' => __('validation.exists', ['attribute' => __('common.ui.permissions')])]);
        }
    }
}
