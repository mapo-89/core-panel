<?php

declare(strict_types=1);

use CorePanel\Domain\User\Actions\DeleteUserAction;
use CorePanel\Domain\User\Actions\ForceDeleteUserAction;
use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use CorePanel\Models\PersonalNotification;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Notifications\OperationsNotifier;
use CorePanel\Support\Notifications\PersonalNotifications;
use CorePanel\Tests\FakeUser;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;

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

it('keeps successful login notifications recoverable when queue dispatch fails', function (): void {
    $user = FakeUser::query()->create(['email' => 'login-recovery@example.test', 'first_name' => 'Login', 'last_name' => 'Recovery', 'password' => 'secret']);
    app(NotificationSettings::class)->save(['mail_enabled' => true]);
    app(PersonalNotifications::class)->save($user, ['login' => ['in_app' => true, 'mail' => true], 'operational' => ['in_app' => true, 'mail' => false]]);
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Queue temporarily unavailable'));
    event(new Login('web', $user, false));
    expect(PersonalNotification::count())->toBe(1)
        ->and(NotificationDelivery::query()->sole()->status)->toBe('queued');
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
