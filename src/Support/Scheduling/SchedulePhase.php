<?php

declare(strict_types=1);

namespace CorePanel\Support\Scheduling;

use InvalidArgumentException;

final class SchedulePhase
{
    public static function minutes(int $interval, int $offset = 0): string
    {
        if ($interval < 1 || $interval > 60 || 60 % $interval !== 0 || $offset < 0 || $offset >= $interval) {
            throw new InvalidArgumentException('The interval must divide an hour and the offset must be smaller than the interval.');
        }

        if ($interval === 60) {
            return $offset.' * * * *';
        }

        return $offset === 0
            ? ($interval === 1 ? '* * * * *' : '*/'.$interval.' * * * *')
            : sprintf('%d-%d/%d * * * *', $offset, 60 - $interval + $offset, $interval);
    }
}
