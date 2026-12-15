<?php

declare(strict_types=1);

namespace CorePanel\Support\Media;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\FileRemover\DefaultFileRemover;
use Spatie\MediaLibrary\Support\FileRemover\FileRemover;

final class DeferredAvatarFileRemover implements FileRemover
{
    private readonly FileRemover $delegate;

    private readonly AvatarMediaRenameJournal $renameJournal;

    /** @var array<string, Media> */
    private array $removed = [];

    /** @var array<string, Media> */
    private array $created = [];

    /** @param list<string> $collections */
    public function __construct(
        Filesystem $mediaFileSystem,
        Factory $filesystem,
        ?FileRemover $delegate = null,
        private readonly ?Model $owner = null,
        private readonly array $collections = [],
    ) {
        $this->delegate = $delegate ?? new DefaultFileRemover($mediaFileSystem, $filesystem);
        $this->renameJournal = new AvatarMediaRenameJournal($filesystem);
    }

    public function removeAllFiles(Media $media): void
    {
        if ($this->protects($media)) {
            $this->removed[(string) $media->getKey()] = clone $media;

            return;
        }

        $this->delegate->removeAllFiles($media);
    }

    public function trackSaving(Media $media): void
    {
        if (! $media->exists) {
            return;
        }

        $original = clone $media;
        $original->setRawAttributes($media->getRawOriginal(), true);
        if (! $this->protects($original) && ! $this->protects($media)) {
            return;
        }

        if (! $this->protects($original) || ! $this->protects($media)) {
            throw new \LogicException('Avatar media ownership changes require a separate operation.');
        }

        $this->renameJournal->record($original, $media);
    }

    public function trackSaved(Media $media): void
    {
        if ($this->protects($media)) {
            $this->renameJournal->verifySaved($media);
        }
    }

    public function assertRenamesCompleted(): void
    {
        $this->renameJournal->assertCompleted();
    }

    public function rollBackRenames(): void
    {
        $this->renameJournal->rollBack();
    }

    public function trackCreated(Media $media): void
    {
        if ($this->protects($media)) {
            $this->created[(string) $media->getKey()] = clone $media;
        }
    }

    /** @return array<string, Media> */
    public function created(): array
    {
        return $this->created;
    }

    private function protects(Media $media): bool
    {
        return $this->owner !== null
            && $media->model_type === $this->owner->getMorphClass()
            && (string) $media->model_id === (string) $this->owner->getKey()
            && in_array($media->collection_name, $this->collections, true);
    }

    public function removeResponsiveImages(Media $media, string $conversionName): void
    {
        $this->delegate->removeResponsiveImages($media, $conversionName);
    }

    public function removeFile(string $path, string $disk): void
    {
        $this->delegate->removeFile($path, $disk);
    }

    /** @return array<string, Media> */
    public function removed(): array
    {
        return $this->removed;
    }

    /** @param iterable<Media> $mediaItems */
    public function discardFiles(iterable $mediaItems): void
    {
        foreach ($mediaItems as $media) {
            try {
                $this->delegate->removeAllFiles($media);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }
}
