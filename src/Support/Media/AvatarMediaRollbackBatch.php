<?php

declare(strict_types=1);

namespace CorePanel\Support\Media;

use Closure;
use Illuminate\Database\Connection;
use WeakMap;

/**
 * Laravel may invoke sibling savepoint rollback callbacks in registration order.
 * Filesystem compensation must run in reverse mutation order.
 */
final class AvatarMediaRollbackBatch
{
    /** @var WeakMap<Connection, array<int, Closure(): void>> */
    private WeakMap $pending;

    private int $sequence = 0;

    public function __construct()
    {
        $this->pending = new WeakMap;
    }

    public function nextSequence(): int
    {
        return ++$this->sequence;
    }

    /** @param Closure(): void $rollback */
    public function queue(Connection $connection, int $sequence, Closure $rollback): void
    {
        $callbacks = $this->pending[$connection] ?? [];
        $callbacks[$sequence] = $rollback;
        $this->pending[$connection] = $callbacks;
    }

    public function flush(Connection $connection): void
    {
        $callbacks = $this->pending[$connection] ?? [];
        unset($this->pending[$connection]);
        krsort($callbacks);

        foreach ($callbacks as $rollback) {
            $rollback();
        }
    }
}
