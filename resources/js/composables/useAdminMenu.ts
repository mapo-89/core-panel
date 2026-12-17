import administration from '@/routes/core-panel/administration'
import developer from '@/routes/core-panel/developer'
import files from '@/routes/core-panel/files'
import logs from '@/routes/core-panel/logs'
import { usePage } from '@inertiajs/vue3'
import { computed } from 'vue'

import {
    useMenuBuilder,
    type MenuBuilderItem,
} from '@core-panel/composables/useMenuBuilder'

export function useAdminMenu() {
    const page = usePage<{
        adminNavigation?: { administrationPermissions?: string[] | null }
    }>()
    const items = computed<MenuBuilderItem[]>(() => [
        {
            href: '/dashboard',
            icon: 'dashboard',
            key: 'dashboard',
            label: 'navigation.dashboard',
            match: ['/dashboard'],
        },
        {
            key: 'system-section',
            label: 'navigation.system',
            section: true,
        },
        {
            href: files.index.url(),
            icon: 'files',
            key: 'files',
            label: 'navigation.files',
            match: ['/core-panel/files'],
            anyPermissions: ['files.view', 'files.create'],
        },
        {
            anyPermissions: page.props.adminNavigation
                ?.administrationPermissions ?? [
                'database-backups.view',
                'database-backups.create',
                'database-backups.update',
                'database-backups.restore',
                'database-backups.delete',
                'horizon.view',
                'system-updates.view',
            ],
            href: administration.index.url(),
            icon: 'wrench',
            key: 'administration',
            label: 'navigation.administration',
            match: [administration.index.url()],
        },
        {
            anyPermissions: ['activity-logs.view', 'authentication-logs.view'],
            href: logs.index.url(),
            icon: 'activity',
            key: 'logs',
            label: 'navigation.logs',
            match: [logs.index.url()],
        },
        {
            key: 'developer-section',
            label: 'navigation.developer',
            section: true,
        },
        {
            anyPermissions: ['api-routes.view', 'api-docs.view'],
            href: developer.index.url(),
            icon: 'code',
            key: 'routes',
            label: 'navigation.routes',
            match: [developer.index.url()],
        },
    ])

    return useMenuBuilder(items)
}
