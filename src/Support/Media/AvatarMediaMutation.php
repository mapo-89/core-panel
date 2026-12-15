<?php

declare(strict_types=1);

namespace CorePanel\Support\Media;

use Closure;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\FileRemover\DefaultFileRemover;
use Spatie\MediaLibrary\Support\FileRemover\FileRemover;

final class AvatarMediaMutation
{
    /**
     * @template T
     *
     * @param  Model&HasMedia  $owner
     * @param  list<string>  $collections
     * @param  Closure(): T  $operation
     * @return T
     */
    public function run(Model $owner, array $collections, Closure $operation): mixed
    {
        $configuredRemover = config('media-library.file_remover_class');
        if ($configuredRemover === DeferredAvatarFileRemover::class) {
            // Re-entrant media listeners must not start another replacement before
            // the current avatar mutation has completed.
            throw new LogicException('An avatar mutation is already in progress.');
        }

        $connection = $owner->getConnection();

        return $connection->transaction(function () use ($owner, $collections, $operation, $configuredRemover, $connection): mixed {
            $owner->newQueryWithoutScopes()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
            $previous = $this->mediaItems($owner, $collections);
            $delegateClass = is_string($configuredRemover) ? $configuredRemover : DefaultFileRemover::class;
            /** @var FileRemover $delegate */
            $delegate = app($delegateClass);
            $remover = new DeferredAvatarFileRemover(app(Filesystem::class), app(Factory::class), $delegate, $owner, $collections);

            // A nested user update transaction may still roll back after this method
            // returns. Files of deleted rows must survive until the outer commit.
            $connection->afterCommit(fn () => $remover->discardFiles($remover->removed()));
            $batch = app(AvatarMediaRollbackBatch::class);
            $sequence = $batch->nextSequence();
            $connection->afterRollBack(function () use ($batch, $sequence, $connection, $remover, $previous): void {
                $batch->queue($connection, $sequence, function () use ($remover, $previous): void {
                    $remover->rollBackRenames();
                    $remover->discardFiles(array_diff_key($remover->created() + $remover->removed(), $previous));
                });
            });

            app()->instance(DeferredAvatarFileRemover::class, $remover);
            config(['media-library.file_remover_class' => DeferredAvatarFileRemover::class]);

            try {
                $result = $operation();
                $remover->assertRenamesCompleted();

                return $result;
            } finally {
                config(['media-library.file_remover_class' => $configuredRemover]);
                app()->forgetInstance(DeferredAvatarFileRemover::class);

                $owner->unsetRelation('media');
            }
        });
    }

    /**
     * @param  Model&HasMedia  $owner
     * @param  list<string>  $collections
     * @return array<string, Media>
     */
    private function mediaItems(Model $owner, array $collections): array
    {
        $owner->unsetRelation('media');
        $items = [];

        foreach ($collections as $collection) {
            foreach ($owner->getMedia($collection) as $media) {
                $key = $media->getKey();
                if (is_int($key) || is_string($key)) {
                    $items[(string) $key] = $media;
                }
            }
        }

        return $items;
    }
}
