<?php

declare(strict_types=1);

namespace CorePanel\Support\Scheduling;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final class CorePanelSchedule
{
    /** @var \WeakMap<Schedule, true> */
    private \WeakMap $registered;

    public function __construct()
    {
        $this->registered = new \WeakMap;
    }

    public function register(Schedule $schedule): void
    {
        if (isset($this->registered[$schedule])) {
            return;
        }

        $this->registered[$schedule] = true;

        $schedule->command('core-panel:notifications:dispatch')->everyMinute()->withoutOverlapping(2);

        if ((bool) config('core-panel.horizon.enabled', true) && app()->bound('command.horizon.snapshot')) {
            $offset = config('core-panel.horizon.snapshot_minute_offset', 0);
            try {
                if (! is_int($offset) && (! is_string($offset) || ! ctype_digit($offset))) {
                    throw new InvalidArgumentException('Invalid Horizon snapshot minute offset.');
                }

                $expression = SchedulePhase::minutes(5, (int) $offset);
            } catch (InvalidArgumentException) {
                Log::warning('Invalid Horizon snapshot minute offset; using the default five-minute schedule.');
                $expression = SchedulePhase::minutes(5);
            }

            $schedule->command('horizon:snapshot')->cron($expression);
        }

        if ((bool) config('database-backups.enabled', config('core-panel.administration.database_backups.enabled', true))) {
            $schedule->command('database-backups:auto')->everyMinute()->withoutOverlapping(60);
        }

        if ((bool) config('core-panel.administration.system_updates.enabled', true)) {
            $schedule->command('system-updates:auto')->everyMinute()->withoutOverlapping(20)->onOneServer();
        }
    }
}
