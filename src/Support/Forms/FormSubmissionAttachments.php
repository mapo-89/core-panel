<?php

declare(strict_types=1);

namespace CorePanel\Support\Forms;

use CorePanel\Models\Form;
use CorePanel\Models\FormSubmission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class FormSubmissionAttachments
{
    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function store(FormSubmission $submission, array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value instanceof UploadedFile) {
                $name = Str::uuid()->toString();
                $size = $value->getSize();
                $originalName = $value->getClientOriginalName();

                if (Storage::disk('local')->putFileAs($this->directory($submission), $value, $name) === false) {
                    throw new RuntimeException('Unable to store form attachment.');
                }

                $data[$key] = [
                    'attachment_id' => $name,
                    'name' => $originalName,
                    'size' => $size,
                ];
            } elseif (is_array($value)) {
                $data[$key] = $this->store($submission, $value);
            }
        }

        return $data;
    }

    public function remove(FormSubmission $submission): void
    {
        if (! Storage::disk('local')->deleteDirectory($this->directory($submission))) {
            throw new RuntimeException('Unable to remove incomplete form attachments.');
        }
    }

    public function removeForm(Form $form): void
    {
        if (! Storage::disk('local')->deleteDirectory('core-panel/form-submissions/'.$form->getKey())) {
            throw new RuntimeException('Unable to remove form attachments.');
        }
    }

    /** @return list<array{id:string,name:string}> */
    public function list(FormSubmission $submission): array
    {
        return $this->attachments((array) ($submission->getAttribute('data_json') ?? []));
    }

    public function download(FormSubmission $submission, string $id): StreamedResponse
    {
        foreach ($this->list($submission) as $attachment) {
            if ($attachment['id'] === $id) {
                $disk = Storage::disk('local');
                $path = $this->directory($submission).'/'.$id;
                abort_unless($disk->exists($path), 404);

                return $disk->download($path, $attachment['name'], ['Content-Type' => 'application/octet-stream']);
            }
        }

        abort(404);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array{id:string,name:string}>
     */
    private function attachments(array $data): array
    {
        $attachments = [];

        foreach ($data as $value) {
            if (! is_array($value)) {
                continue;
            }

            if (is_string($value['attachment_id'] ?? null) && Str::isUuid($value['attachment_id']) && is_string($value['name'] ?? null)) {
                $attachments[] = ['id' => $value['attachment_id'], 'name' => $value['name']];
            } else {
                array_push($attachments, ...$this->attachments($value));
            }
        }

        return $attachments;
    }

    private function directory(FormSubmission $submission): string
    {
        return 'core-panel/form-submissions/'.$submission->getAttribute('form_id').'/'.$submission->getKey();
    }
}
