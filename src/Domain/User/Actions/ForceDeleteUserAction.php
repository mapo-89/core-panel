<?php

declare(strict_types=1);

namespace CorePanel\Domain\User\Actions;

use CorePanel\Support\Notifications\PersonalNotifications;
use CorePanel\Support\Users\UserModelManager;
use Illuminate\Database\Eloquent\Model;

final readonly class ForceDeleteUserAction
{
    public function __construct(private UserModelManager $users) {}

    public function execute(Model $user): void
    {
        $user->getConnection()->transaction(function () use ($user): void {
            $deleted = $this->users->supportsSoftDeletes() ? $user->forceDelete() : $user->delete();
            if ($deleted) {
                app(PersonalNotifications::class)->deleteForUser($user);
            }
        });
    }
}
