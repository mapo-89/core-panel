<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { computed, inject, ref, watch } from 'vue'
import AppIcon from '@core-panel/components/AppIcon.vue'
import PermissionMatrix from '@core-panel/components/PermissionMatrix.vue'
import type { PermissionRecord } from '@core-panel/types/core-panel'

type PermissionTarget = {
    id: string
    label: string
    selectedPermissions: string[]
    guardName?: string
    save?: { method: 'post' | 'put'; url: string }
}

type DialogRef = {
    close: () => void
    data: {
        targets: PermissionTarget[]
        permissions: PermissionRecord[]
        permissionGroups: Record<string, string>
        description: string
        onSaved?: () => void
    }
}

const dialog = inject<{ value: DialogRef }>('dialogRef')!
const { targets, permissions, permissionGroups, description, onSaved } =
    dialog.value.data
const selectedId = ref(targets[0]?.id)
const target = computed(() => targets.find(({ id }) => id === selectedId.value))
const form = useForm({
    permissions: [...(target.value?.selectedPermissions ?? [])],
})
const permissionsChanged = computed(() => {
    const saved = new Set(target.value?.selectedPermissions ?? [])

    return (
        saved.size !== form.permissions.length ||
        form.permissions.some((name) => !saved.has(name))
    )
})

const search = ref('')
const visiblePermissions = computed(() => {
    const term = search.value.trim().toLocaleLowerCase()
    const guard = target.value?.guardName

    return permissions.filter(({ group, label, name, guardName }) => {
        if (guard && guard !== guardName) return false

        return (
            !term ||
            [permissionGroups[group] ?? group, label, name].some((value) =>
                value.toLocaleLowerCase().includes(term),
            )
        )
    })
})

watch(target, (current) => {
    form.defaults({ permissions: [...(current?.selectedPermissions ?? [])] })
    form.resetAndClearErrors()
})

function close(): void {
    dialog.value.close()
}
function submit(): void {
    if (!target.value?.save || !permissionsChanged.value || form.processing)
        return

    form.submit(target.value.save, {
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
            {{ description }}
        </p>
        <Select
            v-if="targets.length > 1"
            v-model="selectedId"
            :aria-label="$t('common.ui.role')"
            :disabled="permissionsChanged || form.processing"
            :options="targets"
            option-label="label"
            option-value="id"
            fluid
        />
        <InputText
            v-model="search"
            :aria-label="$t('common.ui.search')"
            :placeholder="$t('common.ui.search')"
            @keydown.enter.prevent
            fluid
        />
        <PermissionMatrix
            v-model="form.permissions"
            class="cp-role-matrix-table-wrap--sticky-header max-h-[55dvh]"
            :permissions="visiblePermissions"
            :permission-groups="permissionGroups"
            :disabled="!target?.save || form.processing"
        />
        <small v-if="form.hasErrors" role="alert" class="text-sm text-red-600">
            {{ Object.values(form.errors).flat().join(' ') }}
        </small>
        <div
            class="flex flex-wrap items-center justify-end gap-2 border-t border-[var(--cp-surface-border)] pt-4"
        >
            <Button severity="secondary" text type="button" @click="close"
                ><AppIcon name="x" /><span>{{
                    $t(target?.save ? 'common.ui.cancel' : 'common.ui.close')
                }}</span></Button
            >
            <Button
                v-if="target?.save"
                :loading="form.processing"
                :disabled="!permissionsChanged || form.processing"
                type="submit"
                ><AppIcon name="save" /><span>{{
                    $t('common.ui.save')
                }}</span></Button
            >
        </div>
    </form>
</template>
