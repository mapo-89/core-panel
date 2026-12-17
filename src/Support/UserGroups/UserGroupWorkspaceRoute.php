<?php

declare(strict_types=1);

namespace CorePanel\Support\UserGroups;

use Illuminate\Http\Request;

class UserGroupWorkspaceRoute
{
    public function name(Request $request): string
    {
        abort_unless($request->routeIs('core-panel.user-groups.index'), 404);

        return 'core-panel.users.index';
    }
}
