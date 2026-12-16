<?php

declare(strict_types=1);

namespace CorePanel\Support\Notifications;

use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use CorePanel\Models\PersonalNotification;
use CorePanel\Support\Auth\KnownLoginBrowsers;
use CorePanel\Support\Auth\LoginEventContext;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class PersonalNotifications
{
    public const EVENTS = ['login', 'operational'];

    public function available(): bool
    {
        return Schema::hasTable('core_panel_notification_preferences') && Schema::hasTable('core_panel_personal_notifications');
    }

    /** @return array<string, array{in_app: bool, mail: bool, gotify: bool}> */
    public function preferences(Authenticatable $user): array
    {
        $stored = $this->storedPreferences($user);
        $preferences = [];

        foreach (self::EVENTS as $event) {
            $values = (array) ($stored[$event] ?? []);
            $preferences[$event] = [
                'in_app' => (bool) ($values['in_app'] ?? $event === 'operational'),
                'mail' => (bool) ($values['mail'] ?? false),
                'gotify' => (bool) ($values['gotify'] ?? false),
            ];
        }

        return $preferences;
    }

    /** @return array{in_app: bool, mail: bool, gotify: bool} */
    public function channels(): array
    {
        $settings = app(NotificationSettings::class)->values();
        $available = $this->available();

        return [
            'in_app' => $available && (bool) $settings['in_app_enabled'],
            'mail' => $available && (bool) $settings['mail_enabled'],
            'gotify' => $available && $this->enabledGotifyServer($settings) !== null,
        ];
    }

    public function gotifyServerUrl(): ?string
    {
        return $this->enabledGotifyServer(app(NotificationSettings::class)->values());
    }

    /** @return array{server_url: ?string, has_token: bool, configured: bool} */
    public function gotifyProfile(Authenticatable $user): array
    {
        $credentials = $this->gotifyCredentials($user);
        $server = $this->gotifyServerUrl();

        return [
            'server_url' => $server,
            'has_token' => $credentials !== null,
            'configured' => $server !== null && $credentials !== null && $credentials['server'] === $server,
        ];
    }

    public function gotifyToken(Authenticatable $user, string $server): ?string
    {
        $credentials = $this->gotifyCredentials($user);

        return $credentials !== null && $credentials['server'] === $server
            ? Crypt::decryptString($credentials['token'])
            : null;
    }

    /** @param array<string, array{in_app?: bool, mail?: bool, gotify?: bool}> $preferences */
    public function save(Authenticatable $user, array $preferences, ?string $gotifyToken = null, bool $clearGotifyToken = false, ?string $gotifyServer = null): void
    {
        DB::transaction(function () use ($user, $preferences, $gotifyToken, $clearGotifyToken, $gotifyServer): void {
            DB::table('core_panel_notification_preferences')->insertOrIgnore([
                'user_id' => (string) $user->getAuthIdentifier(),
                'preferences' => '{}',
            ]);

            $query = $this->preferencesQuery($user);
            $stored = $this->decodePreferences($query->lockForUpdate()->value('preferences'));

            foreach (self::EVENTS as $event) {
                $stored[$event] = array_replace((array) ($stored[$event] ?? []), $preferences[$event] ?? []);
            }

            if ($clearGotifyToken) {
                unset($stored['gotify_credentials']);
            } elseif ($gotifyServer !== null && $gotifyToken !== null && $gotifyToken !== '') {
                $stored['gotify_credentials'] = ['server' => $gotifyServer, 'token' => Crypt::encryptString($gotifyToken)];
            }

            $query->update(['preferences' => json_encode($stored, JSON_THROW_ON_ERROR)]);
        });
    }

    private function preferencesQuery(Authenticatable $user): Builder
    {
        return DB::table('core_panel_notification_preferences')->where('user_id', (string) $user->getAuthIdentifier());
    }

    /** @return array<string, mixed> */
    private function storedPreferences(Authenticatable $user): array
    {
        return $this->available()
            ? $this->decodePreferences($this->preferencesQuery($user)->value('preferences'))
            : [];
    }

    /** @return array<string, mixed> */
    private function decodePreferences(mixed $value): array
    {
        return is_string($value) ? (array) json_decode($value, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /** @param array<string, mixed> $settings */
    private function enabledGotifyServer(array $settings): ?string
    {
        $url = rtrim((string) $settings['gotify_url'], '/');

        return $settings['gotify_enabled'] && $url !== '' ? $url : null;
    }

    /** @return array{server: string, token: string}|null */
    private function gotifyCredentials(Authenticatable $user): ?array
    {
        $credentials = $this->storedPreferences($user)['gotify_credentials'] ?? null;

        if (! is_array($credentials)
            || ! is_string($credentials['server'] ?? null)
            || ! is_string($credentials['token'] ?? null)) {
            return null;
        }

        return ['server' => $credentials['server'], 'token' => $credentials['token']];
    }

    public function deleteForUser(Model $user): void
    {
        $connection = $user->getConnection();
        foreach (['core_panel_personal_notifications', 'core_panel_notification_preferences'] as $table) {
            if ($connection->getSchemaBuilder()->hasTable($table)) {
                $connection->table($table)->where('user_id', (string) $user->getKey())->delete();
            }
        }
    }

    public function sendLogin(Login $event): void
    {
        $request = request();

        if (! $request->hasSession()
            || $request->attributes->get(LoginEventContext::SUPPRESS_BROWSER_NOTIFICATION)
            || LoginEventContext::isRememberRestoration($event)
            || ! LoginEventContext::claim($request, $event, 'notification')
            || array_filter($this->preferences($event->user)['login']) === []) {
            return;
        }

        if (app(KnownLoginBrowsers::class)->remember($request, $event->user, $event->guard)) {
            $this->send($event->user, 'login', __('core-panel::notifications.login_title'), __('core-panel::notifications.login_message'));
        }
    }

    public function send(Authenticatable $user, string $event, string $title, string $message, bool $allowMail = true): void
    {
        if (! $this->available() || ! in_array($event, self::EVENTS, true)) {
            return;
        }
        $preferences = $this->preferences($user)[$event];
        $channels = $this->channels();
        $payload = ['title' => $title, 'message' => $message, 'level' => 'info', 'url' => null, 'locale' => app()->getLocale()];
        if ($channels['in_app'] && $preferences['in_app']) {
            PersonalNotification::create(['user_id' => (string) $user->getAuthIdentifier(), 'event' => $event, 'payload' => $payload]);
        }
        if ($allowMail && $channels['mail'] && $preferences['mail']) {
            $this->queueDelivery($user, $event, 'mail', $payload);
        }
        if ($channels['gotify'] && $preferences['gotify'] && $this->gotifyProfile($user)['configured']) {
            $this->queueDelivery($user, $event, 'gotify', $payload);
        }
    }

    /** @param array<string, mixed> $payload */
    private function queueDelivery(Authenticatable $user, string $event, string $channel, array $payload): void
    {
        $delivery = NotificationDelivery::create([
            'deduplication_key' => hash('sha256', (string) Str::uuid()),
            'channel' => $channel,
            'status' => 'queued',
            'payload' => $payload + ['personalUserId' => (string) $user->getAuthIdentifier(), 'personalEvent' => $event],
        ]);
        DB::afterCommit(function () use ($delivery): void {
            try {
                SendOperationalNotification::dispatch($delivery->getKey())->afterCommit();
            } catch (\Throwable $exception) {
                // The persisted delivery remains queued for scheduled recovery.
                report($exception);
            }
        });
    }
}
