<?php

declare(strict_types=1);

use CorePanel\Domain\User\Actions\DeleteUserAction;
use CorePanel\Domain\User\Actions\ForceDeleteUserAction;
use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\AuthenticationLog;
use CorePanel\Models\NotificationDelivery;
use CorePanel\Models\PersonalNotification;
use CorePanel\Support\Auth\KnownLoginBrowsers;
use CorePanel\Support\Auth\LoginEventContext;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Notifications\OperationsNotifier;
use CorePanel\Support\Notifications\PersonalNotifications;
use CorePanel\Tests\FakeUser;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    $this->migrateScaffoldDatabase();
    Queue::fake();
});

it('stores opted-in personal notifications and marks only the current user inbox as read', function (): void {
    $first = FakeUser::query()->create(['email' => 'first@example.test', 'first_name' => 'First', 'last_name' => 'User', 'password' => 'secret']);
    $second = FakeUser::query()->create(['email' => 'second@example.test', 'first_name' => 'Second', 'last_name' => 'User', 'password' => 'secret']);
    $service = app(PersonalNotifications::class);
    $service->send($first, 'login', 'Login', 'Default disabled');
    expect(PersonalNotification::count())->toBe(0);
    foreach ([$first, $second] as $user) {
        $service->save($user, ['login' => ['in_app' => true, 'mail' => false], 'operational' => ['in_app' => true, 'mail' => false]]);
        $service->send($user, 'login', 'Login', 'New login');
    }
    $this->actingAs($first)->getJson(route('profile.notifications.index'))->assertOk()->assertJsonPath('unread', 1)->assertJsonCount(1, 'items');
    $this->post(route('profile.notifications.read'), ['id' => null])->assertRedirect();
    expect(PersonalNotification::query()->where('user_id', $first->getKey())->first()->read_at)->not->toBeNull()
        ->and(PersonalNotification::query()->where('user_id', $second->getKey())->first()->read_at)->toBeNull();
    $this->getJson(route('profile.notifications.index', ['status' => 'unread']))
        ->assertOk()->assertJsonPath('unread', 0)->assertJsonPath('has_history', true)->assertJsonCount(0, 'items');
    $this->getJson(route('profile.notifications.index', ['status' => 'read']))
        ->assertOk()->assertJsonPath('unread', 0)->assertJsonCount(1, 'items');
    $this->getJson(route('profile.notifications.index', ['status' => 'all']))
        ->assertOk()->assertJsonCount(1, 'items');
    $this->post(route('profile.notifications.read'), ['id' => PersonalNotification::query()->where('user_id', $second->getKey())->sole()->getKey()])->assertRedirect();
    expect(PersonalNotification::query()->where('user_id', $second->getKey())->sole()->read_at)->toBeNull();

});

it('permanently deletes only read notifications belonging to the current user', function (): void {
    $owner = FakeUser::query()->create(['email' => 'delete-history@example.test', 'first_name' => 'History', 'last_name' => 'Owner', 'password' => 'secret']);
    $other = FakeUser::query()->create(['email' => 'other-delete-history@example.test', 'first_name' => 'Other', 'last_name' => 'Owner', 'password' => 'secret']);
    $create = fn (FakeUser $user, bool $read): PersonalNotification => PersonalNotification::query()->create([
        'user_id' => (string) $user->getAuthIdentifier(),
        'event' => 'login',
        'payload' => ['title' => 'Login', 'message' => 'Test'],
        'read_at' => $read ? now() : null,
    ]);
    $first = $create($owner, true);
    $second = $create($owner, true);
    $unread = $create($owner, false);
    $foreignRead = $create($other, true);
    $foreignUnread = $create($other, false);

    $this->actingAs($owner)->getJson(route('profile.notifications.index'))
        ->assertOk()->assertJsonPath('has_read', true)->assertJsonPath('unread', 1);
    $this->delete(route('profile.notifications.destroy', $first->getKey()))->assertStatus(303)->assertSessionHas('success');
    $this->assertModelMissing($first);
    $this->assertModelExists($second);

    $this->delete(route('profile.notifications.destroy', $unread->getKey()))->assertNotFound();
    $this->delete(route('profile.notifications.destroy', $foreignRead->getKey()))->assertNotFound();
    $this->delete(route('profile.notifications.destroy', 'invalid-id'))->assertNotFound();

    expect(PersonalNotification::count())->toBe(4);
    $this->delete(route('profile.notifications.destroy-read'))->assertStatus(303)->assertSessionHas('success');
    $this->assertModelMissing($second);
    $this->assertModelExists($unread);
    $this->assertModelExists($foreignRead);
    $this->assertModelExists($foreignUnread);
    $this->getJson(route('profile.notifications.index', ['status' => 'read']))
        ->assertOk()->assertJsonPath('has_read', false)->assertJsonPath('has_history', true)
        ->assertJsonPath('unread', 1)->assertJsonPath('pagination.total', 0)->assertJsonCount(0, 'items');
    $this->delete(route('profile.notifications.destroy-read'))->assertStatus(303);
    expect(PersonalNotification::count())->toBe(3);
});

it('paginates notification history without including other users', function (): void {
    $first = FakeUser::query()->create(['email' => 'history@example.test', 'first_name' => 'History', 'last_name' => 'User', 'password' => 'secret']);
    $second = FakeUser::query()->create(['email' => 'other-history@example.test', 'first_name' => 'Other', 'last_name' => 'User', 'password' => 'secret']);
    $service = app(PersonalNotifications::class);
    foreach ([$first, $second] as $user) {
        $service->save($user, ['login' => ['in_app' => true, 'mail' => false], 'operational' => ['in_app' => true, 'mail' => false]]);
    }
    for ($i = 0; $i < 31; $i++) {
        $service->send($first, 'login', 'Login', 'Personal history');
    }
    $service->send($second, 'login', 'Login', 'Other user history');
    $this->actingAs($first)->getJson(route('profile.notifications.index', ['status' => 'unread', 'page' => 2]))
        ->assertOk()->assertJsonPath('unread', 31)
        ->assertJsonPath('pagination.total', 31)->assertJsonPath('pagination.last_page', 2)
        ->assertJsonPath('items.0.payload.message', 'Personal history')->assertJsonCount(1, 'items');
    $this->getJson(route('profile.notifications.index', ['status' => 'invalid']))->assertUnprocessable();
});

it('honors global channels and keeps personal email separate from global recipients', function (): void {
    $user = FakeUser::query()->create(['email' => 'personal@example.test', 'first_name' => 'Personal', 'last_name' => 'User', 'password' => 'secret']);
    $service = app(PersonalNotifications::class);
    $settings = app(NotificationSettings::class);
    $service->save($user, ['login' => ['in_app' => true, 'mail' => true], 'operational' => ['in_app' => true, 'mail' => true]]);
    $settings->save(['in_app_enabled' => false, 'mail_enabled' => true, 'mail_recipients' => ['admin@example.test']]);
    app(OperationsNotifier::class)->sendToUser($user, 'Operational', 'Details');
    expect(PersonalNotification::count())->toBe(0);
    $delivery = NotificationDelivery::query()->sole();
    expect($delivery->payload['personalUserId'])->toBe((string) $user->getAuthIdentifier());
    Queue::assertPushed(SendOperationalNotification::class, 1);
    $settings->save(['mail_enabled' => false]);
    app(OperationsNotifier::class)->sendToUser($user, 'Operational', 'Disabled');
    expect(NotificationDelivery::count())->toBe(1);
});

it('stores Gotify choices and delivers personal messages using only the profile application token', function (): void {
    config(['core-panel.user_model' => FakeUser::class]);
    $user = FakeUser::query()->create(['email' => 'personal-gotify@example.test', 'first_name' => 'Personal', 'last_name' => 'Gotify', 'password' => 'secret']);
    $other = FakeUser::query()->create(['email' => 'other-gotify@example.test', 'first_name' => 'Other', 'last_name' => 'User', 'password' => 'secret']);
    $settings = app(NotificationSettings::class);
    $server = 'https://gotify.example.test/push';
    $token = 'synthetic-personal-application-token';
    $settings->save(['gotify_enabled' => true, 'gotify_url' => $server.'/', 'gotify_token' => 'synthetic-global-token']);
    $preferences = [
        'login' => ['in_app' => false, 'mail' => false, 'gotify' => true],
        'operational' => ['in_app' => false, 'mail' => false, 'gotify' => true],
    ];

    $this->actingAs($user)->getJson(route('profile.notifications.index'))
        ->assertOk()
        ->assertJsonPath('channels.gotify', true)
        ->assertJsonPath('preferences.login.gotify', false)
        ->assertJsonPath('gotify.configured', false);
    $this->put(route('profile.notifications.update'), $preferences + ['gotify_token' => $token, 'gotify_server' => $server])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $stored = DB::table('core_panel_notification_preferences')->where('user_id', $user->getKey())->value('preferences');
    expect($stored)->not->toContain($token);
    $credentials = json_decode($stored, true, flags: JSON_THROW_ON_ERROR)['gotify_credentials'];
    $this->getJson(route('profile.notifications.index'))
        ->assertOk()
        ->assertJsonPath('gotify.server_url', $server)
        ->assertJsonPath('gotify.configured', true)
        ->assertJsonPath('preferences.login.gotify', true)
        ->assertJsonPath('preferences.operational.gotify', true)
        ->assertDontSee($token)
        ->assertDontSee($credentials['token']);

    $this->put(route('profile.notifications.update'), [
        'login' => ['in_app' => false, 'mail' => false],
        'operational' => ['in_app' => false, 'mail' => false],
    ])->assertSessionHasNoErrors();
    $service = app(PersonalNotifications::class);
    expect($service->preferences($user)['login']['gotify'])->toBeTrue();
    $this->actingAs($other)->getJson(route('profile.notifications.index'))
        ->assertOk()->assertJsonPath('gotify.has_token', false)->assertJsonPath('preferences.login.gotify', false);

    Http::preventStrayRequests();
    Http::fake([$server.'/message' => Http::response()]);
    $service->send($user, 'login', 'Login', 'Private login');
    app(OperationsNotifier::class)->sendToUser($user, 'Operational', 'Private operation');
    $service->send($other, 'login', 'Login', 'Other user');
    $deliveries = NotificationDelivery::query()->get();

    expect($deliveries)->toHaveCount(2);
    Queue::assertPushed(SendOperationalNotification::class, 2);
    foreach ($deliveries as $delivery) {
        expect($delivery->channel)->toBe('gotify')
            ->and($delivery->payload['personalUserId'])->toBe((string) $user->getAuthIdentifier())
            ->and($delivery->payload)->not->toHaveKey('gotify_token');
        (new SendOperationalNotification($delivery->getKey()))->handle($settings);
        expect($delivery->refresh()->status)->toBe('sent');
    }
    Http::assertSentCount(2);
    foreach (['Private login', 'Private operation'] as $message) {
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === $server.'/message'
            && $request->hasHeader('X-Gotify-Key', $token)
            && $request['message'] === $message);
    }
});

it('cancels a queued personal Gotify message after its destination becomes unavailable', function (string $change): void {
    config(['core-panel.user_model' => FakeUser::class]);
    $user = FakeUser::query()->create(['email' => 'cancel-gotify@example.test', 'first_name' => 'Private', 'last_name' => 'User', 'password' => 'secret']);
    $settings = app(NotificationSettings::class);
    $server = 'https://gotify.example.test';
    $settings->save(['gotify_enabled' => true, 'gotify_url' => $server, 'gotify_token' => 'synthetic-global-token']);
    $service = app(PersonalNotifications::class);
    $service->save($user, ['login' => ['gotify' => true]], 'synthetic-personal-token', gotifyServer: $server);
    $service->send($user, 'login', 'Login', 'Private login');
    $delivery = NotificationDelivery::query()->sole();

    match ($change) {
        'channel disabled' => $settings->save(['gotify_enabled' => false]),
        'profile opted out' => $service->save($user, ['login' => ['gotify' => false]]),
        'token removed' => $service->save($user, [], clearGotifyToken: true),
        'server changed' => $settings->save(['gotify_url' => 'https://another-gotify.example.test']),
        'user deleted' => $user->delete(),
    };

    Http::preventStrayRequests();
    Http::fake();
    (new SendOperationalNotification($delivery->getKey()))->handle($settings);

    expect($delivery->refresh()->status)->toBe('cancelled');
    Http::assertNothingSent();
})->with(['channel disabled', 'profile opted out', 'token removed', 'server changed', 'user deleted']);

it('rejects a token submitted for a stale Gotify server without flashing it', function (): void {
    $user = FakeUser::query()->create(['email' => 'stale-gotify@example.test', 'first_name' => 'Private', 'last_name' => 'User', 'password' => 'secret']);
    app(NotificationSettings::class)->save(['gotify_enabled' => true, 'gotify_url' => 'https://new-gotify.example.test']);
    $this->actingAs($user)->from(route('profile.show'))->put(route('profile.notifications.update'), [
        'login' => ['in_app' => false, 'mail' => false, 'gotify' => true],
        'operational' => ['in_app' => true, 'mail' => false],
        'gotify_token' => 'synthetic-token-from-previous-server',
        'gotify_server' => 'https://old-gotify.example.test',
    ])->assertRedirect(route('profile.show'))
        ->assertSessionHasErrors('gotify_server')
        ->assertSessionMissing('_old_input.gotify_token');
    expect(app(PersonalNotifications::class)->gotifyProfile($user)['has_token'])->toBeFalse();
});

it('alerts once per account in a browser and recognizes it across later sessions', function (): void {
    config(['session.domain' => '.example.test', 'session.secure' => true]);
    $first = FakeUser::query()->create(['email' => 'browser-first@example.test', 'first_name' => 'First', 'last_name' => 'User', 'password' => 'secret']);
    $second = FakeUser::query()->create(['email' => 'browser-second@example.test', 'first_name' => 'Second', 'last_name' => 'User', 'password' => 'secret']);
    $service = app(PersonalNotifications::class);
    foreach ([$first, $second] as $user) {
        $service->save($user, ['login' => ['in_app' => true]]);
    }

    Route::middleware('web')->post('/testing/browser-login/{user}', function (string $user) {
        Auth::guard('web')->login(FakeUser::query()->findOrFail($user));

        return response()->noContent();
    });
    $cookieName = KnownLoginBrowsers::COOKIE_NAME;
    $firstLogin = 'https://portal.example.test/testing/browser-login/'.$first->getKey();
    $secondLogin = 'https://portal.example.test/testing/browser-login/'.$second->getKey();

    $response = $this->post($firstLogin)->assertNoContent()->assertCookie($cookieName);
    $cookie = $response->getCookie($cookieName);
    expect($cookie->getDomain())->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and(PersonalNotification::count())->toBe(1);
    $this->withCookie($cookieName, $cookie->getValue())->withHeader('User-Agent', 'Updated browser')
        ->post($firstLogin)->assertNoContent();
    expect(PersonalNotification::count())->toBe(1)
        ->and(AuthenticationLog::query()->where('login_successful', true)->count())->toBe(2);

    $response = $this->post($secondLogin)->assertNoContent()->assertCookie($cookieName);
    expect(PersonalNotification::query()->where('user_id', $second->getKey())->count())->toBe(1);
    $this->withCookie($cookieName, $response->getCookie($cookieName)->getValue())->post($firstLogin)->assertNoContent();
    expect(PersonalNotification::query()->where('user_id', $first->getKey())->count())->toBe(1);

    $this->withCookie($cookieName, '')->post($firstLogin)->assertNoContent();
    expect(PersonalNotification::query()->where('user_id', $first->getKey())->count())->toBe(2);
});

it('neither recognizes a browser nor sends alerts on internal sign-ins or without opted-in channels', function (): void {
    $user = FakeUser::query()->create(['email' => 'internal-browser@example.test', 'first_name' => 'Internal', 'last_name' => 'User', 'password' => 'secret']);
    Route::middleware('web')->post('/testing/internal-browser-login', function (Request $request) use ($user) {
        if ($request->boolean('internal')) {
            $request->attributes->set(LoginEventContext::SUPPRESS_BROWSER_NOTIFICATION, true);
        }
        Auth::guard('web')->login($user);

        return response()->noContent();
    });
    $this->post('/testing/internal-browser-login')
        ->assertNoContent()->assertCookieMissing(KnownLoginBrowsers::COOKIE_NAME);
    app(PersonalNotifications::class)->save($user, ['login' => ['in_app' => true]]);
    $this->post('/testing/internal-browser-login', ['internal' => true])
        ->assertNoContent()->assertCookieMissing(KnownLoginBrowsers::COOKIE_NAME);
    expect(PersonalNotification::count())->toBe(0)
        ->and(AuthenticationLog::query()->where('login_successful', true)->count())->toBe(2);

    $this->post('/testing/internal-browser-login')->assertNoContent()->assertCookie(KnownLoginBrowsers::COOKIE_NAME);
    expect(PersonalNotification::count())->toBe(1);
});

it('keeps successful login notifications recoverable when queue dispatch fails', function (): void {
    $user = FakeUser::query()->create(['email' => 'login-recovery@example.test', 'first_name' => 'Login', 'last_name' => 'Recovery', 'password' => 'secret']);
    app(NotificationSettings::class)->save(['mail_enabled' => true]);
    app(PersonalNotifications::class)->save($user, ['login' => ['in_app' => true, 'mail' => true], 'operational' => ['in_app' => true, 'mail' => false]]);
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Queue temporarily unavailable'));
    request()->setLaravelSession(app('session.store'));
    event(new Login('web', $user, false));
    expect(PersonalNotification::count())->toBe(1)
        ->and(NotificationDelivery::query()->sole()->status)->toBe('queued');
});

it('sends only one notification per interactive sign-in request even when remember me is selected', function (): void {
    $user = FakeUser::query()->create(['email' => 'login-once@example.test', 'first_name' => 'Login', 'last_name' => 'Once', 'password' => 'secret']);
    app(NotificationSettings::class)->save(['mail_enabled' => true]);
    app(PersonalNotifications::class)->save($user, ['login' => ['in_app' => true, 'mail' => true], 'operational' => ['in_app' => true, 'mail' => false]]);

    $request = Request::create('/login', 'POST');
    $request->setLaravelSession(app('session.store'));
    $request->session()->migrate();
    app()->instance('request', $request);
    event(new Login('web', $user, true));
    event(new Login('web', $user, true));
    expect(PersonalNotification::count())->toBe(1)
        ->and(NotificationDelivery::count())->toBe(1)
        ->and(AuthenticationLog::count())->toBe(1)
        ->and(AuthenticationLog::query()->sole()->properties['auth_method'])->toBe('form');

    // A new request is a separate interactive sign-in, even at the same time.
    $request = Request::create('/login', 'POST');
    $request->setLaravelSession(app('session.store'));
    $request->session()->migrate();
    app()->instance('request', $request);
    event(new Login('web', $user, true));
    expect(PersonalNotification::count())->toBe(2)
        ->and(NotificationDelivery::count())->toBe(2)
        ->and(AuthenticationLog::count())->toBe(2);
    Queue::assertPushed(SendOperationalNotification::class, 2);
});

it('does not send another login notification when Laravel restores a remembered session', function (): void {
    $user = FakeUser::query()->create(['email' => 'login-remembered@example.test', 'first_name' => 'Remember', 'last_name' => 'User', 'password' => 'secret']);
    app(NotificationSettings::class)->save(['mail_enabled' => true]);
    app(PersonalNotifications::class)->save($user, ['login' => ['in_app' => true, 'mail' => true], 'operational' => ['in_app' => true, 'mail' => false]]);

    $guard = Mockery::mock(SessionGuard::class);
    $guard->shouldReceive('viaRemember')->andReturnTrue();
    $guard->shouldReceive('getUser')->andReturn($user);
    $guard->shouldReceive('user')->andReturn($user);
    app('auth')->extend('remembered-session-test', static fn () => $guard);
    config(['auth.guards.web.driver' => 'remembered-session-test']);
    app('auth')->forgetGuards();
    $request = Request::create('/admin', 'GET');
    $request->setLaravelSession(app('session.store'));
    app()->instance('request', $request);

    event(new Login('web', $user, true));
    expect(PersonalNotification::count())->toBe(0)
        ->and(NotificationDelivery::count())->toBe(0)
        ->and(AuthenticationLog::query()->where('user_id', $user->getKey())->where('login_successful', true)->count())->toBe(1)
        ->and(AuthenticationLog::query()->sole()->properties['auth_method'])->toBe('remember');
    Queue::assertNothingPushed();
    expect(Cookie::hasQueued(KnownLoginBrowsers::COOKIE_NAME))->toBeFalse();
});

it('removes notification records only for permanently deleted users', function (): void {
    config(['core-panel.user_model' => FakeUser::class]);
    $service = app(PersonalNotifications::class);
    $first = FakeUser::query()->create(['email' => 'delete-first@example.test', 'first_name' => 'First', 'last_name' => 'User', 'password' => 'secret']);
    $second = FakeUser::query()->create(['email' => 'delete-second@example.test', 'first_name' => 'Second', 'last_name' => 'User', 'password' => 'secret']);
    foreach ([$first, $second] as $user) {
        $service->save($user, ['login' => ['in_app' => true, 'mail' => false], 'operational' => ['in_app' => true, 'mail' => false]]);
        $service->send($user, 'operational', 'Message', 'Details');
    }
    app(ForceDeleteUserAction::class)->execute($first);
    expect(PersonalNotification::query()->pluck('user_id')->all())->toBe([(string) $second->getKey()])
        ->and($service->preferences($first)['login']['in_app'])->toBeFalse()
        ->and($service->preferences($second)['login']['in_app'])->toBeTrue();
    app(DeleteUserAction::class)->execute($second);
    expect(PersonalNotification::count())->toBe(0)
        ->and($service->preferences($second)['login']['in_app'])->toBeFalse();
});

final class SoftDeletingNotificationUser extends User
{
    use HasUuids, \Illuminate\Database\Eloquent\SoftDeletes;

    protected $table = 'users';

    protected $guarded = [];
}

it('preserves personal notifications on soft deletion and removes them on final deletion', function (): void {
    config(['core-panel.user_model' => SoftDeletingNotificationUser::class]);
    $user = SoftDeletingNotificationUser::query()->create(['email' => 'soft-delete@example.test', 'first_name' => 'Soft', 'last_name' => 'Delete', 'password' => 'secret']);
    $service = app(PersonalNotifications::class);
    $service->save($user, ['login' => ['in_app' => true, 'mail' => false], 'operational' => ['in_app' => true, 'mail' => false]]);
    $service->send($user, 'operational', 'Message', 'Details');
    app(DeleteUserAction::class)->execute($user);
    expect($user->trashed())->toBeTrue()
        ->and(PersonalNotification::count())->toBe(1)
        ->and($service->preferences($user)['login']['in_app'])->toBeTrue();
    app(ForceDeleteUserAction::class)->execute($user);
    expect(PersonalNotification::count())->toBe(0)
        ->and($service->preferences($user)['login']['in_app'])->toBeFalse();
});

it('formats notification dates in the configured CorePanel timezone', function (): void {
    $component = file_get_contents(__DIR__.'/../../resources/js/layouts/components/NotificationBell.vue');

    expect($component)->toContain("import { useDateTime } from '@core-panel/composables/useDateTime'")
        ->and($component)->toContain('formatDateTime(item.created_at)')
        ->and($component)->not->toContain('new Date(item.created_at).toLocaleString()');
});
