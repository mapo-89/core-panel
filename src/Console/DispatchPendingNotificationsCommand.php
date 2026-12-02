<?php

declare(strict_types=1);

namespace CorePanel\Console;

use CorePanel\Support\Notifications\PendingNotificationRecovery;
use Illuminate\Console\Command;

final class DispatchPendingNotificationsCommand extends Command
{
    protected $signature = 'core-panel:notifications:dispatch';

    protected $description = 'Resume pending operational notification deliveries';

    public function handle(PendingNotificationRecovery $recovery): int
    {
        return $recovery->recover() ? self::SUCCESS : self::FAILURE;
    }
}
