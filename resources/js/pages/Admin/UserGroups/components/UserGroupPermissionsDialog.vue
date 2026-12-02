<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { computed, inject, ref } from 'vue'
import AppIcon from '@core-panel/components/AppIcon.vue'
import userGroupRoutes from '@/routes/core-panel/user-groups'
import type {
    PermissionRecord,
    UserGroupRecord,
} from '@core-panel/types/core-panel'

type DialogRef = {
    close: () => void
    data: {
        userGroup: UserGroupRecord
        permissions: PermissionRecord[]
        permissionGroups: Record<string, string>
        onSaved?: () => void
    }
}
const dialog = inject<{ value: DialogRef }>('dialogRef')!
const { userGroup, permissions, permissionGroups, onSaved } = dialog.value.data
const form = useForm({ permissions: [...(userGroup.permissions ?? [])] })
const search = ref('')
const groups = computed(() => {
    const term = search.value.trim().toLowerCase()
    const result: Record<string, PermissionRecord[]> = {}
    for (const permission of permissions) {
        if (
            term &&
            !(permission.label + ' ' + permission.name)
                .toLowerCase()
                .includes(term)
        )
            continue
        ;(result[permission.group] ??= []).push(permission)
    }
    return Object.entries(result)
})
function toggleGroup(items: PermissionRecord[]): void {
    const names = items.map((permission) => permission.name)
    const selected = new Set(form.permissions)
    if (names.every((name) => selected.has(name)))
        names.forEach((name) => selected.delete(name))
    else names.forEach((name) => selected.add(name))
    form.permissions = [...selected]
}
function close(): void {
    dialog.value.close()
}
function submit(): void {
    form.put(userGroupRoutes.permissions.update.url(userGroup.id), {
        preserveScroll: true,
        onSuccess: () => {
            onSaved?.()
            close()
        },
    })
}
</script>

<template>
    <form class="grid min-w-0 gap-4" @submit.prevent="submit">
        <p class="text-sm text-[var(--cp-text-muted)]">
            {{ $t('page-user-groups.permissions_description') }}
        </p>
        <InputText
            v-model="search"
            :placeholder="$t('common.ui.search')"
            fluid
        />
        <div class="grid max-h-[50dvh] gap-4 overflow-y-auto">
            <section
                v-for="[group, items] in groups"
                :key="group"
                class="grid gap-2 rounded-[var(--cp-radius-md)] border border-[var(--cp-surface-border)] p-3"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-semibold">{{
                        permissionGroups[group] ?? group
                    }}</span>
                    <Button
                        size="small"
                        text
                        type="button"
                        :label="$t('page-user-groups.toggle_permissions')"
                        @click="toggleGroup(items)"
                    />
                </div>
                <label
                    v-for="permission in items"
                    :key="permission.id"
                    class="flex min-w-0 items-center gap-2 py-1"
                >
                    <Checkbox
                        v-model="form.permissions"
                        :value="permission.name"
                    />
                    <span class="min-w-0 break-words text-sm"
                        >{{ permission.label }}
                        <small class="block text-[var(--cp-text-muted)]">{{
                            permission.name
                        }}</small></span
                    >
                </label>
            </section>
        </div>
        <small v-if="form.errors.permissions" class="text-sm text-red-600">{{
            form.errors.permissions
        }}</small>
        <div
            class="flex flex-wrap items-center justify-end gap-2 border-t border-[var(--cp-surface-border)] pt-4"
        >
            <Button severity="secondary" text type="button" @click="close"
                ><AppIcon name="x" /><span>{{
                    $t('common.ui.cancel')
                }}</span></Button
            >
            <Button
                :loading="form.processing"
                :disabled="!form.isDirty || form.processing"
                type="submit"
                ><AppIcon name="save" /><span>{{
                    $t('common.ui.save')
                }}</span></Button
            >
        </div>
    </form>
</template>
