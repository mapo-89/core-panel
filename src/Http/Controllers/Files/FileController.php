<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers\Files;

use CorePanel\Domain\File\Actions\ListFilesAction;
use CorePanel\Domain\File\DTOs\FileData;
use CorePanel\Models\ManagedFile;
use CorePanel\Support\Media\MediaService;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanel\Support\TableBuilder\PageSize;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class FileController extends Controller
{
    public function __construct(
        private readonly ListFilesAction $listFiles,
        private readonly MediaService $media,
        private readonly SettingsRepository $settings,
    ) {}

    public function index(Request $request): Response
    {
        $canBrowse = Gate::allows('viewAny', ManagedFile::class);
        $canUpload = Gate::allows('upload', ManagedFile::class);
        abort_unless($canBrowse || $canUpload, 403);
        $files = $canBrowse ? $this->listFiles->execute($request) : new LengthAwarePaginator([], 0, 10, 1);
        $filePayload = $files->toArray();
        $filePayload += PageSize::state($request->query('per_page'), $files->total());
        $filePayload['data'] = $files->getCollection()
            ->map(fn (ManagedFile $file): array => $this->fileData($request, $file))
            ->all();

        return Inertia::render('Files/Index', [
            'canBrowse' => $canBrowse,
            'canUpload' => $canUpload,
            'collections' => $this->collections(),
            'filters' => [
                'collection' => (string) $request->query('filter.collection', ''),
                'search' => (string) $request->query('search', ''),
                'view' => (string) $request->query('view', 'grid'),
            ],
            'files' => $filePayload,
            'limits' => [
                'allowedMimeTypes' => array_values((array) $this->settings->get('files', 'allowed_mime_types', config('core-panel.files.allowed_mime_types', []))),
                'maxUploadSize' => (int) $this->settings->get('files', 'max_upload_size', config('core-panel.files.max_upload_size', 10240)),
            ],
            'summary' => [
                'totalSize' => $canBrowse ? $this->listFiles->totalSize($request) : 0,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fileData(Request $request, ManagedFile $file): array
    {
        $payload = FileData::fromModel($file, $this->media)->toArray();

        if (($payload['disk'] ?? null) !== 'local') {
            return $payload;
        }

        $previewUrl = route($this->routeName($request, 'preview'), ['file' => $file->getKey()]);
        $downloadUrl = route($this->routeName($request, 'download'), ['file' => $file->getKey()]);

        $payload['previewUrl'] = $previewUrl;
        $payload['downloadUrl'] = $downloadUrl;
        $payload['url'] = $this->isPreviewableMimeType($payload['mimeType'] ?? null)
            ? $previewUrl
            : $downloadUrl;

        return $payload;
    }

    private function isPreviewableMimeType(mixed $mimeType): bool
    {
        if (! is_string($mimeType) || $mimeType === '') {
            return false;
        }

        return str_starts_with($mimeType, 'image/') || $mimeType === 'application/pdf';
    }

    private function routeName(Request $request, string $action): string
    {
        $currentRouteName = (string) $request->route()?->getName();

        if (str_ends_with($currentRouteName, '.index')) {
            return substr($currentRouteName, 0, -strlen('.index')).'.'.$action;
        }

        return 'core-panel.files.'.$action;
    }

    /**
     * @return list<string>
     */
    private function collections(): array
    {
        return ['files', 'documents', 'images'];
    }
}
