<?php

declare(strict_types=1);

namespace CorePanel\Support\Permissions;

final class CorePanelPermissions
{
    public const MANAGE_USER_GROUP_PERMISSIONS = 'user-groups.manage-permissions';

    private const IMPLIED_BY = [
        'files.create' => ['files.upload'],
        'roles.view' => ['roles.update'],
        'system-updates.view' => ['system-updates.update'],
        'user-groups.view' => ['user-groups.update', 'user-groups.import', self::MANAGE_USER_GROUP_PERMISSIONS],
    ];

    /** @return list<string> */
    public static function impliedBy(string $permission): array
    {
        return self::IMPLIED_BY[$permission] ?? [];
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function withImpliedPermissions(array $permissions): array
    {
        foreach (self::IMPLIED_BY as $permission => $grants) {
            if (array_intersect($grants, $permissions) !== [] && ! in_array($permission, $permissions, true)) {
                $permissions[] = $permission;
            }
        }

        return $permissions;
    }

    /**
     * @return list<string>
     */
    public static function defaults(): array
    {
        return app(CorePanelAccess::class)->managedPermissions();
    }
}
