<?php

declare(strict_types=1);

namespace CorePanel\Support\Notifications;

use CorePanel\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\Crypt;

final class NotificationSettings
{
    public function __construct(private SettingsRepository $settings) {}

    /** @return array<string, mixed> */
    public function values(): array
    {
        return $this->settings->getGroup('notifications') + [
            'gotify_enabled' => false, 'gotify_url' => '', 'gotify_token' => '',
            'in_app_enabled' => true, 'mail_enabled' => false, 'mail_recipients' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $values = $this->values();
        $values['has_gotify_token'] = filled($values['gotify_token']);
        unset($values['gotify_token']);

        return $values;
    }

    public function token(): string
    {
        $value = $this->values()['gotify_token'];

        return filled($value) ? Crypt::decryptString($value) : '';
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        $payload = [];
        foreach (array_intersect(['in_app_enabled', 'gotify_enabled', 'gotify_url', 'mail_enabled', 'mail_recipients'], array_keys($values)) as $key) {
            $payload[$key] = ['value' => $values[$key], 'type' => match ($key) {
                'in_app_enabled', 'gotify_enabled', 'mail_enabled' => 'boolean',
                'mail_recipients' => 'array',
                default => 'string',
            }];
        }
        if ($values['clear_gotify_token'] ?? false) {
            $payload['gotify_token'] = ['value' => '', 'type' => 'string'];
        } elseif (filled($values['gotify_token'] ?? null)) {
            $payload['gotify_token'] = ['value' => Crypt::encryptString($values['gotify_token']), 'type' => 'string'];
        }
        $this->settings->updateGroup('notifications', $payload);
    }
}
