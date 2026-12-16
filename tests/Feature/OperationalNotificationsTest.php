<?php

declare(strict_types=1);

use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use CorePanel\Models\Setting;
use CorePanel\Support\Inertia\CorePanelSharedProps;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Notifications\OperationalMailNotification;
use CorePanel\Support\Notifications\OperationsNotifier;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanel\Tests\FakeUser;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    $this->migrateScaffoldDatabase();
    Queue::fake();
    Notification::fake();
    Http::preventStrayRequests();
});

function operationalNotificationValues(array $overrides = []): array
{
    return $overrides + ['gotify_enabled' => true, 'gotify_url' => 'https://gotify.example.test',
        'gotify_token' => 'synthetic-gotify-secret', 'clear_gotify_token' => false,
        'mail_enabled' => true, 'mail_recipients' => ['admin@example.test']];
}

it('stores tokens encrypted and never exposes them in settings props or public settings', function (): void {
    Gate::before(fn () => true);
    $user = FakeUser::query()->create(['email' => 'notifications@example.test', 'first_name' => 'Admin', 'last_name' => 'Test', 'password' => 'secret']);
    $this->actingAs($user)->put(route('core-panel.settings.notifications.update'), operationalNotificationValues())
        ->assertRedirect(route('core-panel.settings.index', ['tab' => 'notifications']));
    $settings = app(NotificationSettings::class);
    expect($settings->token())->toBe('synthetic-gotify-secret')
        ->and($settings->payload())->not->toHaveKey('gotify_token')
        ->and($settings->payload()['has_gotify_token'])->toBeTrue();
    $raw = Setting::query()->where('group', 'notifications')->where('key', 'gotify_token')->first()->getRawOriginal('value_json');
    expect($raw)->not->toContain('synthetic-gotify-secret');
    $this->get(route('core-panel.settings.index', ['tab' => 'notifications']), ['X-Inertia' => 'true'])->assertOk()->assertDontSee('synthetic-gotify-secret');
    expect(app(SettingsRepository::class)->public())->not->toHaveKey('notifications');
    $settings->save(operationalNotificationValues(['gotify_token' => '']));
    expect($settings->token())->toBe('synthetic-gotify-secret');
    $settings->save(operationalNotificationValues(['gotify_enabled' => false, 'clear_gotify_token' => true]));
    expect($settings->token())->toBe('');
});

it('requires settings update permission for writes and test messages', function (): void {
    Gate::before(fn () => false);
    $user = FakeUser::query()->create(['email' => 'denied-notifications@example.test', 'first_name' => 'User', 'last_name' => 'Test', 'password' => 'secret']);
    $this->actingAs($user)->put(route('core-panel.settings.notifications.update'), operationalNotificationValues())->assertForbidden();
    $this->post(route('core-panel.settings.notifications.test', 'gotify'))->assertForbidden();
    Queue::assertNothingPushed();
});

it('validates enabled channels and blocks credentials in server URLs', function (): void {
    Gate::before(fn () => true);
    $user = FakeUser::query()->create(['email' => 'validation-notifications@example.test', 'first_name' => 'Admin', 'last_name' => 'Test', 'password' => 'secret']);
    $this->actingAs($user)->putJson(route('core-panel.settings.notifications.update'), operationalNotificationValues([
        'gotify_token' => '', 'gotify_url' => 'https://user:secret@example.test', 'mail_recipients' => ['invalid'],
    ]))->assertUnprocessable()->assertJsonValidationErrors(['gotify_url', 'gotify_token', 'mail_recipients.0']);
});

it('queues one independent delivery per channel and incident without persisting secrets in plaintext', function (): void {
    app(NotificationSettings::class)->save(operationalNotificationValues());
    $notifier = app(OperationsNotifier::class);
    expect($notifier->send('installation:17:batch:123', 'Update failed', 'Multiscrape failed.', url: 'https://portal.example.test/installations/17'))->toBe(2)
        ->and($notifier->send('installation:17:batch:123', 'Update failed', 'Same incident'))->toBe(0);
    Queue::assertPushed(SendOperationalNotification::class, 2);
    expect(NotificationDelivery::count())->toBe(2)
        ->and(NotificationDelivery::first()->getRawOriginal('payload'))->not->toContain('Multiscrape failed.');
    expect($notifier->send('installation:17:batch:456', 'New failure', 'New incident'))->toBe(2);
});

it('does not send a rolled back incident', function (): void {
    app(NotificationSettings::class)->save(operationalNotificationValues());
    DB::beginTransaction();
    app(OperationsNotifier::class)->send('rollback', 'Failure', 'Message');
    Queue::assertNothingPushed();
    DB::rollBack();
    expect(NotificationDelivery::count())->toBe(0);
});

it('delivers gotify and email independently and marks successful deliveries', function (): void {
    app(NotificationSettings::class)->save(operationalNotificationValues());
    app(OperationsNotifier::class)->send('success', 'Update failed', 'Details', 'warning', 'https://portal.example.test/installations/17');
    Http::fake(['gotify.example.test/*' => Http::response(['id' => 1])]);
    foreach (NotificationDelivery::all() as $delivery) {
        $job = new SendOperationalNotification($delivery->id);
        $job->handle(app(NotificationSettings::class));
        $job->handle(app(NotificationSettings::class));
        expect($delivery->fresh()->status)->toBe('sent')->and($delivery->fresh()->sent_at)->not->toBeNull();
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->hasHeader('X-Gotify-Key', 'synthetic-gotify-secret') && $request['priority'] === 5 && str_contains($request['message'], 'https://portal.example.test/installations/17'));
    Notification::assertSentOnDemand(OperationalMailNotification::class, fn ($notification, $channels, $notifiable) => $channels === ['mail'] && $notifiable->routes['mail'] === ['admin@example.test']);
    $mail = (new OperationalMailNotification(['title' => 'Failure', 'message' => 'Details', 'level' => 'error', 'url' => 'https://portal.example.test']))->toMail(new stdClass);
    expect($mail->subject)->toBe('Failure')->and($mail->level)->toBe('error')->and($mail->actionUrl)->toBe('https://portal.example.test');
});

it('sanitizes provider failures, retries and leaves the other channel available', function (): void {
    app(NotificationSettings::class)->save(operationalNotificationValues());
    app(OperationsNotifier::class)->send('failure', 'Failure', 'Details');
    Http::fake(['gotify.example.test/*' => Http::response('synthetic-gotify-secret', 500)]);
    $gotify = NotificationDelivery::where('channel', 'gotify')->first();
    $job = new SendOperationalNotification($gotify->id);
    expect(fn () => $job->handle(app(NotificationSettings::class)))->toThrow(RuntimeException::class, 'Operational notification delivery failed (gotify).');
    expect($job->tries)->toBe(3)->and($job->backoff)->toBe([30, 120, 600]);
    $job->failed(new RuntimeException('secret'));
    expect($gotify->fresh()->status)->toBe('failed')->and($gotify->fresh()->last_error)->toBe('Gotify: HTTP 500.');
    $job->handle(app(NotificationSettings::class));
    Http::assertSentCount(1);
    $mail = NotificationDelivery::where('channel', 'mail')->first();
    (new SendOperationalNotification($mail->id))->handle(app(NotificationSettings::class));
    expect($mail->fresh()->status)->toBe('sent');
});

it('does not send disabled channels and cancels pending deliveries after disabling', function (): void {
    $settings = app(NotificationSettings::class);
    $settings->save(operationalNotificationValues(['gotify_enabled' => false, 'mail_enabled' => false]));
    expect(app(OperationsNotifier::class)->send('disabled', 'Title', 'Details'))->toBe(0);
    $settings->save(operationalNotificationValues());
    app(OperationsNotifier::class)->send('disable-pending', 'Title', 'Details');
    $settings->save(operationalNotificationValues(['gotify_enabled' => false, 'mail_enabled' => false]));
    foreach (NotificationDelivery::all() as $delivery) {
        (new SendOperationalNotification($delivery->id))->handle($settings);
        expect($delivery->fresh()->status)->toBe('cancelled');
    }
    Http::assertNothingSent();
    Notification::assertNothingSent();
});

it('recovers pending deliveries without reviving failed incidents', function (): void {
    app(NotificationSettings::class)->save(operationalNotificationValues());
    app(OperationsNotifier::class)->send('recover', 'Title', 'Details');
    NotificationDelivery::query()->where('channel', 'mail')->update(['status' => 'failed']);
    NotificationDelivery::query()->update(['updated_at' => now()->subMinutes(16)]);
    Queue::fake();
    $this->artisan('core-panel:notifications:dispatch')->assertSuccessful();
    Queue::assertPushed(SendOperationalNotification::class, 1);
});

it('queues a test only for the requested saved channel', function (): void {
    Gate::before(fn () => true);
    $user = FakeUser::query()->create(['email' => 'test-notifications@example.test', 'first_name' => 'Admin', 'last_name' => 'Test', 'password' => 'secret']);
    app(NotificationSettings::class)->save(operationalNotificationValues());
    $response = $this->actingAs($user)->from(route('core-panel.settings.index', ['tab' => 'notifications']))
        ->post(route('core-panel.settings.notifications.test', 'mail'))->assertRedirect();
    $delivery = NotificationDelivery::query()->sole();
    expect($delivery->channel)->toBe('mail');
    $response->assertSessionHas('notificationTest', ['id' => (string) $delivery->getKey(), 'channel' => 'mail']);
    $shared = app(CorePanelSharedProps::class)->forRequest(request());
    expect($shared['flash']['notificationTest']())->toBe(['id' => (string) $delivery->getKey(), 'channel' => 'mail']);
    Queue::assertPushed(SendOperationalNotification::class, 1);

    $this->get(route('core-panel.settings.index', ['tab' => 'notifications']), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.notificationDeliveries.0.id', (string) $delivery->getKey());

    $second = $this->from(route('core-panel.settings.index', ['tab' => 'notifications']))
        ->post(route('core-panel.settings.notifications.test', 'mail'))->assertRedirect();
    $secondDelivery = NotificationDelivery::query()->whereKeyNot($delivery->getKey())->sole();
    $second->assertSessionHas('notificationTest', ['id' => (string) $secondDelivery->getKey(), 'channel' => 'mail']);
    expect($secondDelivery->getKey())->not->toBe($delivery->getKey());
});

it('tracks a test independently of session contents and the recent history', function (): void {
    Gate::before(fn () => true);
    $user = FakeUser::query()->create(['email' => 'test-status@example.test', 'first_name' => 'Admin', 'last_name' => 'Test', 'password' => 'secret']);
    app(NotificationSettings::class)->save(operationalNotificationValues());
    $settingsUrl = route('core-panel.settings.index', ['tab' => 'notifications']);
    $this->withSession([]);
    $cookieName = (string) config('session.cookie');
    $this->withCredentials()->withCookie($cookieName, session()->getId());
    $response = $this->actingAs($user)->postJson(route('core-panel.settings.notifications.test', 'mail'))
        ->assertAccepted()
        ->assertJsonPath('channel', 'mail')
        ->assertJsonMissingPath('payload');
    $delivery = NotificationDelivery::query()->sole();
    $id = (string) $delivery->getKey();
    $response->assertJsonPath('id', $id);
    $statusUrl = route('profile.notification-test-status', ['delivery' => $id]);
    $delivery->update(['created_at' => now()->subMinute()]);

    foreach (range(1, 10) as $index) {
        expect(app(OperationsNotifier::class)->send("newer-$index", 'Later delivery', 'Not the test', channel: 'gotify'))->toBe(1);
    }
    $history = $this->get($settingsUrl, ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonCount(10, 'props.notificationDeliveries');
    expect(array_column($history->json('props.notificationDeliveries'), 'id'))->not->toContain($id);

    // Replacing the session attributes leaves the same session ID and test owner.
    session()->flush();
    $this->getJson($statusUrl)->assertOk()->assertJsonPath('status', 'queued');
    $delivery->update(['status' => 'sent', 'sent_at' => now()]);
    $this->getJson($statusUrl)
        ->assertOk()
        ->assertJsonPath('id', $id)
        ->assertJsonPath('status', 'sent')
        ->assertJsonMissingPath('payload');
    $otherDelivery = NotificationDelivery::query()->whereKeyNot($id)->firstOrFail();
    $this->getJson(route('profile.notification-test-status', ['delivery' => $otherDelivery->getKey()]))->assertNotFound();

    $otherUser = FakeUser::query()->create(['email' => 'other-test-status@example.test', 'first_name' => 'Other', 'last_name' => 'Admin', 'password' => 'secret']);
    $this->actingAs($otherUser)->getJson($statusUrl)->assertNotFound();

    session()->regenerate();
    $this->withCookie($cookieName, session()->getId())->actingAs($user)->getJson($statusUrl)->assertNotFound();
});

it('does not flash a submitted token into the session after validation errors', function (): void {
    Gate::before(fn () => true);
    $user = FakeUser::query()->create(['email' => 'flash-notifications@example.test', 'first_name' => 'Admin', 'last_name' => 'Test', 'password' => 'secret']);
    $response = $this->actingAs($user)->from(route('core-panel.settings.index'))
        ->put(route('core-panel.settings.notifications.update'), operationalNotificationValues(['mail_recipients' => ['invalid']]));
    $response->assertSessionHasErrors('mail_recipients.0')->assertSessionMissing('_old_input.gotify_token');
});

it('persists all enabled operational channels when the queue is unavailable', function (): void {
    app(NotificationSettings::class)->save(operationalNotificationValues());
    Bus::shouldReceive('dispatch')->twice()->andThrow(new RuntimeException('Queue temporarily unavailable'));

    expect(app(OperationsNotifier::class)->send('queue-outage', 'Failure', 'Details'))->toBe(2)
        ->and(NotificationDelivery::query()->orderBy('channel')->pluck('channel')->all())->toBe(['gotify', 'mail'])
        ->and(NotificationDelivery::query()->where('status', 'queued')->count())->toBe(2);
});

it('continues recovery for each stored delivery and reports queue failures', function (): void {
    app(NotificationSettings::class)->save(operationalNotificationValues());
    foreach (['gotify', 'mail'] as $channel) {
        NotificationDelivery::query()->create([
            'deduplication_key' => hash('sha256', 'recover-outage-'.$channel),
            'channel' => $channel,
            'status' => 'queued',
            'payload' => [],
            'updated_at' => now()->subMinutes(16),
        ]);
    }
    Bus::shouldReceive('dispatch')->twice()->andThrow(new RuntimeException('Queue temporarily unavailable'));

    $this->artisan('core-panel:notifications:dispatch')->assertFailed();
    expect(NotificationDelivery::query()->where('status', 'queued')->count())->toBe(2);
});
