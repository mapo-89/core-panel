<?php

declare(strict_types=1);

namespace CorePanel\Jobs;

use CorePanel\Models\NotificationDelivery;
use CorePanel\Support\Mail\MailServerSettings;
use CorePanel\Support\Mail\RuntimeMailSettings;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Notifications\OperationalMailNotification;
use CorePanel\Support\Notifications\PersonalNotifications;
use CorePanel\Support\Users\UserModelManager;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

final class SendOperationalNotification implements ShouldBeEncrypted, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 900;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public string $deliveryId) {}

    public function uniqueId(): string
    {
        return $this->deliveryId;
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('core-panel-notification:'.$this->deliveryId))->releaseAfter(10)->expireAfter(60)];
    }

    public function handle(NotificationSettings $settings): void
    {
        $delivery = NotificationDelivery::findOrFail($this->deliveryId);
        if ($delivery->status !== 'queued') {
            return;
        }
        $values = $settings->values();
        $payload = $delivery->payload;
        $mailTest = isset($payload['mailServerTestRecipient']) && $delivery->channel === 'mail';
        if (($mailTest && ! app(MailServerSettings::class)->values()['configured'])
            || (! $mailTest && ! $values[$delivery->channel.'_enabled'])) {
            $delivery->update(['status' => 'cancelled']);

            return;
        }
        $payload = $delivery->payload;
        $personalRecipient = null;
        if (isset($payload['personalUserId'])) {
            $user = app(UserModelManager::class)->query()->whereKey((string) $payload['personalUserId'])->first();
            $preferences = app(PersonalNotifications::class);
            if (! $user || ! $preferences->channels()['mail'] || ! ($preferences->preferences($user)[$payload['personalEvent']]['mail'] ?? false) || ! filter_var($user->getAttribute('email'), FILTER_VALIDATE_EMAIL)) {
                $delivery->update(['status' => 'cancelled']);

                return;
            }
            $personalRecipient = [$user->getAttribute('email')];
        }
        $error = $delivery->channel === 'gotify' ? 'Gotify connection failed.' : 'Mail transport failed.';
        try {
            if ($delivery->channel === 'gotify') {
                $response = Http::withHeaders(['X-Gotify-Key' => $settings->token()])->acceptJson()
                    ->withoutRedirecting()->connectTimeout(3)->timeout(10)
                    ->post(rtrim($values['gotify_url'], '/').'/message', [
                        'title' => $payload['title'],
                        'message' => $payload['message'].($payload['url'] !== null ? "\n\n".$payload['url'] : ''),
                        'priority' => match ($payload['level']) {
                            'error' => 8, 'warning' => 5, default => 2
                        },
                    ]);
                if (! $response->successful()) {
                    $error = 'Gotify: HTTP '.$response->status().'.';
                    throw new RuntimeException($error);
                }
            } else {
                app(RuntimeMailSettings::class)->run(fn () => Notification::route('mail', $personalRecipient ?? ($mailTest ? [$payload['mailServerTestRecipient']] : $values['mail_recipients']))->notifyNow(
                    (new OperationalMailNotification($payload))->locale($payload['locale']),
                ));
            }
            $delivery->update(['status' => 'sent', 'sent_at' => now(), 'last_error' => null]);
        } catch (Throwable) {
            $delivery->update(['last_error' => $error]);
            throw new RuntimeException('Operational notification delivery failed ('.$delivery->channel.').');
        }
    }

    public function failed(?Throwable $exception): void
    {
        $delivery = NotificationDelivery::query()->whereKey($this->deliveryId)->where('status', 'queued')->first();
        $delivery?->update(['status' => 'failed', 'last_error' => $delivery->last_error ?? 'Delivery failed after retries.']);
    }
}
