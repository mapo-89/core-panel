<script setup lang="ts">
import { computed } from 'vue'

import type { PermissionRecord } from '@core-panel/types/core-panel'

type Resource = {
    key: string
    label: string
    permissions: Map<string, PermissionRecord>
}

type Group = {
    key: string
    label: string
    resources: Map<string, Resource>
}

const props = defineProps<{
    permissions: PermissionRecord[]
    permissionGroups: Record<string, string>
    disabled?: boolean
}>()
const selection = defineModel<string[]>({ required: true })

const selected = computed(() => new Set(selection.value))
const groups = computed(() => {
    const groups = new Map<string, Group>()

    for (const permission of props.permissions) {
        const separator = permission.name.lastIndexOf('.')
        const resourceKey =
            permission.resource ??
            (separator < 0
                ? permission.name
                : permission.name.slice(0, separator))
        const ability =
            permission.ability ?? permission.name.slice(separator + 1)
        const group = groups.get(permission.group) ?? {
            key: permission.group,
            label: props.permissionGroups[permission.group] ?? permission.group,
            resources: new Map<string, Resource>(),
        }
        const resource = group.resources.get(resourceKey) ?? {
            key: resourceKey,
            label:
                permission.resourceLabel ??
                (permission.label.split(' - ', 1)[0] || headline(resourceKey)),
            permissions: new Map<string, PermissionRecord>(),
        }

        resource.permissions.set(ability, permission)
        group.resources.set(resourceKey, resource)
        groups.set(group.key, group)
    }

    return [...groups.values()].map((group) => {
        const resources = [...group.resources.values()]
            .sort((left, right) => left.label.localeCompare(right.label))
            .map((resource) => ({
                ...resource,
                names: [...resource.permissions.values()].map(
                    ({ name }) => name,
                ),
            }))

        return {
            key: group.key,
            label: group.label,
            resources,
            names: resources.flatMap((resource) => resource.names),
        }
    })
})

const columns = computed(() => {
    const byAbility = new Map<
        string,
        { ability: string; label: string; names: string[] }
    >()

    for (const group of groups.value) {
        for (const resource of group.resources) {
            for (const [ability, permission] of resource.permissions) {
                const column = byAbility.get(ability) ?? {
                    ability,
                    label:
                        permission.abilityLabel ??
                        (permission.label.split(' - ').slice(1).join(' - ') ||
                            headline(ability)),
                    names: [],
                }
                column.names.push(permission.name)
                byAbility.set(ability, column)
            }
        }
    }

    const order = ['create', 'view', 'update', 'delete', 'switch', 'upload']
    const rank = (ability: string) => {
        const index = order.indexOf(ability)
        return index < 0 ? order.length : index
    }

    return [...byAbility.values()].sort(
        (left, right) =>
            rank(left.ability) - rank(right.ability) ||
            left.ability.localeCompare(right.ability),
    )
})
const allNames = computed(() => groups.value.flatMap((group) => group.names))

function checked(names: string[]): boolean {
    return names.length > 0 && names.every((name) => selected.value.has(name))
}

function partiallyChecked(names: string[]): boolean {
    return names.some((name) => selected.value.has(name)) && !checked(names)
}

function toggle(names: string[]): void {
    if (props.disabled) return

    const next = new Set(selection.value)
    const remove = checked(names)
    for (const name of names) {
        if (remove) {
            next.delete(name)
        } else {
            next.add(name)
        }
    }
    selection.value = [...next]
}

function headline(value: string): string {
    return value
        .replace(/[._-]+/g, ' ')
        .replace(/\b\w/g, (character) => character.toUpperCase())
}
</script>

<template>
    <div
        class="cp-role-matrix-table-wrap min-w-0"
        :role="groups.length ? 'region' : undefined"
        :aria-label="groups.length ? $t('page-roles.matrix') : undefined"
        :tabindex="groups.length ? 0 : undefined"
    >
        <table v-if="groups.length" class="cp-role-matrix-table">
            <thead>
                <tr>
                    <th scope="col">{{ $t('common.ui.name') }}</th>
                    <th scope="col" class="cp-role-matrix-table__toggle">
                        <Checkbox
                            binary
                            :aria-label="$t('page-roles.matrix_toggle_all')"
                            :disabled="disabled"
                            :indeterminate="partiallyChecked(allNames)"
                            :model-value="checked(allNames)"
                            @update:model-value="toggle(allNames)"
                        />
                    </th>
                    <th
                        v-for="column in columns"
                        :key="column.ability"
                        scope="col"
                    >
                        <div class="cp-role-matrix-table__ability">
                            <span>{{ column.label }}</span>
                            <Checkbox
                                binary
                                :aria-label="
                                    $t('page-roles.matrix_toggle_scope', {
                                        name: column.label,
                                    })
                                "
                                :disabled="disabled"
                                :indeterminate="partiallyChecked(column.names)"
                                :model-value="checked(column.names)"
                                @update:model-value="toggle(column.names)"
                            />
                        </div>
                    </th>
                </tr>
            </thead>
            <tbody v-for="group in groups" :key="group.key">
                <tr class="cp-role-matrix-table__group-row">
                    <th scope="rowgroup">{{ group.label }}</th>
                    <td class="cp-role-matrix-table__toggle">
                        <Checkbox
                            binary
                            :aria-label="
                                $t('page-roles.matrix_toggle_scope', {
                                    name: group.label,
                                })
                            "
                            :disabled="disabled"
                            :indeterminate="partiallyChecked(group.names)"
                            :model-value="checked(group.names)"
                            @update:model-value="toggle(group.names)"
                        />
                    </td>
                    <td :colspan="columns.length" />
                </tr>
                <tr v-for="resource in group.resources" :key="resource.key">
                    <th scope="row" class="cp-role-matrix-table__resource-cell">
                        {{ resource.label }}
                    </th>
                    <td class="cp-role-matrix-table__toggle">
                        <Checkbox
                            binary
                            :aria-label="
                                $t('page-roles.matrix_toggle_scope', {
                                    name: resource.label,
                                })
                            "
                            :disabled="disabled"
                            :indeterminate="partiallyChecked(resource.names)"
                            :model-value="checked(resource.names)"
                            @update:model-value="toggle(resource.names)"
                        />
                    </td>
                    <td v-for="column in columns" :key="column.ability">
                        <Checkbox
                            v-if="resource.permissions.has(column.ability)"
                            binary
                            :aria-label="
                                resource.permissions.get(column.ability)!.label
                            "
                            :disabled="disabled"
                            :model-value="
                                selected.has(
                                    resource.permissions.get(column.ability)!
                                        .name,
                                )
                            "
                            @update:model-value="
                                toggle([
                                    resource.permissions.get(column.ability)!
                                        .name,
                                ])
                            "
                        />
                        <span v-else class="cp-role-matrix-table__empty"
                            >—</span
                        >
                    </td>
                </tr>
            </tbody>
        </table>
        <p
            v-else
            class="px-4 py-8 text-center text-sm text-[var(--cp-text-muted)]"
        >
            {{ $t('page-roles.matrix_empty') }}
        </p>
    </div>
</template>
