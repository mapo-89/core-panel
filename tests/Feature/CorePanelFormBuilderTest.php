<?php

declare(strict_types=1);

use CorePanel\Domain\Form\Actions\DeleteFormAction;
use CorePanel\Domain\Form\Actions\ExportFormSubmissionsAction;
use CorePanel\Domain\Form\Actions\StoreFormSubmissionAction;
use CorePanel\Http\Middleware\CheckPermission;
use CorePanel\Http\Middleware\EnsureCorePanelEmailIsVerified;
use CorePanel\Models\FormSubmission;
use CorePanel\Support\FormBuilder\Fields\EmailInput;
use CorePanel\Support\FormBuilder\Fields\Repeater;
use CorePanel\Support\FormBuilder\Fields\Select;
use CorePanel\Support\FormBuilder\Fields\TextInput;
use CorePanel\Support\FormBuilder\Form;
use CorePanel\Support\FormBuilder\FormSubmissionValidator;
use CorePanel\Support\Forms\FormSubmissionAttachments;
use CorePanel\Tests\FakeUser;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\LazyCollection;

it('serializes a form schema to json-ready arrays', function (): void {
    $form = Form::make('user-form')->schema([
        TextInput::make('name')->label('Name')->required(),
        EmailInput::make('email')->label('E-Mail')->required(),
        Select::make('role')->options([
            'admin' => 'Admin',
            'editor' => 'Editor',
        ]),
    ]);

    $payload = $form->toArray();

    expect($payload['name'])->toBe('user-form')
        ->and($payload['schema'][0])->toMatchArray([
            'label' => 'Name',
            'name' => 'name',
            'required' => true,
            'rules' => ['string', 'required'],
            'type' => 'text',
        ])
        ->and($payload['schema'][1])->toMatchArray([
            'label' => 'E-Mail',
            'name' => 'email',
            'required' => true,
            'rules' => ['email', 'required'],
            'type' => 'email',
        ])
        ->and($payload['schema'][2])->toMatchArray([
            'name' => 'role',
            'options' => [
                'admin' => 'Admin',
                'editor' => 'Editor',
            ],
            'rules' => [],
            'type' => 'select',
        ])
        ->and($payload)->toHaveKey('validation.rules');
});

it('derives validation rules from required fields', function (): void {
    $form = Form::make('user-form')->schema([
        TextInput::make('name')->required()->rules(['min:3']),
    ]);

    expect($form->rules())->toBe([
        'name' => ['string', 'min:3', 'required'],
    ]);
});

it('keeps translation metadata on fields', function (): void {
    $form = Form::make('translated-form')->schema([
        TextInput::make('name')
            ->labelTranslations([
                'de' => 'Name',
                'en' => 'Name',
            ])
            ->placeholderTranslations([
                'de' => 'Vollständiger Name',
                'en' => 'Full name',
            ])
            ->helpTranslations([
                'de' => 'Bitte vollständig ausfüllen.',
                'en' => 'Please enter the full name.',
            ])
            ->validationMessageTranslations([
                'required' => [
                    'de' => 'Name ist erforderlich.',
                    'en' => 'Name is required.',
                ],
            ])
            ->required(),
    ]);

    $field = $form->toArray()['schema'][0];

    expect($field['labelTranslations'])->toBe([
        'de' => 'Name',
        'en' => 'Name',
    ])->and($field['placeholderTranslations'])->toBe([
        'de' => 'Vollständiger Name',
        'en' => 'Full name',
    ])->and($field['helpTranslations'])->toBe([
        'de' => 'Bitte vollständig ausfüllen.',
        'en' => 'Please enter the full name.',
    ])->and($form->messages('de'))->toBe([
        'name.required' => 'Name ist erforderlich.',
    ]);
});

it('serializes field options and option translations', function (): void {
    $form = Form::make('role-form')->schema([
        Select::make('role')
            ->options([
                'admin' => 'Admin',
                'editor' => 'Editor',
            ])
            ->optionTranslations([
                'admin' => [
                    'de' => 'Administrator',
                    'en' => 'Administrator',
                ],
                'editor' => [
                    'de' => 'Redaktion',
                    'en' => 'Editor',
                ],
            ]),
    ]);

    expect($form->toArray()['schema'][0])->toMatchArray([
        'name' => 'role',
        'options' => [
            'admin' => 'Admin',
            'editor' => 'Editor',
        ],
        'optionTranslations' => [
            'admin' => [
                'de' => 'Administrator',
                'en' => 'Administrator',
            ],
            'editor' => [
                'de' => 'Redaktion',
                'en' => 'Editor',
            ],
        ],
    ]);
});

it('builds nested repeater validation rules and schema', function (): void {
    $form = Form::make('addresses')->schema([
        Repeater::make('addresses')->schema([
            TextInput::make('street')->required(),
            TextInput::make('city')->required(),
        ]),
    ]);

    $payload = $form->toArray();

    expect($form->rules())->toBe([
        'addresses' => ['array'],
        'addresses.*.street' => ['string', 'required'],
        'addresses.*.city' => ['string', 'required'],
    ])->and($payload['schema'][0])->toMatchArray([
        'name' => 'addresses',
        'rules' => ['array'],
        'type' => 'repeater',
    ])
        ->and($payload['schema'][0]['schema'][0])->toMatchArray([
            'name' => 'street',
            'required' => true,
            'rules' => ['string', 'required'],
            'type' => 'text',
        ])
        ->and($payload['schema'][0]['schema'][1])->toMatchArray([
            'name' => 'city',
            'required' => true,
            'rules' => ['string', 'required'],
            'type' => 'text',
        ]);
});

it('stores validated form attachments from multipart requests', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    $this->migrateScaffoldDatabase();
    Storage::fake('local');
    $form = CorePanel\Models\Form::query()->create([
        'name' => 'Registration',
        'slug' => 'registration',
        'status' => CorePanel\Models\Form::STATUS_PUBLISHED,
        'schema_json' => [
            ['name' => 'name', 'type' => 'text', 'required' => true],
            ['name' => 'document', 'type' => 'file', 'required' => true],
            ['name' => 'documents', 'type' => 'file', 'meta' => ['multiple' => true]],
            ['name' => 'preferences', 'type' => 'group', 'schema' => [
                ['name' => 'contact', 'type' => 'text'],
            ]],
        ],
    ]);

    $this->post(route('core-panel.forms.public.store', $form->slug), [
        'data' => [
            'name' => 'Alice',
            'document' => UploadedFile::fake()->createWithContent('description.txt', 'First document'),
            'documents' => [UploadedFile::fake()->createWithContent('notes.txt', 'Second document')],
            'preferences' => ['contact' => 'Email'],
        ],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $submission = FormSubmission::query()->sole();
    $data = $submission->data_json;
    expect($data['name'])->toBe('Alice')
        ->and($data['document']['name'])->toBe('description.txt')
        ->and($data['documents'][0]['name'])->toBe('notes.txt')
        ->and($data['preferences'])->toBe(['contact' => 'Email']);

    $path = 'core-panel/form-submissions/'.$form->getKey().'/'.$submission->getKey().'/';
    expect(Storage::disk('local')->get($path.$data['document']['attachment_id']))->toBe('First document')
        ->and(Storage::disk('local')->get($path.$data['documents'][0]['attachment_id']))->toBe('Second document');

    $download = app(FormSubmissionAttachments::class)->download($submission, $data['document']['attachment_id']);
    expect($download->headers->get('Content-Disposition'))->toContain('description.txt');
});

it('validates multiple select options and each uploaded file', function (): void {
    $validator = app(FormSubmissionValidator::class);
    $schema = [
        ['name' => 'choices', 'type' => 'multi-select', 'options' => ['red' => 'Red', 'blue' => 'Blue']],
        ['name' => 'files', 'type' => 'file', 'meta' => ['multiple' => true], 'rules' => ['max:2']],
        ['name' => 'note', 'type' => 'text'],
    ];

    $valid = Validator::make([
        'choices' => ['red'],
        'files' => [UploadedFile::fake()->create('notes.txt', 1)],
        'note' => null,
    ], $validator->rules($schema));

    $invalid = Validator::make([
        'choices' => ['green'],
        'files' => [UploadedFile::fake()->create('notes.txt', 3)],
    ], $validator->rules($schema));

    expect($valid->passes())->toBeTrue()
        ->and($invalid->errors()->keys())->toContain('choices.0', 'files.0');
});

it('pages submissions and streams csv rows containing fields from different schema versions', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    $this->migrateScaffoldDatabase();
    $form = CorePanel\Models\Form::query()->create([
        'name' => 'Feedback', 'slug' => 'feedback', 'status' => 'published', 'schema_json' => [],
    ]);
    foreach (range(1, 12) as $index) {
        FormSubmission::query()->create([
            'form_id' => $form->getKey(),
            'data_json' => $index === 1 ? ['previous' => 'Old'] : ['current' => 'New'],
            'locale' => 'en',
        ]);
    }

    $user = FakeUser::query()->create([
        'email' => 'forms-reviewer@example.test',
        'email_verified_at' => now(),
        'first_name' => 'Form', 'last_name' => 'Reviewer',
        'password' => Hash::make('secret-password'),
    ]);
    Gate::before(static fn (): bool => true);
    $this->withoutMiddleware([CheckPermission::class, EnsureCorePanelEmailIsVerified::class]);
    $this->actingAs($user)->get(route('core-panel.forms.submissions.index', ['form' => $form->getKey(), 'page' => 2]), [
        'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest',
    ])->assertOk()
        ->assertJsonPath('props.pagination.currentPage', 2)
        ->assertJsonPath('props.pagination.total', 12)
        ->assertJsonCount(2, 'props.submissions');

    $this->actingAs($user)->get(route('core-panel.forms.submissions.index', ['form' => $form->getKey(), 'page' => 2, 'per_page' => 'all']), [
        'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest',
    ])->assertOk()
        ->assertJsonPath('props.pagination.currentPage', 1)
        ->assertJsonPath('props.pagination.showAll', true)
        ->assertJsonPath('props.pagination.perPage', 12)
        ->assertJsonCount(12, 'props.submissions');

    $export = app(ExportFormSubmissionsAction::class)->stream($form);
    expect($export['headers'])->toContain('previous', 'current')
        ->and($export['rows'])->toBeInstanceOf(LazyCollection::class)
        ->and($export['rows']->count())->toBe(12);
});

it('removes stored attachments when saving a submission is interrupted', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    $this->migrateScaffoldDatabase();
    Storage::fake('local');
    $form = CorePanel\Models\Form::query()->create([
        'name' => 'Upload', 'slug' => 'upload', 'status' => 'published',
        'schema_json' => [['name' => 'document', 'type' => 'file', 'required' => true]],
    ]);
    FormSubmission::creating(static fn (): bool => false);

    expect(fn () => app(StoreFormSubmissionAction::class)->execute(
        $form,
        ['document' => UploadedFile::fake()->createWithContent('document.txt', 'Example content')],
        Request::create('/forms/upload', 'POST'),
    ))->toThrow(RuntimeException::class, 'Unable to save form submission.');

    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and(FormSubmission::query()->count())->toBe(0);
});

it('keeps conditional required rules on the multiple file field itself', function (): void {
    $schema = [
        ['name' => 'choice', 'type' => 'select', 'options' => ['yes' => 'Yes', 'no' => 'No']],
        ['name' => 'documents', 'type' => 'file', 'meta' => ['multiple' => true], 'rules' => ['required_if:choice,yes', 'max:2']],
    ];
    $rules = app(FormSubmissionValidator::class)->rules($schema);

    expect(Validator::make(['choice' => 'yes'], $rules)->fails())->toBeTrue()
        ->and(Validator::make(['choice' => 'yes', 'documents' => []], $rules)->fails())->toBeTrue()
        ->and(Validator::make(['choice' => 'no'], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['choice' => 'yes', 'documents' => [UploadedFile::fake()->create('report.txt', 1)]], $rules)->passes())->toBeTrue();
});

it('deletes form submissions and their private files without touching other forms', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    $this->migrateScaffoldDatabase();
    Storage::fake('local');
    $forms = [];
    foreach (['first', 'second'] as $slug) {
        $form = CorePanel\Models\Form::query()->create([
            'name' => $slug, 'slug' => $slug, 'status' => 'published',
            'schema_json' => [['name' => 'document', 'type' => 'file']],
        ]);
        app(StoreFormSubmissionAction::class)->execute($form, [
            'document' => UploadedFile::fake()->createWithContent('report.txt', 'Example content'),
        ], Request::create('/forms/'.$slug, 'POST'));
        $forms[] = $form;
    }

    app(DeleteFormAction::class)->execute($forms[0]);

    expect($forms[0]->fresh())->toBeNull()
        ->and(FormSubmission::query()->where('form_id', $forms[0]->getKey())->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('core-panel/form-submissions/'.$forms[0]->getKey()))->toBe([])
        ->and(FormSubmission::query()->where('form_id', $forms[1]->getKey())->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles('core-panel/form-submissions/'.$forms[1]->getKey()))->toHaveCount(1);
});
