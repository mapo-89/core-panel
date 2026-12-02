<?php

declare(strict_types=1);

namespace CorePanel\Support\Mail;

use CorePanel\Models\Setting;
use CorePanel\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

final class MailServerSettings
{
    public function __construct(private SettingsRepository $settings) {}

    /** @return array<string, mixed> */
    public function values(): array
    {
        $stored = Schema::hasTable('settings')
            ? Setting::query()->where('group', 'mail_server')->pluck('value_json', 'key')->all() : [];

        unset($stored['enabled']);

        return ['configured' => filled($stored['host'] ?? null) && filled($stored['from_address'] ?? null)] + $stored + [
            'host' => config('mail.mailers.smtp.host', ''),
            'port' => config('mail.mailers.smtp.port', 587),
            'encryption' => config('mail.mailers.smtp.scheme') === 'smtps' ? 'tls' : 'starttls',
            'username' => config('mail.mailers.smtp.username') ?? '',
            'password' => '',
            'from_address' => config('mail.from.address', ''),
            'from_name' => config('mail.from.name', ''),
        ];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $values = $this->values();
        $values['has_password'] = filled($values['password']) ? filled(Crypt::decryptString($values['password'])) : filled(config('mail.mailers.smtp.password'));
        unset($values['password']);

        return $values;
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        $payload = [];
        foreach (['host', 'port', 'encryption', 'username', 'from_address', 'from_name'] as $key) {
            $payload[$key] = ['value' => $values[$key] ?? null, 'type' => match ($key) {
                'port' => 'integer', default => 'string',
            }];
        }
        if ($values['clear_password'] ?? false) {
            // An encrypted empty value explicitly overrides an environment password.
            $payload['password'] = ['value' => Crypt::encryptString(''), 'type' => 'string'];
        } elseif (filled($values['password'] ?? null)) {
            $payload['password'] = ['value' => Crypt::encryptString($values['password']), 'type' => 'string'];
        }
        $this->settings->updateGroup('mail_server', $payload);
    }

    /** @return array<string, mixed>|null */
    public function smtp(): ?array
    {
        $values = $this->values();
        if (! $values['configured']) {
            return null;
        }

        return [
            'transport' => 'smtp',
            'scheme' => $values['encryption'] === 'tls' ? 'smtps' : 'smtp',
            'host' => $values['host'], 'port' => (int) $values['port'],
            'username' => $values['username'] ?: null,
            'password' => filled($values['password']) ? Crypt::decryptString($values['password']) : config('mail.mailers.smtp.password'),
            'auto_tls' => $values['encryption'] !== 'none',
            'require_tls' => $values['encryption'] === 'starttls',
            'timeout' => 10,
        ];
    }
}
