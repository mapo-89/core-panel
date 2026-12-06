<?php

declare(strict_types=1);

namespace CorePanel\Domain\Form\Actions;

use CorePanel\Models\Form;
use CorePanel\Models\FormSubmission;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\FormBuilder\FormSubmissionValidator;
use CorePanel\Support\Forms\FormModelManager;
use CorePanel\Support\Forms\FormSubmissionAttachments;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

final readonly class StoreFormSubmissionAction
{
    public function __construct(
        private ActivityLogService $activityLog,
        private AuthFactory $auth,
        private FormModelManager $forms,
        private FormSubmissionValidator $validator,
        private FormSubmissionAttachments $attachments,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function execute(Form $form, array $payload, Request $request): FormSubmission
    {
        $schema = (array) ($form->getAttribute('schema_json') ?? []);

        $validated = Validator::make(
            $payload,
            $this->validator->rules($schema),
            $this->validator->messages($schema, app()->getLocale()),
        )->validate();

        $submission = $this->forms->newSubmission();
        $submission->forceFill([
            'id' => $submission->newUniqueId(),
            'form_id' => $form->getKey(),
            'submitted_by' => $this->auth->guard()->id(),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'locale' => app()->getLocale(),
        ]);
        try {
            $form->getConnection()->transaction(function () use ($form, $submission, $validated): void {
                $form->newQuery()->whereKey($form->getKey())->lockForUpdate()->firstOrFail();
                $submission->setAttribute('data_json', $this->attachments->store($submission, $validated));
                if (! $submission->saveOrFail()) {
                    throw new RuntimeException('Unable to save form submission.');
                }
            });
        } catch (Throwable $exception) {
            try {
                $this->attachments->remove($submission);
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }

            throw $exception;
        }

        $this->activityLog
            ->withCauser($this->auth->guard()->user())
            ->log($form, 'submitted', ['submission_id' => $submission->getKey()]);

        return $submission->refresh();
    }
}
