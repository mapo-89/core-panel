<script setup lang="ts">
import { useForm, router } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'

import AppIcon from '@core-panel/components/AppIcon.vue'
import PermissionMatrix from '@core-panel/components/PermissionMatrix.vue'
import { useCan } from '@core-panel/composables/useCan'
import AppLayout from '@core-panel/layouts/AppLayout.vue'
import roleRoutes from '@/routes/core-panel/roles'
import users from '@/routes/core-panel/users'
import type { PermissionRecord, RoleRecord } from '@core-panel/types/core-panel'

const props = defineProps<{
    permissions: PermissionRecord[]
    permissionGroups: Record<string, string>
    roles: RoleRecord[]
}>()

const page = usePage()
const { can } = useCan()
const canUpdateRole = computed(() => can('roles.update'))

function requestedRoleId(): string {
    const query = page.url.split('?', 2)[1] ?? ''
    const params = new URLSearchParams(query)

    return params.get('role') ?? ''
}

const selectedRoleId = ref(
    requestedRoleId() !== '' ? requestedRoleId() : (props.roles[0]?.id ?? ''),
)

const form = useForm({
    guard_name: props.roles[0]?.guardName ?? 'web',
    name: props.roles[0]?.name ?? '',
    permissions: (props.roles[0]?.permissions ?? []) as string[],
})

const permissionOptions = computed(() =>
    props.roles.map((role) => ({
        label: role.displayLabel ?? role.name,
        value: role.id,
    })),
)

const selectedRole = computed(
    () => props.roles.find((role) => role.id === selectedRoleId.value) ?? null,
)

watch(
    () => props.roles,
    (roles) => {
        if (
            selectedRoleId.value !== '' &&
            roles.some((role) => role.id === selectedRoleId.value)
        ) {
            return
        }

        selectedRoleId.value = roles[0]?.id ?? ''
    },
    { immediate: true },
)

watch(
    selectedRole,
    (role) => {
        if (role === null) {
            return
        }

        form.name = role.name
        form.guard_name = role.guardName
        form.permissions = [...role.permissions]
    },
    { immediate: true },
)

function goBackToRolesOverview(): void {
    router.visit(`${users.index.url()}?tab=roles`)
}

function canSave(): boolean {
    return selectedRole.value !== null && form.name.trim() !== ''
}

function saveRoleMatrix(): void {
    if (!canUpdateRole.value || selectedRole.value === null) {
        return
    }

    form.put(roleRoutes.update.url(selectedRole.value.id), {
        onSuccess: () => router.reload({ only: ['roles', 'permissions'] }),
    })
}
</script>

<template>
    <AppLayout
        :title="$t('page-roles.matrix')"
        :subtitle="$t('page-roles.matrix_description')"
    >
        <template #page-actions>
            <div class="cp-role-matrix-page__header-actions">
                <Button
                    class="gap-2"
                    outlined
                    severity="secondary"
                    @click="goBackToRolesOverview"
                >
                    <AppIcon name="arrow-left" />
                    <span>{{ $t('navigation.roles') }}</span>
                </Button>

                <Select
                    v-model="selectedRoleId"
                    :options="permissionOptions"
                    class="cp-role-matrix-page__role-select"
                    option-label="label"
                    option-value="value"
                    placeholder=""
                    fluid
                />
            </div>
        </template>

        <div class="cp-role-matrix-page">
            <section
                class="cp-card cp-access-panel cp-section cp-role-matrix-page__matrix-wrap"
            >
                <PermissionMatrix
                    v-model="form.permissions"
                    :permissions="permissions"
                    :permission-groups="permissionGroups"
                    :disabled="!canUpdateRole || form.processing"
                />
            </section>

            <div v-if="canUpdateRole" class="cp-role-matrix-page__actions">
                <Button
                    :disabled="!canSave() || form.processing"
                    :loading="form.processing"
                    class="gap-2"
                    @click="saveRoleMatrix"
                >
                    <AppIcon name="save" />
                    <span>{{ $t('page-roles.roles_save') }}</span>
                </Button>
            </div>
        </div>
    </AppLayout>
</template>
