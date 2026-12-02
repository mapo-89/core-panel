<?php

declare(strict_types=1);

namespace CorePanel\Domain\User\Actions;

use CorePanel\Support\Notifications\PersonalNotifications;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class DeleteUserAction
{
    public function execute(Model $user): void
    {
        $user->getConnection()->transaction(function () use ($user): void {
            if ($user->delete() && ! in_array(SoftDeletes::class, class_uses_recursive($user), true)) {
                app(PersonalNotifications::class)->deleteForUser($user);
            }
        });
    }
}
