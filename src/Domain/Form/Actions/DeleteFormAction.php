<?php

declare(strict_types=1);

namespace CorePanel\Domain\Form\Actions;

use CorePanel\Models\Form;
use CorePanel\Support\Forms\FormModelManager;
use CorePanel\Support\Forms\FormSubmissionAttachments;
use RuntimeException;

final readonly class DeleteFormAction
{
    public function __construct(private FormModelManager $forms, private FormSubmissionAttachments $attachments) {}

    public function execute(Form $form): void
    {
        $form->getConnection()->transaction(function () use ($form): void {
            $locked = $form->newQuery()->whereKey($form->getKey())->lockForUpdate()->firstOrFail();
            $this->forms->submissionsQuery($locked)->reorder()->delete();
            $this->forms->versionsQuery($locked)->reorder()->delete();

            if (! $locked->delete()) {
                throw new RuntimeException('Unable to delete form.');
            }

            $this->attachments->removeForm($locked);
        });
    }
}
