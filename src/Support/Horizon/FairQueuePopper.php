<?php

declare(strict_types=1);

namespace CorePanel\Support\Horizon;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\WorkerQueuePaused;
use Illuminate\Queue\Events\WorkerQueueResumed;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Worker;

final class FairQueuePopper
{
    public const WORKER_NAME = 'core-panel-fair';

    private int $nextIndex = 0;

    /** @var list<string> */
    private array $pausedQueues = [];

    public function __construct(private readonly QueueManager $manager, private readonly Dispatcher $events) {}

    public function register(): bool
    {
        if (config('queue.connections.redis.driver') !== 'redis' || config('queue.connections.redis.block_for') !== null) {
            // @phpstan-ignore argument.type (Laravel 13 explicitly accepts null to unregister a named pop callback.)
            Worker::popUsing(self::WORKER_NAME, null);

            return false;
        }

        Worker::popUsing(self::WORKER_NAME, $this);

        return true;
    }

    /** @param Closure(string, int): ?Job $pop */
    public function __invoke(Closure $pop, string $queue): ?Job
    {
        $queues = explode(',', $queue);
        $count = count($queues);

        /** @var list<string> $paused */
        $paused = Worker::$pausable ? $this->manager->getPausedQueues('redis', $queues) : [];
        foreach (array_diff($paused, $this->pausedQueues) as $name) {
            $this->events->dispatch(new WorkerQueuePaused('redis', $name));
        }

        foreach (array_diff($this->pausedQueues, $paused) as $name) {
            $this->events->dispatch(new WorkerQueueResumed('redis', $name));
        }

        $this->pausedQueues = $paused;

        for ($offset = 0; $offset < $count; $offset++) {
            $index = ($this->nextIndex + $offset) % $count;
            $name = $queues[$index];
            if (in_array($name, $paused, true)) {
                continue;
            }

            $job = $pop($name, $offset);
            if ($job !== null) {
                $this->nextIndex = ($index + 1) % $count;

                return $job;
            }
        }

        return null;
    }
}
