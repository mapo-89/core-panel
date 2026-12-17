<?php

declare(strict_types=1);

namespace CorePanel\Http\Controllers\Forms;

use CorePanel\Domain\Form\Actions\ExportFormSubmissionsAction;
use CorePanel\Domain\Form\Actions\PublishFormAction;
use CorePanel\Domain\Form\DTOs\FormData;
use CorePanel\Domain\Form\DTOs\FormSubmissionData;
use CorePanel\Support\Forms\FormModelManager;
use CorePanel\Support\Forms\FormSubmissionAttachments;
use CorePanel\Support\Query\AllowedQuery;
use CorePanel\Support\Query\QueryBuilderAdapter;
use CorePanel\Support\TableBuilder;
use CorePanel\Support\TableBuilder\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class FormSubmissionController extends Controller
{
    public function __construct(
        private readonly ExportFormSubmissionsAction $exportSubmissions,
        private readonly FormModelManager $forms,
        private readonly PublishFormAction $publishForm,
        private readonly QueryBuilderAdapter $queries,
        private readonly FormSubmissionAttachments $attachments,
    ) {}

    public function index(Request $request, string $form): Response
    {
        $record = $this->forms->findFormOrFail($form);
        Gate::authorize('view', $record);

        $submissions = $this->queries
            ->allowed(AllowedQuery::make()
                ->filters(['locale', 'submitted_by'])
                ->sorts(['created_at', 'locale', 'id'])
                ->defaultSort(['-created_at', '-id'])
                ->perPage(10, 100))
            ->paginate($this->forms->submissionsQuery($record)->reorder(), $request, allowAll: true);

        return Inertia::render('Forms/Submissions', [
            'canExport' => Gate::allows('exportSubmissions', $record),
            'form' => FormData::fromModel($record)->toArray(),
            'submissions' => collect($submissions->items())
                ->map(fn ($submission): array => [
                    ...FormSubmissionData::fromModel($submission)->toArray(),
                    'attachments' => $this->attachments->list($submission),
                ])
                ->values()
                ->all(),
            'pagination' => [
                'currentPage' => $submissions->currentPage(),
                'perPage' => $submissions->perPage(),
                ...PageSize::state($request->query('per_page'), $submissions->total()),
                'total' => $submissions->total(),
            ],
            'table' => (new TableBuilder)
                ->column('id', __('core-panel::forms.columns.id'))
                ->column('locale', __('core-panel::forms.columns.locale'))
                ->column('submittedAt', __('core-panel::forms.columns.submitted_at'), true)
                ->toArray(),
        ]);
    }

    public function export(string $form): StreamedResponse
    {
        $record = $this->forms->findFormOrFail($form);
        Gate::authorize('view', $record);
        Gate::authorize('exportSubmissions', $record);

        return response()->streamDownload(function () use ($record): void {
            $export = $this->exportSubmissions->stream($record);
            $handle = fopen('php://output', 'wb');

            if (! is_resource($handle)) {
                return;
            }

            fputcsv($handle, $export['headers'], escape: '');

            foreach ($export['rows'] as $row) {
                fputcsv($handle, $row, escape: '');
            }

            fclose($handle);
        }, $record->getAttribute('slug').'-submissions.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function attachment(string $form, string $submission, string $attachment): StreamedResponse
    {
        $record = $this->forms->findFormOrFail($form);
        Gate::authorize('view', $record);

        $submissionRecord = $this->forms->submissionsQuery($record)->findOrFail($submission);

        return $this->attachments->download($submissionRecord, $attachment);
    }

    public function publish(string $form): RedirectResponse
    {
        $record = $this->forms->findFormOrFail($form);
        Gate::authorize('update', $record);

        $this->publishForm->execute($record);

        return redirect()
            ->route('core-panel.forms.edit', $record->getKey())
            ->with('status', __('core-panel::forms.published'));
    }
}
