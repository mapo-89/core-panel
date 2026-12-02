<?php

declare(strict_types=1);

use CorePanel\Http\Middleware\ApplyCorePanelRuntimeSettings;
use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use CorePanel\Models\Setting;
use CorePanel\Support\Mail\MailServerSettings;
use CorePanel\Support\Mail\RuntimeMailSettings;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Notifications\OperationalMailNotification;
use CorePanel\Tests\FakeUser;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    $this->migrateScaffoldDatabase();
    Queue::fake();
    config(['mail.default' => 'array', 'mail.from' => ['address' => 'environment@example.test', 'name' => 'Environment']]);
});

function mailServerTestValues(array $overrides = []): array
{
    return $overrides + ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'starttls',
        'username' => 'smtp-user', 'password' => 'synthetic-smtp-secret', 'clear_password' => false,
        'from_address' => 'portal@example.test', 'from_name' => 'Portal'];
}

function mailServerTestAdmin(): FakeUser
{
    return FakeUser::query()->create(['email' => 'mail-server-admin@example.test', 'first_name' => 'Mail', 'last_name' => 'Admin', 'password' => 'secret']);
}

it('saves server configuration and encrypts and redacts passwords', function (): void {
    Gate::before(fn () => true);
    $this->actingAs(mailServerTestAdmin())->put(route('core-panel.settings.mail-server.update'), mailServerTestValues())
        ->assertRedirect(route('core-panel.settings.index', ['tab' => 'mail']));
    $settings = app(MailServerSettings::class);
    expect($settings->smtp()['password'])->toBe('synthetic-smtp-secret')
        ->and($settings->payload())->not->toHaveKeys(['password', 'enabled'])
        ->and($settings->payload()['configured'])->toBeTrue()
        ->and($settings->payload()['has_password'])->toBeTrue();
    expect(Setting::where('group', 'mail_server')->where('key', 'password')->first()->getRawOriginal('value_json'))->not->toContain('synthetic-smtp-secret');
    $this->get(route('core-panel.settings.index', ['tab' => 'mail']), ['X-Inertia' => 'true'])->assertOk()->assertDontSee('synthetic-smtp-secret');
    $settings->save(mailServerTestValues(['password' => '']));
    expect($settings->smtp()['password'])->toBe('synthetic-smtp-secret');
    config(['mail.mailers.smtp.password' => 'environment-secret']);
    $settings->save(mailServerTestValues(['password' => '', 'clear_password' => true]));
    expect($settings->smtp()['password'])->toBe('')->and($settings->payload()['has_password'])->toBeFalse();
});

it('requires administrative permission for saving and testing SMTP', function (): void {
    Gate::before(fn () => false);
    $this->actingAs(mailServerTestAdmin())->put(route('core-panel.settings.mail-server.update'), mailServerTestValues())->assertForbidden();
    $this->post(route('core-panel.settings.mail-server.test'), ['recipient' => 'admin@example.test'])->assertForbidden();
    Queue::assertNothingPushed();
});

it('validates server fields without flashing the SMTP password', function (): void {
    Gate::before(fn () => true);
    $this->actingAs(mailServerTestAdmin())->from(route('core-panel.settings.index'))
        ->put(route('core-panel.settings.mail-server.update'), mailServerTestValues([
            'host' => 'smtp://user:password@example.test', 'port' => 70000, 'from_address' => 'invalid', 'encryption' => 'invalid',
        ]))->assertSessionHasErrors(['host', 'port', 'from_address', 'encryption'])->assertSessionMissing('_old_input.password');
});

it('maps encryption modes to secure Symfony SMTP options', function (): void {
    foreach (['starttls', 'tls', 'none'] as $encryption) {
        app(MailServerSettings::class)->save(mailServerTestValues(['encryption' => $encryption]));
        $smtp = app(MailServerSettings::class)->smtp();
        expect($smtp['scheme'])->toBe($encryption === 'tls' ? 'smtps' : 'smtp')
            ->and($smtp['require_tls'])->toBe($encryption === 'starttls')
            ->and($smtp['auto_tls'])->toBe($encryption !== 'none');
    }
});

it('rebuilds cached mailers and restores environment settings after each use', function (): void {
    $settings = app(MailServerSettings::class);
    $runtime = app(RuntimeMailSettings::class);
    $manager = app('mail.manager');
    $original = $manager->mailer();
    $baseline = config('mail');
    $settings->save(mailServerTestValues());
    $runtime->run(function () use ($manager): void {
        expect(config('mail.default'))->toBe('core-panel-smtp')
            ->and(config('mail.from.address'))->toBe('portal@example.test');
        $transport = $manager->mailer()->getSymfonyTransport();
        expect($transport->getUsername())->toBe('smtp-user')
            ->and($transport->getStream()->getHost())->toBe('smtp.example.test');
    });
    expect(config('mail'))->toBe($baseline)->and($manager->mailer())->not->toBe($original);
    $settings->save(mailServerTestValues(['host' => 'new.example.test']));
    $runtime->run(fn () => expect($manager->mailer()->getSymfonyTransport()->getStream()->getHost())->toBe('new.example.test'));
    expect(config('mail'))->toBe($baseline);
});

it('restores SMTP settings after exceptions and supports nested contexts', function (): void {
    app(MailServerSettings::class)->save(mailServerTestValues());
    $runtime = app(RuntimeMailSettings::class);
    $baseline = config('mail');
    expect(fn () => $runtime->run(fn () => throw new RuntimeException('failed')))->toThrow(RuntimeException::class, 'failed');
    expect(config('mail'))->toBe($baseline);
    $runtime->run(function () use ($runtime): void {
        $runtime->run(fn () => expect(config('mail.default'))->toBe('core-panel-smtp'));
        expect(config('mail.default'))->toBe('core-panel-smtp');
    });
    expect(config('mail'))->toBe($baseline);
});

it('applies SMTP during HTTP requests and restores the previous configuration', function (): void {
    app(MailServerSettings::class)->save(mailServerTestValues());
    Route::get('/test-mail-runtime', fn () => ['mailer' => config('mail.default'), 'sender' => config('mail.from.address')])
        ->middleware(ApplyCorePanelRuntimeSettings::class);
    $this->getJson('/test-mail-runtime')->assertOk()->assertJson(['mailer' => 'core-panel-smtp', 'sender' => 'portal@example.test']);
    expect(config('mail.default'))->toBe('array');
});

it('applies fresh SMTP settings for queue jobs and cleans up success and failure', function (): void {
    $settings = app(MailServerSettings::class);
    $settings->save(mailServerTestValues());
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn([]);
    Event::dispatch(new JobProcessing('sync', $job));
    expect(config('mail.mailers.core-panel-smtp.host'))->toBe('smtp.example.test');
    Event::dispatch(new JobProcessed('sync', $job));
    expect(config('mail.default'))->toBe('array');
    $settings->save(mailServerTestValues(['host' => 'changed.example.test']));
    Event::dispatch(new JobProcessing('sync', $job));
    expect(config('mail.mailers.core-panel-smtp.host'))->toBe('changed.example.test');
    Event::dispatch(new JobExceptionOccurred('sync', $job, new RuntimeException('failed')));
    expect(config('mail.default'))->toBe('array');
    // A previously stored activation flag must no longer disable saved SMTP settings.
    Setting::updateOrCreate(['group' => 'mail_server', 'key' => 'enabled'], ['value_json' => false, 'type' => 'boolean']);
    Event::dispatch(new JobProcessing('sync', $job));
    expect(config('mail.default'))->toBe('core-panel-smtp');
    Event::dispatch(new JobProcessed('sync', $job));
});

it('queues a server test independently of operational email notifications', function (): void {
    Gate::before(fn () => true);
    app(MailServerSettings::class)->save(mailServerTestValues());
    Notification::fake();
    $this->actingAs(mailServerTestAdmin())->from(route('core-panel.settings.index', ['tab' => 'mail']))
        ->post(route('core-panel.settings.mail-server.test'), ['recipient' => 'recipient@example.test'])->assertRedirect();
    Queue::assertPushed(SendOperationalNotification::class, 1);
    $delivery = NotificationDelivery::first();
    (new SendOperationalNotification($delivery->id))->handle(app(NotificationSettings::class));
    Notification::assertSentOnDemand(OperationalMailNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === ['recipient@example.test']);
    expect($delivery->fresh()->status)->toBe('sent')->and(config('mail.default'))->toBe('array');
});

it('rejects invalid test addresses and unconfigured server tests', function (): void {
    Gate::before(fn () => true);
    $this->actingAs(mailServerTestAdmin())->postJson(route('core-panel.settings.mail-server.test'), ['recipient' => 'invalid'])->assertUnprocessable();
    $this->postJson(route('core-panel.settings.mail-server.test'), ['recipient' => 'recipient@example.test'])->assertUnprocessable();
    Queue::assertNothingPushed();
});

it('renders and sends the test email with the configured sender without contacting a server', function (): void {
    Gate::before(fn () => true);
    app(MailServerSettings::class)->save(mailServerTestValues());
    $transport = new ArrayTransport;
    app('mail.manager')->extend('smtp', fn () => $transport);
    $this->actingAs(mailServerTestAdmin())->from(route('core-panel.settings.index', ['tab' => 'mail']))
        ->post(route('core-panel.settings.mail-server.test'), ['recipient' => 'recipient@example.test'])->assertRedirect();
    $delivery = NotificationDelivery::first();
    (new SendOperationalNotification($delivery->id))->handle(app(NotificationSettings::class));
    expect($delivery->fresh()->status)->toBe('sent')->and($transport->messages())->toHaveCount(1);
    $email = $transport->messages()->first()->getOriginalMessage();
    expect($email->getFrom()[0]->getAddress())->toBe('portal@example.test')
        ->and($email->getFrom()[0]->getName())->toBe('Portal')
        ->and($email->getTo()[0]->getAddress())->toBe('recipient@example.test')
        ->and($email->getHtmlBody())->toContain('SMTP');
});

it('requires complete SMTP settings without an activation switch', function (): void {
    Gate::before(fn () => true);
    $this->actingAs(mailServerTestAdmin())
        ->putJson(route('core-panel.settings.mail-server.update'), mailServerTestValues([
            'host' => '', 'port' => null, 'from_address' => '',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['host', 'port', 'from_address']);
    expect(app(MailServerSettings::class)->smtp())->toBeNull();
});

it('accepts prefilled SMTP settings without an activation switch before queuing a test', function (): void {
    Gate::before(fn () => true);
    config([
        'mail.mailers.smtp.host' => 'smtp.environment.example.test',
        'mail.mailers.smtp.port' => 587,
        'mail.from.address' => 'environment@example.test',
    ]);
    $settings = app(MailServerSettings::class);
    expect($settings->payload()['configured'])->toBeFalse();
    $this->actingAs(mailServerTestAdmin())
        ->put(route('core-panel.settings.mail-server.update'), $settings->payload())
        ->assertSessionHasNoErrors()->assertRedirect();
    expect($settings->payload()['configured'])->toBeTrue();
    $this->post(route('core-panel.settings.mail-server.test'), ['recipient' => 'recipient@example.test'])
        ->assertSessionHasNoErrors()->assertRedirect();
    Queue::assertPushed(SendOperationalNotification::class, 1);
});
