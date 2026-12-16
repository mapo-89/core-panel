<?php

declare(strict_types=1);

namespace CorePanel\Support\Logs;

use Illuminate\Support\Facades\File;

final class LogFileManager
{
    public function clear(LogFileData $file): void
    {
        if (! $file->canClear) {
            throw new \RuntimeException('The requested log file cannot be cleared.');
        }

        if (! File::exists($file->path)) {
            throw new \RuntimeException('The requested log file could not be found.');
        }

        if (File::put($file->path, '') === false) {
            throw new \RuntimeException('The requested log file could not be cleared.');
        }
    }

    public function delete(LogFileData $file): void
    {
        if (! $file->canDelete) {
            throw new \RuntimeException('The requested log file cannot be deleted.');
        }

        if (! File::exists($file->path)) {
            throw new \RuntimeException('The requested log file could not be found.');
        }

        if (! File::delete($file->path)) {
            throw new \RuntimeException('The requested log file could not be deleted.');
        }
    }
}
