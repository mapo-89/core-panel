<?php

declare(strict_types=1);

namespace CorePanel\Domain\Form\Actions;

use Carbon\CarbonInterface;
use CorePanel\Models\Form;
use CorePanel\Models\FormSubmission;
use CorePanel\Support\Forms\FormModelManager;
use Illuminate\Support\LazyCollection;

final readonly class ExportFormSubmissionsAction
{
    public function __construct(private FormModelManager $forms) {}

    /**
     * @return array{headers:list<string>,rows:list<array<int, string>>}
     */
    public function execute(Form $form): array
    {
        $export = $this->stream($form);

        return ['headers' => $export['headers'], 'rows' => $export['rows']->values()->all()];
    }

    /** @return array{headers:list<string>,rows:LazyCollection<int, non-empty-list<string>>} */
    public function stream(Form $form): array
    {
        $query = $this->forms->submissionsQuery($form)->reorder();
        $lastId = (clone $query)->orderByDesc('id')->value('id');
        $query->where('id', '<=', $lastId ?? '00000000-0000-0000-0000-000000000000');
        $submissions = $query->lazyByIdDesc(500);
        $dataKeySet = [];

        foreach ($submissions as $submission) {
            foreach (array_keys((array) ($submission->getAttribute('data_json') ?? [])) as $key) {
                $dataKeySet[(string) $key] = true;
            }
        }

        $dataKeys = array_map('strval', array_keys($dataKeySet));

        $headers = [
            'id',
            'form_id',
            'submitted_by',
            'locale',
            'ip_address',
            'user_agent',
            'created_at',
            ...$dataKeys,
        ];

        $rows = $submissions
            ->map(static function (FormSubmission $submission) use ($dataKeys): array {
                $data = (array) ($submission->getAttribute('data_json') ?? []);
                $createdAt = $submission->getAttribute('created_at');

                return [
                    (string) $submission->getKey(),
                    (string) $submission->getAttribute('form_id'),
                    (string) ($submission->getAttribute('submitted_by') ?? ''),
                    (string) ($submission->getAttribute('locale') ?? ''),
                    (string) ($submission->getAttribute('ip_address') ?? ''),
                    (string) ($submission->getAttribute('user_agent') ?? ''),
                    $createdAt instanceof CarbonInterface ? $createdAt->toIso8601String() : '',
                    ...array_map(
                        static fn (string $key): string => is_scalar($data[$key] ?? null)
                            ? (string) ($data[$key] ?? '')
                            : (json_encode($data[$key] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
                        $dataKeys
                    ),
                ];
            });

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }
}
