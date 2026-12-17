<?php

declare(strict_types=1);

use CorePanel\Support\Media\DeferredAvatarFileRemover;
use CorePanel\Support\Media\MediaService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;

beforeEach(function (): void {
    config(['media-library.disk_name' => 'public', 'media-library.conversions_disk_name' => null]);
});

it('imports avatar data urls into a media collection', function (): void {
    $model = new class extends Model implements HasMedia
    {
        public ?string $capturedFilePath = null;

        public ?string $capturedFileName = null;

        public ?string $capturedCollection = null;

        public ?string $capturedFileContents = null;

        public function media(): MorphMany
        {
            throw new BadMethodCallException('Not needed for this test.');
        }

        public function addMedia(string|UploadedFile $file): FileAdder
        {
            $this->capturedFilePath = $file;

            return new class($this) extends FileAdder
            {
                public function __construct(private readonly object $model)
                {
                    parent::__construct(null);
                }

                public function usingFileName(string $fileName): static
                {
                    $this->model->capturedFileName = $fileName;

                    return $this;
                }

                public function toMediaCollection(string $collectionName = 'default', string $diskName = ''): Media
                {
                    $this->model->capturedCollection = $collectionName;
                    $this->model->capturedFileContents = file_get_contents((string) $this->model->capturedFilePath) ?: null;

                    $media = new Media;
                    $media->file_name = $this->model->capturedFileName;
                    $media->collection_name = $collectionName;
                    $media->path = $this->model->capturedFilePath;

                    foreach ($this->customProperties as $key => $value) {
                        $media->setCustomProperty($key, $value);
                    }

                    return $media;
                }
            };
        }

        public function copyMedia(string|UploadedFile $file): FileAdder
        {
            throw new BadMethodCallException('Not needed for this test.');
        }

        public function hasMedia(string $collectionName = ''): bool
        {
            return false;
        }

        public function getMedia(string $collectionName = 'default', array|callable $filters = []): Collection
        {
            return collect();
        }

        public function clearMediaCollection(string $collectionName = 'default'): HasMedia
        {
            return $this;
        }

        public function clearMediaCollectionExcept(string $collectionName = 'default', array|Collection $excludedMedia = []): HasMedia
        {
            return $this;
        }

        public function shouldDeletePreservingMedia(): bool
        {
            return false;
        }

        public function loadMedia(string $collectionName): Collection
        {
            return collect();
        }

        public function addMediaConversion(string $name): Conversion
        {
            throw new BadMethodCallException('Not needed for this test.');
        }

        public function registerMediaConversions(?Media $media = null): void {}

        public function registerMediaCollections(): void {}

        public function registerAllMediaConversions(): void {}

        public function getMediaCollection(string $collectionName = 'default'): ?MediaCollection
        {
            return null;
        }

        public function getMediaModel(): string
        {
            return Media::class;
        }
    };

    $contents = 'fake-avatar-binary';
    $media = app(MediaService::class)->uploadFromUrlWithProperties(
        $model,
        'data:image/png;base64,'.base64_encode($contents),
        'avatars',
        customProperties: [
            'source' => 'socialite-avatar',
            'social_provider' => 'microsoft',
        ],
    );

    expect($model->capturedCollection)->toBe('avatars')
        ->and($model->capturedFileName)->toBe('avatar.png')
        ->and($model->capturedFilePath)->not->toBeNull()
        ->and($model->capturedFileContents)->toBe($contents)
        ->and($media->getCustomProperty('source'))->toBe('socialite-avatar')
        ->and($media->getCustomProperty('social_provider'))->toBe('microsoft')
        ->and($media->file_name)->toBe('avatar.png');
});

it('uses the native media-library base64 importer when the model provides it', function (): void {
    $model = new class extends Model implements HasMedia
    {
        public ?string $capturedBase64 = null;

        /**
         * @var array<string, mixed>
         */
        public array $capturedCustomProperties = [];

        public ?string $capturedFileName = null;

        public ?string $capturedCollection = null;

        public function media(): MorphMany
        {
            throw new BadMethodCallException('Not needed for this test.');
        }

        public function addMedia(string|UploadedFile $file): FileAdder
        {
            throw new BadMethodCallException('Not needed for this test.');
        }

        public function addMediaFromBase64(string $base64data, array|string ...$allowedMimeTypes): FileAdder
        {
            $this->capturedBase64 = $base64data;

            return new class($this) extends FileAdder
            {
                public function __construct(private readonly object $model)
                {
                    parent::__construct(null);
                }

                /**
                 * @param  array<string, mixed>  $customProperties
                 */
                public function withCustomProperties(array $customProperties): static
                {
                    $this->model->capturedCustomProperties = $customProperties;

                    return $this;
                }

                public function usingFileName(string $fileName): static
                {
                    $this->model->capturedFileName = $fileName;

                    return $this;
                }

                public function toMediaCollection(string $collectionName = 'default', string $diskName = ''): Media
                {
                    $this->model->capturedCollection = $collectionName;

                    $media = new Media;
                    $media->collection_name = $collectionName;
                    $media->file_name = $this->model->capturedFileName;

                    foreach ($this->model->capturedCustomProperties as $key => $value) {
                        $media->setCustomProperty($key, $value);
                    }

                    return $media;
                }
            };
        }

        public function copyMedia(string|UploadedFile $file): FileAdder
        {
            throw new BadMethodCallException('Not needed for this test.');
        }

        public function hasMedia(string $collectionName = ''): bool
        {
            return false;
        }

        public function getMedia(string $collectionName = 'default', array|callable $filters = []): Collection
        {
            return collect();
        }

        public function clearMediaCollection(string $collectionName = 'default'): HasMedia
        {
            return $this;
        }

        public function clearMediaCollectionExcept(string $collectionName = 'default', array|Collection $excludedMedia = []): HasMedia
        {
            return $this;
        }

        public function shouldDeletePreservingMedia(): bool
        {
            return false;
        }

        public function loadMedia(string $collectionName): Collection
        {
            return collect();
        }

        public function addMediaConversion(string $name): Conversion
        {
            throw new BadMethodCallException('Not needed for this test.');
        }

        public function registerMediaConversions(?Media $media = null): void {}

        public function registerMediaCollections(): void {}

        public function registerAllMediaConversions(): void {}

        public function getMediaCollection(string $collectionName = 'default'): ?MediaCollection
        {
            return null;
        }

        public function getMediaModel(): string
        {
            return Media::class;
        }
    };

    $media = app(MediaService::class)->uploadFromUrlWithProperties(
        $model,
        'data:image/png;base64,'.base64_encode('native-avatar'),
        'avatars',
        customProperties: [
            'source' => 'socialite-avatar',
            'social_provider' => 'microsoft',
        ],
    );

    expect($model->capturedBase64)->toStartWith('data:image/png;base64,')
        ->and($model->capturedFileName)->toBe('avatar.png')
        ->and($model->capturedCollection)->toBe('avatars')
        ->and($media->getCustomProperty('source'))->toBe('socialite-avatar')
        ->and($media->getCustomProperty('social_provider'))->toBe('microsoft');
});

final class AvatarLifecycleFixture extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $table = 'users';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

it('replaces an avatar and cleans old configured variants but preserves variants generated by upload listeners', function (): void {
    app()->register(MediaLibraryServiceProvider::class);
    $this->migrateScaffoldDatabase();
    Storage::fake('public');
    config(['core-panel.files.avatar.dependent_collections' => ['mail_avatars']]);
    $user = AvatarLifecycleFixture::query()->create([
        'id' => (string) Str::uuid(), 'email' => 'avatar-fixture@example.test',
        'first_name' => 'Fixture', 'last_name' => 'Avatar', 'password' => 'test',
    ]);
    $media = app(MediaService::class);
    $original = $media->upload($user, Illuminate\Http\UploadedFile::fake()->image('old.png'), 'avatars');
    $oldVariant = $media->upload($user, Illuminate\Http\UploadedFile::fake()->image('old-mail.png'), 'mail_avatars');
    $unrelated = $media->upload($user, Illuminate\Http\UploadedFile::fake()->image('unrelated.png'), 'documents');
    $retainedVariant = $media->upload($user, Illuminate\Http\UploadedFile::fake()->image('retained-mail.png'), 'mail_avatars');
    expect(fn () => $media->replaceCollectionFromUrl($user, 'invalid://fixture', 'avatars'))->toThrow(InvalidArgumentException::class);
    expect($user->refresh()->getMedia('avatars')->pluck('id')->all())->toBe([$original->getKey()])
        ->and($user->getMedia('mail_avatars')->pluck('id')->all())->toBe([$oldVariant->getKey(), $retainedVariant->getKey()]);
    $newVariant = null;
    Event::listen(MediaHasBeenAddedEvent::class, function ($event) use ($media, $retainedVariant, &$newVariant): void {
        if ($event->media->collection_name === 'avatars') {
            $retainedVariant->setCustomProperty('refreshed', true)->save();
            $newVariant = $media->upload($event->media->model, Illuminate\Http\UploadedFile::fake()->image('new-mail.png'), 'mail_avatars');
        }
    });
    $new = $media->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('new.png'), 'avatars');

    expect($user->refresh()->getMedia('avatars')->pluck('id')->all())->toBe([$new->getKey()])
        ->and($user->getMedia('mail_avatars')->pluck('id')->all())->toBe([$retainedVariant->getKey(), $newVariant?->getKey()])
        ->and($user->getMedia('documents')->pluck('id')->all())->toBe([$unrelated->getKey()])
        ->and(Media::query()->find($original->getKey()))->toBeNull()
        ->and(Media::query()->find($oldVariant->getKey()))->toBeNull();
    expect($media->removeAvatar($user))->toBeTrue();
    expect($user->refresh()->getMedia('avatars'))->toBeEmpty()
        ->and($user->getMedia('mail_avatars'))->toBeEmpty()
        ->and($user->getMedia('documents'))->toHaveCount(1);
    $media->upload($user, Illuminate\Http\UploadedFile::fake()->image('orphan.png'), 'mail_avatars');
    expect($media->removeAvatar($user))->toBeFalse()
        ->and($user->refresh()->getMedia('mail_avatars'))->toBeEmpty();
});

it('rejects a reentrant avatar replacement and completes the original mutation without losing the new image', function (): void {
    app()->register(MediaLibraryServiceProvider::class);
    $this->migrateScaffoldDatabase();
    Storage::fake('public');
    $user = AvatarLifecycleFixture::query()->create([
        'id' => (string) Str::uuid(), 'email' => 'avatar-overlap@example.test',
        'first_name' => 'Fixture', 'last_name' => 'Avatar', 'password' => 'test',
    ]);
    $service = app(MediaService::class);
    $old = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old.png'), 'avatars');
    Event::listen(MediaHasBeenAddedEvent::class, function ($event) use ($service, $user): void {
        if ($event->media->file_name === 'first.png') {
            expect(fn () => $service->replaceCollectionFile($user->fresh(), Illuminate\Http\UploadedFile::fake()->image('second.png'), 'avatars'))->toThrow(LogicException::class);
        }
    });

    $new = $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('first.png'), 'avatars');

    expect($user->refresh()->getMedia('avatars')->pluck('id')->all())->toBe([$new->getKey()])
        ->and(Storage::disk('public')->exists($new->getPathRelativeToRoot()))->toBeTrue()
        ->and(Storage::disk('public')->exists($old->getPathRelativeToRoot()))->toBeFalse();
});

it('rolls back failed avatar listeners including deleted and newly created media files', function (): void {
    app()->register(MediaLibraryServiceProvider::class);
    $this->migrateScaffoldDatabase();
    Storage::fake('public');
    config(['core-panel.files.avatar.dependent_collections' => ['mail_avatars']]);
    $user = AvatarLifecycleFixture::query()->create([
        'id' => (string) Str::uuid(), 'email' => 'avatar-listener@example.test',
        'first_name' => 'Fixture', 'last_name' => 'Avatar', 'password' => 'test',
    ]);
    $service = app(MediaService::class);
    $old = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old.png'), 'avatars');
    $variant = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old-mail.png'), 'mail_avatars');
    $before = Storage::disk('public')->allFiles();
    Event::listen(MediaHasBeenAddedEvent::class, function ($event) use ($service): void {
        if ($event->media->file_name === 'new.png') {
            $event->media->model->clearMediaCollection('mail_avatars');
            $service->upload($event->media->model, Illuminate\Http\UploadedFile::fake()->image('new-mail.png'), 'mail_avatars');
            throw new RuntimeException('listener failed');
        }
    });
    expect(fn () => $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('new.png'), 'avatars'))->toThrow(RuntimeException::class, 'listener failed');
    expect($user->refresh()->getMedia('avatars')->pluck('id')->all())->toBe([$old->getKey()])
        ->and($user->getMedia('mail_avatars')->pluck('id')->all())->toBe([$variant->getKey()])
        ->and(Storage::disk('public')->allFiles())->toBe($before)
        ->and(config('media-library.file_remover_class'))->not->toBe(DeferredAvatarFileRemover::class);
});

it('keeps original media files when a surrounding user transaction rolls back', function (): void {
    app()->register(MediaLibraryServiceProvider::class);
    $this->migrateScaffoldDatabase();
    Storage::fake('public');
    config(['core-panel.files.avatar.dependent_collections' => ['mail_avatars']]);
    $user = AvatarLifecycleFixture::query()->create([
        'id' => (string) Str::uuid(), 'email' => 'avatar-transaction@example.test',
        'first_name' => 'Fixture', 'last_name' => 'Avatar', 'password' => 'test',
    ]);
    $service = app(MediaService::class);
    $old = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old.png'), 'avatars');
    $variant = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old-mail.png'), 'mail_avatars');
    $before = Storage::disk('public')->allFiles();
    expect(fn () => $user->getConnection()->transaction(function () use ($service, $user, $old, $variant): void {
        $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('new.png'), 'avatars');
        expect(Storage::disk('public')->exists($old->getPathRelativeToRoot()))->toBeTrue()
            ->and(Storage::disk('public')->exists($variant->getPathRelativeToRoot()))->toBeTrue();
        throw new RuntimeException('user update failed');
    }))->toThrow(RuntimeException::class, 'user update failed');
    expect($user->refresh()->getMedia('avatars')->pluck('id')->all())->toBe([$old->getKey()])
        ->and($user->getMedia('mail_avatars')->pluck('id')->all())->toBe([$variant->getKey()])
        ->and(Storage::disk('public')->allFiles())->toBe($before);

    expect($service->importAvatarIfMissing($user, 'invalid://not-needed'))->toBeNull()
        ->and($user->refresh()->getMedia('avatars')->pluck('id')->all())->toBe([$old->getKey()]);
    expect($service->removeAvatar($user))->toBeTrue()
        ->and(Storage::disk('public')->allFiles())->toBeEmpty();
});

final class AvatarRenameFixture extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $table = 'users';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('preview')->width(16)->nonQueued();
    }
}

it('reverses an avatar listener file rename and its conversions on either an inner or outer rollback', function (string $outcome): void {
    app()->register(MediaLibraryServiceProvider::class);
    $this->migrateScaffoldDatabase();
    Storage::fake('public');
    config(['core-panel.files.avatar.dependent_collections' => ['mail_avatars'], 'media-library.image_driver' => 'gd']);
    $user = AvatarRenameFixture::query()->create([
        'id' => (string) Str::uuid(), 'email' => 'avatar-rename@example.test',
        'first_name' => 'Fixture', 'last_name' => 'Avatar', 'password' => 'test',
    ]);
    $service = app(MediaService::class);
    $old = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old.png'), 'avatars');
    $variant = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old-mail.png'), 'mail_avatars');
    $disk = Storage::disk('public');
    $originalPath = $variant->getPathRelativeToRoot();
    $conversionPath = $variant->getPathRelativeToRoot('preview');
    $originalContents = $disk->get($originalPath);
    $conversionContents = $disk->get($conversionPath);
    expect($originalContents)->not->toBeNull()->and($conversionContents)->not->toBeNull();
    $before = $disk->allFiles();

    Event::listen(MediaHasBeenAddedEvent::class, function ($event) use ($variant, $outcome, $disk, $originalPath, $conversionPath): void {
        if ($event->media->file_name === 'new.png') {
            $variant->file_name = 'intermediate.png';
            $variant->save();
            $variant->file_name = 'renamed-mail.png';
            $variant->save();
            expect($disk->exists($variant->getPathRelativeToRoot()))->toBeTrue()
                ->and($disk->exists($variant->getPathRelativeToRoot('preview')))->toBeTrue()
                ->and($disk->exists($originalPath))->toBeFalse()
                ->and($disk->exists($conversionPath))->toBeFalse();
            if ($outcome === 'listener-failure') {
                throw new RuntimeException('rename listener failed');
            }
        }
    });

    if ($outcome === 'listener-failure') {
        expect(fn () => $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('new.png'), 'avatars'))->toThrow(RuntimeException::class, 'rename listener failed');
    } elseif ($outcome === 'outer-failure') {
        expect(fn () => $user->getConnection()->transaction(function () use ($service, $user): void {
            $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('new.png'), 'avatars');
            throw new RuntimeException('outer user transaction failed');
        }))->toThrow(RuntimeException::class, 'outer user transaction failed');
    } else {
        $new = $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('new.png'), 'avatars');
        expect($user->refresh()->getMedia('avatars')->pluck('id')->all())->toBe([$new->getKey()])
            ->and($variant->fresh()->file_name)->toBe('renamed-mail.png')
            ->and($disk->get($variant->fresh()->getPathRelativeToRoot()))->toBe($originalContents)
            ->and($disk->get($variant->fresh()->getPathRelativeToRoot('preview')))->toBe($conversionContents);

        return;
    }

    expect($user->refresh()->getMedia('avatars')->pluck('id')->all())->toBe([$old->getKey()])
        ->and($variant->fresh()->file_name)->toBe('old-mail.png')
        ->and($disk->get($originalPath))->toBe($originalContents)
        ->and($disk->get($conversionPath))->toBe($conversionContents)
        ->and($disk->allFiles())->toBe($before);
})->with(['listener-failure', 'outer-failure', 'commit']);

it('rejects an avatar rename collision before overwriting a file and removes renamed newly created derivatives on rollback', function (): void {
    app()->register(MediaLibraryServiceProvider::class);
    $this->migrateScaffoldDatabase();
    Storage::fake('public');
    config(['core-panel.files.avatar.dependent_collections' => ['mail_avatars']]);
    $user = AvatarLifecycleFixture::query()->create([
        'id' => (string) Str::uuid(), 'email' => 'avatar-collision@example.test',
        'first_name' => 'Fixture', 'last_name' => 'Avatar', 'password' => 'test',
    ]);
    $service = app(MediaService::class);
    $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old.png'), 'avatars');
    $variant = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old-mail.png'), 'mail_avatars');
    $disk = Storage::disk('public');
    $collision = dirname($variant->getPathRelativeToRoot()).'/collision.png';
    $disk->put($collision, 'preserved-file');
    $before = $disk->allFiles();

    Event::listen(MediaHasBeenAddedEvent::class, function ($event) use ($service, $variant): void {
        if ($event->media->file_name === 'new.png') {
            $created = $service->upload($event->media->model, Illuminate\Http\UploadedFile::fake()->image('new-mail.png'), 'mail_avatars');
            $created->file_name = 'renamed-new-mail.png';
            $created->save();
            $variant->file_name = 'collision.png';
            $variant->save();
        }
    });

    expect(fn () => $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('new.png'), 'avatars'))->toThrow(LogicException::class, 'rename destination already exists');
    expect($variant->fresh()->file_name)->toBe('old-mail.png')
        ->and($disk->get($collision))->toBe('preserved-file')
        ->and($disk->allFiles())->toBe($before)
        ->and($user->refresh()->getMedia('avatars'))->toHaveCount(1)
        ->and($user->getMedia('mail_avatars'))->toHaveCount(1);
});

it('rolls back a rename when an updating listener cancels the database save', function (): void {
    app()->register(MediaLibraryServiceProvider::class);
    $this->migrateScaffoldDatabase();
    Storage::fake('public');
    config(['core-panel.files.avatar.dependent_collections' => ['mail_avatars']]);
    $user = AvatarLifecycleFixture::query()->create([
        'id' => (string) Str::uuid(), 'email' => 'avatar-cancel-rename@example.test',
        'first_name' => 'Fixture', 'last_name' => 'Avatar', 'password' => 'test',
    ]);
    $service = app(MediaService::class);
    $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old.png'), 'avatars');
    $variant = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old-mail.png'), 'mail_avatars');
    $before = Storage::disk('public')->allFiles();
    Event::listen('eloquent.updating: '.$variant::class, static function (Media $media): ?bool {
        return $media->file_name === 'cancelled.png' ? false : null;
    });
    Event::listen(MediaHasBeenAddedEvent::class, function ($event) use ($variant): void {
        if ($event->media->file_name === 'new.png') {
            $variant->file_name = 'cancelled.png';
            expect($variant->save())->toBeFalse();
        }
    });

    expect(fn () => $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('new.png'), 'avatars'))->toThrow(RuntimeException::class, 'rename was not saved');
    expect($variant->fresh()->file_name)->toBe('old-mail.png')
        ->and(Storage::disk('public')->allFiles())->toBe($before)
        ->and($user->refresh()->getMedia('avatars'))->toHaveCount(1);
});

it('rolls back file renames across multiple avatar mutations inside one enclosing transaction', function (): void {
    app()->register(MediaLibraryServiceProvider::class);
    $this->migrateScaffoldDatabase();
    Storage::fake('public');
    config(['core-panel.files.avatar.dependent_collections' => ['mail_avatars']]);
    $user = AvatarLifecycleFixture::query()->create([
        'id' => (string) Str::uuid(), 'email' => 'avatar-multi-scope-rename@example.test',
        'first_name' => 'Fixture', 'last_name' => 'Avatar', 'password' => 'test',
    ]);
    $service = app(MediaService::class);
    $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old.png'), 'avatars');
    $variant = $service->upload($user, Illuminate\Http\UploadedFile::fake()->image('old-mail.png'), 'mail_avatars');
    $before = Storage::disk('public')->allFiles();
    Event::listen(MediaHasBeenAddedEvent::class, function ($event) use ($variant): void {
        if (in_array($event->media->file_name, ['first.png', 'second.png'], true)) {
            $current = $variant->fresh();
            $current->file_name = 'mail-'.$event->media->file_name;
            $current->save();
        }
    });
    expect(fn () => $user->getConnection()->transaction(function () use ($service, $user): void {
        $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('first.png'), 'avatars');
        $service->replaceCollectionFile($user, Illuminate\Http\UploadedFile::fake()->image('second.png'), 'avatars');
        throw new RuntimeException('outer transaction failed');
    }))->toThrow(RuntimeException::class, 'outer transaction failed');
    expect($variant->fresh()->file_name)->toBe('old-mail.png')
        ->and(Storage::disk('public')->allFiles())->toBe($before);
});
