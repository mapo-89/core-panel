<?php

declare(strict_types=1);

use CorePanel\Http\Middleware\ApplyCorePanelRuntimeSettings;
use CorePanel\Support\Socialite\SocialAccountStore;
use CorePanel\Tests\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Laravel\Socialite\Contracts\Factory;
use SocialiteProviders\Manager\ServiceProvider;
use SocialiteProviders\Microsoft\MicrosoftUser;
use SocialiteProviders\Microsoft\Provider;

abstract class CorePanelMicrosoftSocialiteProviderTestCase extends TestCase
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            ServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('services.microsoft', [
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect' => 'https://example.test/auth/microsoft/callback',
        ]);
    }

    protected function applyRuntimeSettings(): void
    {
        if (! corePanelTestbenchDatabaseAvailable()) {
            $this->markTestSkipped('pdo_sqlite is not available in this environment.');
        }

        $this->migrateScaffoldDatabase();

        app(ApplyCorePanelRuntimeSettings::class)
            ->handle(Request::create('/auth/microsoft/callback'), static fn () => response(''));
    }
}

uses(CorePanelMicrosoftSocialiteProviderTestCase::class);

it('receives and normalizes a Microsoft profile photo with the default host configuration', function (): void {
    $this->applyRuntimeSettings();
    $provider = app(Factory::class)->driver('microsoft');
    expect($provider)->toBeInstanceOf(Provider::class);

    if (class_exists(MicrosoftUser::class)) {
        expect(config()->has('services.microsoft.include_avatar'))->toBeFalse();

        return;
    }

    $handler = new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], '{"id":"microsoft-user","displayName":"Example User","userPrincipalName":"user@example.test"}'),
        new Response(200, ['Content-Type' => 'image/png'], 'avatar'),
    ]);
    $provider->setHttpClient(new Client(['handler' => $handler]));

    $user = $provider->userFromToken('test-access-token');

    expect(app(SocialAccountStore::class)->avatarUrlFromProviderUser($user))->toBe('data:image/png;base64,YXZhdGFy')
        ->and($handler->count())->toBe(0);
});

it('keeps an explicit Microsoft profile photo setting', function (): void {
    config()->set('services.microsoft.include_avatar', false);

    $this->applyRuntimeSettings();

    expect(config('services.microsoft.include_avatar'))->toBeFalse();
});
