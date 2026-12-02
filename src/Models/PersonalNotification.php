<?php

declare(strict_types=1);

namespace CorePanel\Models;

use CorePanel\Models\Concerns\PreservesDateTimeOffsets;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class PersonalNotification extends Model
{
    use HasUuids, PreservesDateTimeOffsets;

    protected $table = 'core_panel_personal_notifications';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'read_at' => 'datetime'];
    }
}
