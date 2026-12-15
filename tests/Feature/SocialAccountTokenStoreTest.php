<?php

declare(strict_types=1);

use CorePanel\Models\SocialAccount as SocialAccountModel;
use CorePanel\Support\Socialite\SocialAccountStore;
use CorePanel\Tests\FakeUser as User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available.');
    }
    $this->migrateScaffoldDatabase();
});

test('microsoft login preserves the existing refresh token when none is returned', function (?string $refreshToken): void {
    $user = createCorePanelStoreUser();
    $store = app(SocialAccountStore::class);
    $store->upsertForUserWithAttributes($user, 'microsoft', [
        'provider_user_id' => 'provider-user-id',
        'refresh_token' => 'original-refresh',
        'token' => 'original-access',
    ]);
    $account = $store->upsertForUserWithAttributes($user, 'microsoft', [
        'provider_user_id' => 'provider-user-id',
        'refresh_token' => $refreshToken,
        'token' => 'new-access',
    ]);

    expect($account->fresh()?->getAttribute('refresh_token_encrypted'))->toBe('original-refresh')
        ->and($account->getAttribute('token_encrypted'))->toBe('new-access');
})->with([null, '', ' ']);

test('microsoft login replaces a refresh token when the provider returns one', function (): void {
    $user = createCorePanelStoreUser();
    $store = app(SocialAccountStore::class);
    foreach (['original-refresh', 'rotated-refresh'] as $token) {
        $store->upsertForUserWithAttributes($user, 'microsoft', [
            'provider_user_id' => 'provider-user-id', 'refresh_token' => $token,
        ]);
    }

    expect(SocialAccountModel::query()->sole()->getAttribute('refresh_token_encrypted'))->toBe('rotated-refresh');
});

test('microsoft account takeover does not inherit another users refresh token', function (): void {
    $store = app(SocialAccountStore::class);
    $store->upsertForUserWithAttributes(createCorePanelStoreUser(), 'microsoft', [
        'provider_user_id' => 'provider-user-id', 'refresh_token' => 'original-refresh',
    ]);
    $account = $store->upsertForUserWithAttributes(createCorePanelStoreUser(), 'microsoft', [
        'provider_user_id' => 'provider-user-id', 'token' => 'new-access',
    ]);

    expect($account->getAttribute('refresh_token_encrypted'))->toBeNull();
});

function createCorePanelStoreUser(): User
{
    return User::query()->create([
        'email' => Str::uuid().'@example.test',
        'first_name' => 'Microsoft',
        'last_name' => 'Tester',
        'password' => 'unused-test-password',
    ]);
}

test('explicit microsoft reconnect clears an unreadable old refresh token when none is returned', function (): void {
    $user = createCorePanelStoreUser();
    $store = app(SocialAccountStore::class);
    $account = $store->upsertForUserWithAttributes($user, 'microsoft', [
        'provider_user_id' => 'fixture-user', 'token' => 'old', 'refresh_token' => 'old-refresh',
    ]);
    DB::table('social_accounts')->where('id', $account->getKey())->update(['refresh_token_encrypted' => 'broken-fixture']);
    $reconnected = $store->upsertForUserWithAttributes($user, 'microsoft', [
        'provider_user_id' => 'fixture-user', 'token' => 'new-access',
    ]);

    expect($reconnected->getKey())->toBe($account->getKey())
        ->and($reconnected->getAttribute('token_encrypted'))->toBe('new-access')
        ->and($reconnected->getAttribute('refresh_token_encrypted'))->toBeNull();
});

test('microsoft reconnect renews both unreadable token fields without changing account identity', function (?string $replacementRefresh): void {
    $user = createCorePanelStoreUser();
    $store = app(SocialAccountStore::class);
    $account = $store->upsertForUserWithAttributes($user, 'microsoft', [
        'provider_user_id' => 'corrupted-fixture', 'token' => 'old-token', 'refresh_token' => 'old-refresh',
    ]);
    DB::table('social_accounts')->where('id', $account->getKey())->update([
        'token_encrypted' => 'corrupt-access', 'refresh_token_encrypted' => 'corrupt-refresh',
    ]);

    $reconnected = $store->upsertForUserWithAttributes($user, 'microsoft', [
        'provider_user_id' => 'corrupted-fixture', 'token' => 'new-access', 'refresh_token' => $replacementRefresh,
    ])->fresh();
    expect($reconnected->getKey())->toBe($account->getKey())
        ->and($reconnected->getAttribute('user_id'))->toBe((string) $user->getKey())
        ->and($reconnected->getAttribute('token_encrypted'))->toBe('new-access')
        ->and($reconnected->getAttribute('refresh_token_encrypted'))->toBe($replacementRefresh)
        ->and(SocialAccountModel::query()->count())->toBe(1);
})->with([null, 'new-refresh']);
