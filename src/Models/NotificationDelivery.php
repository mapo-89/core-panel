<?php

declare(strict_types=1);

namespace CorePanel\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $status
 * @property string $channel
 * @property array<string, mixed> $payload
 * @property string|null $last_error
 */
final class NotificationDelivery extends Model
{
    use HasUuids;

    protected $table = 'core_panel_notification_deliveries';

    protected $guarded = ['id'];

    protected $hidden = ['payload', 'deduplication_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'sent_at' => 'datetime'];
    }
}
