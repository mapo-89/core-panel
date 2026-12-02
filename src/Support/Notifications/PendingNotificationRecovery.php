<?php

declare(strict_types=1);

namespace CorePanel\Support\Notifications;

use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use Illuminate\Support\Facades\Schema;

class PendingNotificationRecovery
{
    public function recover(): bool
    {
        if (! Schema::hasTable('core_panel_notification_deliveries')) {
            return true;
        }

        NotificationDelivery::query()->where('status', 'queued')->where('updated_at', '<', now()->subMinutes(15))
            ->orderBy('created_at')->limit(100)->get(['id'])->each(function (NotificationDelivery $delivery): void {
                SendOperationalNotification::dispatch($delivery->getKey())->afterCommit();
            });

        return true;
    }
}
