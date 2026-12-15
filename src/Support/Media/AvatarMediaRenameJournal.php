<?php

declare(strict_types=1);

namespace CorePanel\Support\Media;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use LogicException;
use RuntimeException;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

final class AvatarMediaRenameJournal
{
    /** @var list<array{disk:Filesystem,from:string,to:string}> */
    private array $renames = [];

    /** @var array<string, list<array{disk:Filesystem,from:string,to:string}>> */
    private array $pending = [];

    public function __construct(private readonly Factory $filesystem) {}

    public function record(Media $original, Media $changed): void
    {
        $oldPaths = PathGeneratorFactory::create($original);
        $newPaths = PathGeneratorFactory::create($changed);

        // Spatie can move entire directories on update. Do not permit such
        // changes within an avatar mutation, where those moves cannot be
        // isolated from unrelated files on a custom path generator.
        if (
            $original->disk !== $changed->disk
            || $original->conversions_disk !== $changed->conversions_disk
            || $oldPaths->getPath($original) !== $newPaths->getPath($changed)
            || $oldPaths->getPathForConversions($original) !== $newPaths->getPathForConversions($changed)
            || $oldPaths->getPathForResponsiveImages($original) !== $newPaths->getPathForResponsiveImages($changed)
        ) {
            throw new LogicException('Avatar media disk and directory changes require a separate operation.');
        }

        if ($original->file_name === $changed->file_name) {
            return;
        }

        $moves = [];
        $this->recordMove($moves, $this->filesystem->disk($changed->disk), $original->getPathRelativeToRoot(), $changed->getPathRelativeToRoot(), required: true);
        $conversions = ConversionCollection::createForMedia($changed);
        $directory = $newPaths->getPathForConversions($changed);
        foreach ($changed->getMediaConversionNames() as $name) {
            $conversion = $conversions->getByName($name);
            $this->recordMove(
                $moves,
                $this->filesystem->disk($changed->conversions_disk ?: $changed->disk),
                $directory.$conversion->getConversionFile($original),
                $directory.$conversion->getConversionFile($changed),
            );
        }

        // Preflight every target before any Spatie updating observer runs.
        $key = (string) $changed->getKey();
        if (isset($this->pending[$key])) {
            throw new LogicException('An avatar media rename is already pending.');
        }

        $this->renames = [...$this->renames, ...$moves];
        $this->pending[$key] = $moves;
    }

    /**
     * @param  list<array{disk:Filesystem,from:string,to:string}>  $moves
     */
    private function recordMove(array &$moves, Filesystem $disk, string $from, string $to, bool $required = false): void
    {
        if ($from === $to) {
            return;
        }

        if (! $disk->exists($from)) {
            if ($required) {
                throw new LogicException('Cannot rename an avatar media file that does not exist.');
            }

            return;
        }

        if ($disk->exists($to)) {
            throw new LogicException('Avatar media rename destination already exists.');
        }

        $moves[] = ['disk' => $disk, 'from' => $from, 'to' => $to];
    }

    public function verifySaved(Media $media): void
    {
        $key = (string) $media->getKey();
        foreach ($this->pending[$key] ?? [] as ['disk' => $disk, 'from' => $from, 'to' => $to]) {
            if (! $disk->exists($to) || $disk->exists($from)) {
                throw new RuntimeException('Avatar media rename did not complete.');
            }
        }

        unset($this->pending[$key]);
    }

    public function assertCompleted(): void
    {
        if ($this->pending !== []) {
            throw new RuntimeException('An avatar media rename was not saved.');
        }
    }

    public function rollBack(): void
    {
        foreach (array_reverse($this->renames) as ['disk' => $disk, 'from' => $from, 'to' => $to]) {
            try {
                if (! $disk->exists($to)) {
                    continue;
                }

                // Some remote adapters can leave both paths after a partial move.
                $restored = $disk->exists($from) ? $disk->delete($to) : $disk->move($to, $from);
                if (! $restored) {
                    throw new RuntimeException('Unable to roll back an avatar media rename.');
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }
}
