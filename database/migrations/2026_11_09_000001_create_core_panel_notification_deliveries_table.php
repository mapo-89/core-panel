<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_panel_notification_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('deduplication_key', 64)->unique();
            $table->string('channel', 20);
            $table->string('status', 20)->default('queued')->index();
            $table->text('payload');
            $table->string('last_error')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_panel_notification_deliveries');
    }
};
