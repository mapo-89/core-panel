<?php

declare(strict_types=1);

use CorePanel\Support\UserGroups\UserGroupModelManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_group_permissions', function (Blueprint $table): void {
            $table->foreignId('user_group_id')->constrained(app(UserGroupModelManager::class)->newModel()->getTable())->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained((string) config('permission.table_names.permissions', 'permissions'))->cascadeOnDelete();
            $table->primary(['user_group_id', 'permission_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_group_permissions');
    }
};
