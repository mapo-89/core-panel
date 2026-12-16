<?php

declare(strict_types=1);

namespace CorePanel\Support\Notifications;

use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class OperationsNotifier
{
    public function __construct(private NotificationSettings $settings) {}

    /** Deliver a user-specific operational message without broadcasting private data. */
    public function sendToUser(Authenticatable $user, string $title, string $message): void
    {
        app(PersonalNotifications::class)->send($user, 'operational', $title, $message);
    }

    /** Returns the number of newly queued channel deliveries. Use a stable, unique incident key per occurrence. */
    public function send(string $incidentKey, string $title, string $message, string $level = 'error', ?string $url = null, ?string $channel = null): int
    {
        return count($this->queue($incidentKey, $title, $message, $level, $url, $channel));
    }

    public function sendTest(Request $request, string $channel, string $title, string $message): ?string
    {
        return $this->queue('test:'.Str::uuid(), $title, $message, 'info', null, $channel, [
            'test_owner' => $this->testOwner($request),
        ])[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function testDelivery(Request $request, string $id): ?array
    {
        $delivery = NotificationDelivery::query()->find($id);
        $owner = $delivery?->payload['test_owner'] ?? null;

        if ($delivery === null || ! is_string($owner) || ! hash_equals($this->testOwner($request), $owner)) {
            return null;
        }

        return $delivery->only(['id', 'channel', 'status', 'last_error', 'created_at', 'sent_at']);
    }

    private function testOwner(Request $request): string
    {
        $connection = (new NotificationDelivery)->getConnection();

        return hash('sha256', implode('|', [
            $connection->getName(),
            $connection->getDatabaseName(),
            $request->session()->getId(),
            $request->user()?->getAuthIdentifier(),
        ]));
    }

    /**
     * @param  array<string, string>  $metadata
     * @return list<string>
     */
    private function queue(string $incidentKey, string $title, string $message, string $level, ?string $url, ?string $channel, array $metadata = []): array
    {
        if ($incidentKey === '' || trim($title) === '' || trim($message) === '' || mb_strlen($title) > 255
            || mb_strlen($message) > 10000 || ! in_array($level, ['info', 'warning', 'error'], true)
            || ($url !== null && (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)))
            || ($channel !== null && ! in_array($channel, ['gotify', 'mail'], true))) {
            throw new InvalidArgumentException('Invalid operational notification.');
        }
        $values = $this->settings->values();
        $ids = [];
        foreach (['gotify', 'mail'] as $target) {
            if (($channel !== null && $channel !== $target) || ! $values[$target.'_enabled']) {
                continue;
            }
            $delivery = NotificationDelivery::query()->firstOrCreate(
                ['deduplication_key' => hash('sha256', $incidentKey.'|'.$target)],
                ['channel' => $target, 'status' => 'queued', 'payload' => compact('title', 'message', 'level', 'url') + ['locale' => app()->getLocale()] + $metadata],
            );
            if ($delivery->wasRecentlyCreated) {
                $id = $delivery->getKey();
                DB::afterCommit(function () use ($id): void {
                    try {
                        SendOperationalNotification::dispatch($id)->afterCommit();
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                });
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }
}
