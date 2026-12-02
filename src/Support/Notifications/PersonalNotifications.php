<?php

declare(strict_types=1);

namespace CorePanel\Support\Notifications;

use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use CorePanel\Models\PersonalNotification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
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

    /** @return array<string, array{in_app: bool, mail: bool}> */
    public function preferences(Authenticatable $user): array
    {
        $stored = $this->available() ? DB::table('core_panel_notification_preferences')->where('user_id', (string) $user->getAuthIdentifier())->value('preferences') : null;

        return (is_string($stored) ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : []) + [
            'login' => ['in_app' => false, 'mail' => false],
            'operational' => ['in_app' => true, 'mail' => false],
        ];
    }

    /** @return array{in_app: bool, mail: bool} */
    public function channels(): array
    {
        $settings = app(NotificationSettings::class)->values();

        return ['in_app' => $this->available() && (bool) ($settings['in_app_enabled'] ?? true), 'mail' => $this->available() && (bool) $settings['mail_enabled']];
    }

    /** @param array<string, array{in_app: bool, mail: bool}> $preferences */
    public function save(Authenticatable $user, array $preferences): void
    {
        DB::table('core_panel_notification_preferences')->updateOrInsert(
            ['user_id' => (string) $user->getAuthIdentifier()],
            ['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)],
        );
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
            $delivery = NotificationDelivery::create([
                'deduplication_key' => hash('sha256', (string) Str::uuid()),
                'channel' => 'mail', 'status' => 'queued',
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
}
