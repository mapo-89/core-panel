<?php

declare(strict_types=1);

use CorePanel\Support\Permissions\PermissionService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $permissions = app(PermissionService::class);
        $permissions->createPermission(['name' => 'forms.export-submissions']);
        $permissions->resetCache();
    }

    public function down(): void
    {
        $permissions = app(PermissionService::class);
        $permissions->permissionModelClass()::query()
            ->where('name', 'forms.export-submissions')
            ->where('guard_name', config('auth.defaults.guard', 'web'))
            ->delete();
        $permissions->resetCache();
    }
};
