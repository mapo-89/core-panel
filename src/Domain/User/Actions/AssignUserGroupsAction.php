<?php

declare(strict_types=1);

namespace CorePanel\Domain\User\Actions;

use CorePanel\Support\UserGroups\GroupPermissionService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

final class AssignUserGroupsAction
{
    /**
     * @param  list<string|int>  $userGroupIds
     */
    public function execute(Model $user, array $userGroupIds, ?Authenticatable $actor = null): void
    {
        if (! method_exists($user, 'userGroups')) {
            return;
        }

        $relation = $user->userGroups();

        if (! method_exists($relation, 'sync')) {
            return;
        }

        if ($actor !== null) {
            app(GroupPermissionService::class)->authorizeMembershipChanges($actor, $user, $userGroupIds);
        }
        $relation->sync($userGroupIds);
    }
}
