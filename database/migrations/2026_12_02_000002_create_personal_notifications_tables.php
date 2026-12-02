<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_panel_notification_preferences', function (Blueprint $table): void {
            $table->string('user_id')->primary();
            $table->json('preferences');
        });
        Schema::create('core_panel_personal_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('user_id');
            $table->string('event');
            $table->text('payload');
            $table->timestampTz('read_at')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_panel_personal_notifications');
        Schema::dropIfExists('core_panel_notification_preferences');
    }
};
