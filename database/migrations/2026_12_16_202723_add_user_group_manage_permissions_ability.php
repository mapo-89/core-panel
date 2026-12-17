<?php

declare(strict_types=1);

use CorePanel\Support\Permissions\PermissionService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $permissions = app(PermissionService::class);
        $permissions->createPermission(['name' => 'user-groups.manage-permissions']);
        $permissions->resetCache();
    }

    public function down(): void
    {
        $permissions = app(PermissionService::class);
        $permissions->permissionModelClass()::query()
            ->where('name', 'user-groups.manage-permissions')
            ->where('guard_name', config('auth.defaults.guard', 'web'))
            ->delete();
        $permissions->resetCache();
    }
};
