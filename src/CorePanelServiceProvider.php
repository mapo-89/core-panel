<?php

declare(strict_types=1);

namespace CorePanel;

use CorePanel\Console\AssignSuperAdminCommand;
use CorePanel\Console\CleanActivityLogsCommand;
use CorePanel\Console\ConvertMySqlDatetimesCommand;
use CorePanel\Console\ConvertTimestampsToTimestamptzCommand;
use CorePanel\Console\DispatchPendingNotificationsCommand;
use CorePanel\Console\InstallCommand;
use CorePanel\Console\MakeActionCommand;
use CorePanel\Console\MakeCrudCommand;
use CorePanel\Console\MakeDomainCommand;
use CorePanel\Console\MakeDtoCommand;
use CorePanel\Console\MakeFormCommand;
use CorePanel\Console\MakeTableCommand;
use CorePanel\Console\PublishCommand;
use CorePanel\Console\RunAutomaticDatabaseBackupCommand;
use CorePanel\Console\RunAutomaticSystemUpdateCommand;
use CorePanel\Console\SyncAccessCommand;
use CorePanel\Console\SyncEnvironmentCommand;
use CorePanel\Console\UpdateCommand;
use CorePanel\Console\VendorFirstCleanupCommand;
use CorePanel\Contracts\CorePanelInstallerInterface;
use CorePanel\Contracts\DatabaseBackupCloudUploader;
use CorePanel\Contracts\HorizonAccess;
use CorePanel\Contracts\LocaleResolver;
use CorePanel\Contracts\PresenceCacheKeyResolver;
use CorePanel\Contracts\SettingsLogoUrlGenerator;
use CorePanel\Contracts\SystemUpdateSettingsAccess;
use CorePanel\Domain\File\Policies\FilePolicy;
use CorePanel\Domain\Form\Policies\FormPolicy;
use CorePanel\Domain\Permission\Policies\RolePolicy;
use CorePanel\Domain\User\Policies\UserPolicy;
use CorePanel\Domain\UserGroup\Policies\UserGroupPolicy;
use CorePanel\Http\Middleware\ApplyCorePanelRuntimeSettings;
use CorePanel\Http\Middleware\CheckPermission;
use CorePanel\Http\Middleware\EnsureApiDocsAccess;
use CorePanel\Http\Middleware\EnsureCorePanelEmailIsVerified;
use CorePanel\Http\Middleware\ResolveCorePanelLocale;
use CorePanel\Http\Middleware\SecurityHeaders;
use CorePanel\Http\Middleware\ShareLocaleDataWithInertia;
use CorePanel\Http\Middleware\TrackUserPresence;
use CorePanel\Models\Activity;
use CorePanel\Models\ApiToken;
use CorePanel\Models\Form;
use CorePanel\Models\ManagedFile;
use CorePanel\Models\Media;
use CorePanel\Models\OAuthClient;
use CorePanel\Providers\CorePanelFortifyServiceProvider;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupCloudBackupService;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupEncryptor;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupRestoreService;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupRestoreStatus;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupService;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupSettings;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupSqlExportService;
use CorePanel\Support\Administration\DatabaseBackups\NullDatabaseBackupCloudUploader;
use CorePanel\Support\Administration\DatabaseBackups\RunAutomaticDatabaseBackupAction;
use CorePanel\Support\Administration\SystemUpdates\AllowSystemUpdateSettingsAccess;
use CorePanel\Support\Administration\SystemUpdates\ApplicationHealthUrl;
use CorePanel\Support\Administration\SystemUpdates\RunAutomaticSystemUpdateAction;
use CorePanel\Support\Administration\SystemUpdates\SystemUpdateSettings;
use CorePanel\Support\Administration\SystemUpdates\SystemUpdateSettingsPayload;
use CorePanel\Support\Api\ApiResponseFactory;
use CorePanel\Support\Api\ApiTokenAbilityOptions;
use CorePanel\Support\Auth\AuthenticationLogRecorder;
use CorePanel\Support\Auth\ListBrowserSessions;
use CorePanel\Support\Auth\RevokeBrowserSession;
use CorePanel\Support\Config\CorePanelConfig;
use CorePanel\Support\Database\PostgresDateTimeGrammar;
use CorePanel\Support\Database\TimestampTzConverter;
use CorePanel\Support\Files\FileModelManager;
use CorePanel\Support\FormBuilder\FormSubmissionValidator;
use CorePanel\Support\Forms\FormModelManager;
use CorePanel\Support\Fortify\HostActionOverrides;
use CorePanel\Support\Generators\CorePanelGenerator;
use CorePanel\Support\Horizon\DefaultHorizonAccess;
use CorePanel\Support\Horizon\FairQueuePopper;
use CorePanel\Support\Install\AppServiceProviderMerger;
use CorePanel\Support\Install\BackupManager;
use CorePanel\Support\Install\CorePanelInstaller;
use CorePanel\Support\LocaleResolver as RequestLocaleResolver;
use CorePanel\Support\Mail\RuntimeMailSettings;
use CorePanel\Support\Media\AvatarMediaRollbackBatch;
use CorePanel\Support\Media\CorePanelMediaPathGenerator;
use CorePanel\Support\Media\DeferredAvatarFileRemover;
use CorePanel\Support\Media\MediaService;
use CorePanel\Support\Migrations\HostMigrationExecutor;
use CorePanel\Support\Migrations\ManagedMigrationScaffoldMigrator;
use CorePanel\Support\Notifications\PersonalNotifications;
use CorePanel\Support\Permissions\CorePanelAccess;
use CorePanel\Support\Permissions\CorePanelPermissions;
use CorePanel\Support\Permissions\PermissionService;
use CorePanel\Support\Permissions\RoutePermissionResolver;
use CorePanel\Support\Presence\DefaultPresenceCacheKeyResolver;
use CorePanel\Support\Publishing\CorePanelPublisher;
use CorePanel\Support\Publishing\PublishedAssetManifest;
use CorePanel\Support\Publishing\VendorFirstAssetMigrator;
use CorePanel\Support\PublishTag;
use CorePanel\Support\Query\QueryBuilderAdapter;
use CorePanel\Support\Scheduling\CorePanelSchedule;
use CorePanel\Support\Security\SecurityHeaderConfig;
use CorePanel\Support\Settings\AssetSettingsLogoUrlGenerator;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanel\Support\Socialite\OidcProvider;
use CorePanel\Support\Socialite\SocialAccountStore;
use CorePanel\Support\Socialite\SocialiteProviderRegistry;
use CorePanel\Support\Socialite\SocialUserManager;
use CorePanel\Support\Translation\TranslationService;
use CorePanel\Support\UserGroups\GroupPermissionService;
use CorePanel\Support\UserGroups\UserGroupModelManager;
use CorePanel\Support\Users\UserModelManager;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Horizon\Horizon;
use Laravel\Passport\Passport;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\Provider as MicrosoftProvider;
use Spatie\Activitylog\Models\Activity as SpatieActivity;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

final class CorePanelServiceProvider extends PackageServiceProvider
{
    public function registeringPackage(): void
    {
        /** @var array<string, mixed> $corePanelConfig */
        $corePanelConfig = require __DIR__.'/../config/core-panel.php';
        $this->app['config']->set(
            'core-panel',
            array_replace_recursive($corePanelConfig, (array) $this->app['config']->get('core-panel', [])),
        );

        /** @var array<string, mixed> $accessConfig */
        $accessConfig = require __DIR__.'/../config/core-panel-access.php';
        $hostAccess = (array) $this->app['config']->get('core-panel-access', []);
        $legacyRoutes = [
            'core-panel.forms.submissions.export' => 'users.view',
            'core-panel.user-groups.import' => 'user-groups.create',
            'core-panel.user-groups.preview' => 'user-groups.create',
            'core-panel.user-groups.permissions.update' => 'user-groups.update',
        ];
        $hostRoutes = (array) ($hostAccess['route_permissions'] ?? []);
        $publishedRoutes = array_diff_key((array) $accessConfig['route_permissions'], array_flip([
            'core-panel.files.index',
            'core-panel.settings.index',
            'core-panel.users.index',
        ]));
        if (array_diff_key($publishedRoutes, $hostRoutes) === []) {
            $hostAccess['route_permissions'] = array_diff_assoc($hostRoutes, $legacyRoutes);
        }
        $this->app['config']->set('core-panel-access', array_replace_recursive($accessConfig, $hostAccess));
        HostActionOverrides::apply($this->app['config'], base_path());

        $this->app->bind(LocaleResolver::class, RequestLocaleResolver::class);
        $this->app->bindIf(HorizonAccess::class, DefaultHorizonAccess::class);
        $this->app->bind(PresenceCacheKeyResolver::class, DefaultPresenceCacheKeyResolver::class);
        $this->app->bindIf(SystemUpdateSettingsAccess::class, AllowSystemUpdateSettingsAccess::class);
        $this->app->scoped(DatabaseBackupCloudUploader::class, NullDatabaseBackupCloudUploader::class);
        $this->app->bind(SettingsLogoUrlGenerator::class, AssetSettingsLogoUrlGenerator::class);
        $this->app->register(CorePanelFortifyServiceProvider::class);
        $this->app->scoped(CorePanelConfig::class, static fn ($app): CorePanelConfig => CorePanelConfig::fromRepository($app['config']));
        $this->app->scoped(ActivityLogService::class);
        $this->app->scoped(AuthenticationLogRecorder::class);
        $this->app->scoped(ApiResponseFactory::class);
        $this->app->scoped(AppServiceProviderMerger::class);
        $this->app->scoped(BackupManager::class);
        $this->app->scoped(DatabaseBackupCloudBackupService::class);
        $this->app->scoped(DatabaseBackupEncryptor::class);
        $this->app->scoped(DatabaseBackupRestoreService::class);
        $this->app->scoped(DatabaseBackupRestoreStatus::class);
        $this->app->scoped(DatabaseBackupSettings::class);
        $this->app->scoped(DatabaseBackupSqlExportService::class);
        $this->app->scoped(DatabaseBackupService::class);
        $this->app->scoped(RunAutomaticDatabaseBackupAction::class);
        $this->app->scoped(TimestampTzConverter::class);
        $this->app->scoped(CorePanelInstallerInterface::class, CorePanelInstaller::class);
        $this->app->scoped(FileModelManager::class);
        $this->app->scoped(FormModelManager::class);
        $this->app->scoped(FormSubmissionValidator::class);
        $this->app->scoped(CorePanelGenerator::class);
        $this->app->scoped(HostMigrationExecutor::class);
        $this->app->scoped(ManagedMigrationScaffoldMigrator::class);
        $this->app->scoped(ListBrowserSessions::class);
        $this->app->scoped(MediaService::class);
        $this->app->singleton(AvatarMediaRollbackBatch::class);
        $this->app->scoped(RunAutomaticSystemUpdateAction::class);
        $this->app->scoped(ApplicationHealthUrl::class);
        $this->app->scoped(SystemUpdateSettings::class);
        $this->app->scoped(SystemUpdateSettingsPayload::class);
        $this->app->scoped(CorePanelAccess::class);
        $this->app->scoped(PermissionService::class);
        $this->app->scoped(RoutePermissionResolver::class);
        $this->app->scoped(PublishedAssetManifest::class);
        $this->app->scoped(CorePanelPublisher::class);
        $this->app->scoped(VendorFirstAssetMigrator::class);
        $this->app->scoped(QueryBuilderAdapter::class);
        $this->app->scoped(RevokeBrowserSession::class);
        $this->app->scoped(SecurityHeaderConfig::class);
        $this->app->singleton(CorePanelSchedule::class);
        $this->app->singleton(RuntimeMailSettings::class);
        $this->app->scoped(SocialAccountStore::class);
        $this->app->scoped(SocialiteProviderRegistry::class);
        $this->app->scoped(SocialUserManager::class);
        $this->app->scoped(SettingsRepository::class);
        $this->app->scoped(TranslationService::class);
        $this->app->scoped(UserGroupModelManager::class);
        $this->app->scoped(UserModelManager::class);
    }

    public function configurePackage(Package $package): void
    {
        $package
            ->name('core-panel')
            ->hasConfigFile()
            ->hasTranslations()
            ->hasViews('core-panel')
            ->hasRoutes('api')
            ->hasCommands([
                AssignSuperAdminCommand::class,
                DispatchPendingNotificationsCommand::class,
                CleanActivityLogsCommand::class,
                ConvertTimestampsToTimestamptzCommand::class,
                ConvertMySqlDatetimesCommand::class,
                InstallCommand::class,
                MakeActionCommand::class,
                MakeCrudCommand::class,
                RunAutomaticDatabaseBackupCommand::class,
                MakeDomainCommand::class,
                MakeDtoCommand::class,
                MakeFormCommand::class,
                MakeTableCommand::class,
                PublishCommand::class,
                RunAutomaticSystemUpdateCommand::class,
                SyncEnvironmentCommand::class,
                SyncAccessCommand::class,
                UpdateCommand::class,
                VendorFirstCleanupCommand::class,
            ]);
    }

    public function bootingPackage(): void
    {
        // Published configurations without a scan mode relied on Classic in L5-Swagger 11.
        $swaggerScanMode = 'l5-swagger.defaults.scanOptions.mode';
        if (! config($swaggerScanMode)) {
            config()->set($swaggerScanMode, 'classic');
        }

        config()->set('core-panel.runtime_timezone', config('core-panel.runtime_timezone', config('app.timezone', 'UTC')));
        config()->set('app.timezone', 'UTC');
        date_default_timezone_set('UTC');

        $this->app['events']->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
            PostgresDateTimeGrammar::apply($event->connection);
        });
        $this->app['events']->listen(TransactionRolledBack::class, static function (TransactionRolledBack $event): void {
            app(AvatarMediaRollbackBatch::class)->flush($event->connection);
        });
        foreach ($this->app['db']->getConnections() as $connection) {
            PostgresDateTimeGrammar::apply($connection);
        }
        if (in_array(config('activitylog.activity_model'), [null, SpatieActivity::class], true)) {
            config()->set('activitylog.activity_model', Activity::class);
        }

        $this->app->booted(function (): void {
            Event::listen(JobProcessing::class, function ($event): void {
                app(RuntimeMailSettings::class)->begin($event->job);
            });
            foreach ([JobProcessed::class, JobExceptionOccurred::class, JobFailed::class] as $eventClass) {
                Event::listen($eventClass, function ($event): void {
                    app(RuntimeMailSettings::class)->end($event->job);
                });
            }
        });

        $router = $this->app['router'];

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(lang_path('vendor/core-panel'), null);
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', null);

        if ($this->shouldLoadFallbackWebRoutes()) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }

        Gate::after(static function (mixed $user, string $ability, mixed $result, array $arguments): ?bool {
            if ($result !== null || ! $user instanceof Authenticatable) {
                return null;
            }

            if ($arguments !== [] && (count($arguments) !== 1 || ! is_string($arguments[0]) || class_exists($arguments[0]))) {
                return null;
            }

            if (app(GroupPermissionService::class)->allows($user, $ability, $arguments[0] ?? null)) {
                return true;
            }

            $grants = CorePanelPermissions::impliedBy($ability);

            return $grants !== [] && Gate::forUser($user)->any($grants, $arguments) ? true : null;
        });

        Gate::policy(ManagedFile::class, FilePolicy::class);
        Gate::policy(Form::class, FormPolicy::class);
        $this->configureMediaLibrary();
        $this->configureHorizon();
        $this->configurePassport();
        $this->configureAuthNotificationMail();
        $this->configureSocialiteProviders();
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->app->make(CorePanelSchedule::class)->register($schedule);
        });
        $roleModel = config('permission.models.role');
        $userGroupModel = config('core-panel.user_group_model');
        $userModel = config('core-panel.user_model');

        if (is_string($roleModel) && class_exists($roleModel)) {
            Gate::policy($roleModel, RolePolicy::class);
        }

        if (is_string($userModel) && class_exists($userModel)) {
            Gate::policy($userModel, UserPolicy::class);
        }

        if (is_string($userGroupModel) && class_exists($userGroupModel)) {
            Gate::policy($userGroupModel, UserGroupPolicy::class);
        }

        $router->aliasMiddleware('core-panel.runtime-settings', ApplyCorePanelRuntimeSettings::class);
        $router->aliasMiddleware('core-panel.api-docs', EnsureApiDocsAccess::class);
        $router->aliasMiddleware('check.permission', CheckPermission::class);
        $router->aliasMiddleware('core-panel.verified', EnsureCorePanelEmailIsVerified::class);
        $router->aliasMiddleware('core-panel.resolve-locale', ResolveCorePanelLocale::class);
        $router->aliasMiddleware('core-panel.security-headers', SecurityHeaders::class);
        $router->aliasMiddleware('core-panel.share-locale', ShareLocaleDataWithInertia::class);
        $router->aliasMiddleware('core-panel.presence', TrackUserPresence::class);

        Event::listen(Login::class, function (Login $event): void {
            app(AuthenticationLogRecorder::class)->recordSuccessfulLogin($event);
            if ($event->guard === config('auth.defaults.guard', 'web') && $event->user instanceof Model) {
                try {
                    app(PersonalNotifications::class)->sendLogin($event);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        });

        Event::listen(Failed::class, function (Failed $event): void {
            app(AuthenticationLogRecorder::class)->recordFailedLogin($event);
        });

        Event::listen(Logout::class, function (Logout $event): void {
            app(AuthenticationLogRecorder::class)->recordLogout($event);
        });

        $this->publishes([
            __DIR__.'/../resources/lang' => lang_path('vendor/core-panel'),
        ], PublishTag::Lang->value);

        $this->publishes([
            __DIR__.'/../config/core-panel.php' => config_path('core-panel.php'),
            __DIR__.'/../config/core-panel-access.php' => config_path('core-panel-access.php'),
        ], PublishTag::Config->value);

        $this->publishes([
            __DIR__.'/../resources/js/assets' => resource_path('js/assets'),
            __DIR__.'/../resources/js/components' => resource_path('js/components'),
            __DIR__.'/../resources/js/composables' => resource_path('js/composables'),
            __DIR__.'/../resources/js/layouts' => resource_path('js/layouts'),
            __DIR__.'/../resources/js/plugins' => resource_path('js/plugins'),
            __DIR__.'/../resources/js/support' => resource_path('js/support'),
            __DIR__.'/../resources/js/types' => resource_path('js/types'),
        ], PublishTag::Components->value);

        $this->publishes([
            __DIR__.'/../resources/js/theme/core-panel' => resource_path('js/theme/core-panel'),
        ], PublishTag::Theme->value);

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/core-panel'),
        ], PublishTag::Views->value);
    }

    private function configureMediaLibrary(): void
    {
        if (! class_exists(Media::class)) {
            return;
        }

        config()->set('media-library.disk_name', (string) config('core-panel.files.disk', 'public'));
        config()->set('media-library.media_model', Media::class);
        config()->set('media-library.path_generator', CorePanelMediaPathGenerator::class);

        $this->app['events']->listen('eloquent.saving: *', static function (string $event, array $payload): void {
            $media = $payload[0] ?? null;
            if ($media instanceof SpatieMedia && app()->bound(DeferredAvatarFileRemover::class)) {
                app(DeferredAvatarFileRemover::class)->trackSaving($media);
            }
        });
        $this->app['events']->listen('eloquent.saved: *', static function (string $event, array $payload): void {
            $media = $payload[0] ?? null;
            if ($media instanceof SpatieMedia && app()->bound(DeferredAvatarFileRemover::class)) {
                app(DeferredAvatarFileRemover::class)->trackSaved($media);
            }
        });
        $this->app['events']->listen('eloquent.created: *', static function (string $event, array $payload): void {
            $media = $payload[0] ?? null;
            if ($media instanceof SpatieMedia && app()->bound(DeferredAvatarFileRemover::class)) {
                app(DeferredAvatarFileRemover::class)->trackCreated($media);
            }
        });

        if (class_exists(PathGeneratorFactory::class)) {
            PathGeneratorFactory::setCustomPathGenerators(ManagedFile::class, CorePanelMediaPathGenerator::class);
        }
    }

    private function shouldLoadFallbackWebRoutes(): bool
    {
        return ! file_exists(base_path('routes/central.php'));
    }

    private function configureHorizon(): void
    {
        if (! (bool) config('core-panel.horizon.enabled', true) || ! class_exists(Horizon::class)) {
            return;
        }

        if ($this->app->runningInConsole() && (bool) config('core-panel.horizon.fair_worker', false)) {
            if (! $this->app->make(FairQueuePopper::class)->register()) {
                Log::warning('Fair Horizon queue polling is disabled because the redis queue connection is not non-blocking. Standard worker polling remains active.');
            }
        }

        $this->app->booted(static function (): void {
            $gate = Gate::getFacadeRoot();

            if (method_exists($gate, 'has') && ! $gate->has('viewHorizon')) {
                Gate::define('viewHorizon', static fn ($user): bool => app(HorizonAccess::class)->allows($user));
            }
        });

        Horizon::auth(static function ($request): bool {
            return app()->environment('local') || Gate::forUser($request->user())->allows('viewHorizon');
        });

        $slackWebhook = config('core-panel.horizon.slack.webhook_url');
        $slackChannel = config('core-panel.horizon.slack.channel');

        if (is_string($slackWebhook) && $slackWebhook !== '' && is_string($slackChannel) && $slackChannel !== '') {
            Horizon::routeSlackNotificationsTo($slackWebhook, $slackChannel);
        }
    }

    private function configurePassport(): void
    {
        if (! class_exists(Passport::class)) {
            return;
        }

        config()->set('auth.guards.api', [
            'driver' => 'passport',
            'provider' => 'users',
        ]);

        Passport::useClientModel(OAuthClient::class);
        Passport::useTokenModel(ApiToken::class);
        Passport::tokensCan($this->passportScopes());
        Passport::tokensExpireIn(now()->addMinutes((int) config('core-panel.auth.passport.token_ttl_minutes', 15)));
        Passport::refreshTokensExpireIn(now()->addDays((int) config('core-panel.auth.passport.refresh_token_ttl_days', 30)));
        Passport::personalAccessTokensExpireIn(now()->addDays((int) config('core-panel.auth.passport.personal_access_token_ttl_days', 180)));
    }

    private function configureAuthNotificationMail(): void
    {
        ResetPassword::toMailUsing(function (CanResetPassword $notifiable, string $token): MailMessage {
            $callback = ResetPassword::$createUrlCallback;

            $url = $callback !== null
                ? $callback($notifiable, $token)
                : url(route('password.reset', [
                    'token' => $token,
                    'email' => $notifiable->getEmailForPasswordReset(),
                ], false));

            return $this->buildAuthNotificationMailMessage(
                subject: __('account-mail.reset_password.subject'),
                actionText: __('account-mail.reset_password.action'),
                actionUrl: $url,
                introLines: [
                    __('account-mail.reset_password.intro'),
                ],
                outroLines: [
                    __('account-mail.reset_password.expiry', [
                        'count' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
                    ]),
                    __('account-mail.reset_password.outro'),
                ],
            );
        });

        VerifyEmail::toMailUsing(function (MustVerifyEmail $notifiable, string $url): MailMessage {
            return $this->buildAuthNotificationMailMessage(
                subject: __('account-mail.verify_email.subject'),
                actionText: __('account-mail.verify_email.action'),
                actionUrl: $url,
                introLines: [
                    __('account-mail.verify_email.intro'),
                ],
                outroLines: [
                    __('account-mail.verify_email.outro'),
                ],
            );
        });
    }

    /**
     * @param  list<string>  $introLines
     * @param  list<string>  $outroLines
     */
    private function buildAuthNotificationMailMessage(
        string $subject,
        string $actionText,
        string $actionUrl,
        array $introLines,
        array $outroLines,
    ): MailMessage {
        return (new MailMessage)
            ->subject($subject)
            ->greeting(__('account-mail.greeting'))
            ->lines($introLines)
            ->action($actionText, $actionUrl)
            ->lines($outroLines)
            ->salutation(__('account-mail.salutation'))
            ->view('core-panel::emails.notifications.default-html', [
                'appName' => (string) config('app.name'),
                'footer' => __('account-mail.footer'),
                'subcopy' => __('account-mail.subcopy', ['actionText' => $actionText]),
            ])
            ->text('core-panel::emails.notifications.default-text', [
                'appName' => (string) config('app.name'),
                'footer' => __('account-mail.footer'),
                'subcopy' => __('account-mail.subcopy', ['actionText' => $actionText]),
            ]);
    }

    private function configureSocialiteProviders(): void
    {
        $this->app->afterResolving(SocialiteFactory::class, function (mixed $socialite): void {
            $socialite->extend('oidc', function ($app) use ($socialite): OidcProvider {
                /** @var array<string, mixed> $config */
                $config = (array) $app['config']->get('services.oidc', []);

                return $socialite->buildProvider(OidcProvider::class, $config)
                    ->configure(
                        (string) ($config['issuer'] ?? ''),
                        (array) ($config['claims'] ?? []),
                    );
            });
        });

        if (! class_exists(SocialiteWasCalled::class) || ! class_exists(MicrosoftProvider::class)) {
            return;
        }

        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('microsoft', MicrosoftProvider::class);
        });
    }

    /**
     * @return array<string, string>
     */
    private function passportScopes(): array
    {
        return collect(ApiTokenAbilityOptions::options())
            ->mapWithKeys(static fn (array $ability): array => [
                (string) $ability['value'] => (string) $ability['label'],
            ])
            ->merge(
                collect(CorePanelPermissions::defaults())
                    ->mapWithKeys(static fn (string $scope): array => [
                        $scope => __('page-roles.permissions.'.$scope),
                    ]),
            )
            ->all();
    }
}
