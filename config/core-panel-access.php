<?php

declare(strict_types=1);

return [

    'resources' => [
        'dashboard' => ['view'],
        'users' => null,
        'user-groups' => null,
        'roles' => ['create', 'view', 'update', 'delete'],
        'activity-logs' => ['view'],
        'authentication-logs' => ['view'],
        'settings' => ['view', 'update'],
        'api-routes' => ['view'],
        'files' => ['create', 'view', 'update', 'delete'],
        'database-backups' => ['create', 'view', 'update', 'restore', 'delete'],
        'system-updates' => ['view', 'update'],
    ],

    'sub_resources' => [
        // 'users' => [
        //     'student' => ['create', 'view', 'update', 'delete'],
        // ],
    ],

    'custom_permissions' => [
        'api-docs.view',
        'users.reinvite',
        'horizon.view',
        'form_submissions_export' => 'forms.export-submissions',
        'user_group_permission_management' => 'user-groups.manage-permissions',
        'legacy_file_upload' => 'files.upload',
    ],

    'permission_groups' => [
        'users' => ['users', 'user-groups', 'roles'],
        'system' => ['settings', 'files', 'activity-logs', 'authentication-logs', 'database-backups', 'system-updates'],
        'developer' => ['api-routes', 'api-docs'],
    ],

    'role_groups' => [
        'super-admin' => 'system',
        'admin' => 'system',
        'user' => 'system',
    ],

    'role_permissions' => [
        'super-admin' => '*',
        'admin' => [
            'users.create', 'users.view', 'users.update', 'users.delete',
            'user-groups.create', 'user-groups.view', 'user-groups.update', 'user-groups.delete',
            'users.reinvite',
            'horizon.view',
            'roles.view',
            'dashboard.view',
            'activity-logs.view',
            'authentication-logs.view',
            'files.create', 'files.view', 'files.update', 'files.delete',
            'database-backups.create', 'database-backups.view', 'database-backups.update', 'database-backups.restore', 'database-backups.delete',
            'system-updates.view', 'system-updates.update',
            'forms.export-submissions',
        ],
        'user' => [
            'dashboard.view',
        ],
    ],

    'ignored_route_names' => [
        'core-panel.dashboard',
    ],

    'route_permissions' => [
        'core-panel.activity.index' => null,
        'core-panel.activity.show' => 'activity-logs.view',
        'core-panel.administration.index' => null,
        'core-panel.authentication-logs.index' => null,
        'core-panel.authentication-logs.show' => 'authentication-logs.view',
        'core-panel.database-backups.destroy' => 'database-backups.delete',
        'core-panel.database-backups.download' => 'database-backups.view',
        'core-panel.database-backups.download-sql' => 'database-backups.view',
        'core-panel.database-backups.emergency-kit' => 'database-backups.update',
        'core-panel.database-backups.import' => 'database-backups.create',
        'core-panel.database-backups.restore' => 'database-backups.restore',
        'core-panel.database-backups.restore.status' => 'database-backups.restore',
        'core-panel.database-backups.settings.update' => 'database-backups.update',
        'core-panel.developer.index' => null,
        'core-panel.logs.index' => null,
        'core-panel.files.download' => 'files.view',
        'core-panel.files.index' => null,
        'core-panel.files.store' => 'files.create',
        'core-panel.forms.submissions.attachment' => 'forms.view',
        'core-panel.forms.submissions.export' => 'forms.export-submissions',
        'core-panel.log-files.entries' => null,
        'core-panel.log-files.index' => null,
        'core-panel.roles.permissions.sync' => 'roles.update',
        'core-panel.roles.resync' => 'roles.update',
        'core-panel.settings.index' => null,
        'core-panel.settings.logo.destroy' => 'settings.update',
        'core-panel.settings.logo.store' => 'settings.update',
        'core-panel.settings.oidc-logo.store' => 'settings.update',
        'core-panel.system-updates.check' => 'system-updates.update',
        'core-panel.system-updates.status' => 'system-updates.view',
        'core-panel.system-updates.settings.update' => 'system-updates.update',
        'core-panel.system-updates.update' => 'system-updates.update',
        'core-panel.user-groups.import' => 'user-groups.import',
        'core-panel.user-groups.permissions.update' => null,
        'core-panel.user-groups.preview' => 'user-groups.import',
        'core-panel.users.avatar.destroy' => 'users.update',
        'core-panel.users.avatar.store' => 'users.update',
        'core-panel.users.force-delete' => 'users.delete',
        'core-panel.users.index' => null,
        'core-panel.users.roles.assign' => 'roles.update',
        'core-panel.users.sessions.destroy' => 'users.update',
    ],

    'roles' => [
        'super-admin' => [
            'group' => 'system',
            'permissions' => '*',
            'protected' => true,
        ],
        'admin' => [
            'group' => 'system',
            'permissions' => [
                'users.view', 'users.create', 'users.update', 'users.delete',
                'user-groups.view', 'user-groups.create', 'user-groups.update', 'user-groups.delete',
                'roles.view', 'roles.update',
                'settings.view', 'settings.update',
                'activity-logs.view', 'authentication-logs.view',
                'horizon.view',
                'files.view', 'files.upload', 'files.delete',
                'database-backups.create', 'database-backups.view', 'database-backups.update', 'database-backups.restore', 'database-backups.delete',
                'system-updates.view', 'system-updates.update',
                'forms.view', 'forms.create', 'forms.update', 'forms.delete',
                'api.tokens.view', 'api.tokens.create', 'api.tokens.delete',
                'oauth.clients.view', 'oauth.clients.create', 'oauth.clients.update', 'oauth.clients.delete',
                'forms.export-submissions',
            ],
            'protected' => true,
        ],
        'user' => [
            'group' => 'workspace',
            'permissions' => [
                'forms.view',
                'files.view',
            ],
            'protected' => true,
        ],
    ],
];
