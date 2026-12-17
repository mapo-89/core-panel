<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import TablePagination from '@core-panel/components/TableBuilder/TablePagination.vue'
import type { DataTablePageSize } from '@core-panel/components/TableBuilder/types'
import { trans } from 'laravel-vue-i18n'

import forms from '@/routes/core-panel/forms'
import AppLayout from '@core-panel/layouts/AppLayout.vue'
import type {
    FormRecord,
    FormSubmissionRecord,
} from '@core-panel/types/core-panel'

const props = defineProps<{
    canExport: boolean
    form: FormRecord
    submissions: Array<
        FormSubmissionRecord & {
            attachments: Array<{ id: string; name: string }>
        }
    >
    pagination: {
        currentPage: number
        perPage: number
        total: number
        showAll?: boolean
        canShowAll?: boolean
    }
    table: {
        columns: Array<{
            key: string
            label: string
            sortable: boolean
        }>
    }
}>()

const loading = ref(false)

const paginationState = computed(() => ({
    page: props.pagination.currentPage,
    perPage: props.pagination.perPage,
    showAll: props.pagination.showAll,
    canShowAll: props.pagination.canShowAll,
    total: props.pagination.total,
    lastPage: Math.max(
        1,
        Math.ceil(props.pagination.total / props.pagination.perPage),
    ),
    from:
        props.pagination.total === 0
            ? null
            : (props.pagination.currentPage - 1) * props.pagination.perPage + 1,
    to:
        props.pagination.total === 0
            ? null
            : Math.min(
                  props.pagination.total,
                  props.pagination.currentPage * props.pagination.perPage,
              ),
}))

function loadPage(page: number, perPage: DataTablePageSize): void {
    loading.value = true
    router.get(
        forms.submissions.index.url(props.form.id, {
            mergeQuery: { page: page + 1, per_page: perPage },
        }),
        {},
        {
            only: ['submissions', 'pagination'],
            preserveState: true,
            preserveScroll: true,
            onFinish: () => {
                loading.value = false
            },
        },
    )
}
</script>

<template>
    <AppLayout>
        <Head
            :title="
                trans('forms.submissions_title', {
                    name: form.name,
                })
            "
        />

        <div class="grid gap-6 px-4 py-8">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="grid gap-2">
                    <h1
                        class="text-2xl font-semibold text-[var(--cp-text-primary)]"
                    >
                        {{ form.name }}
                    </h1>
                    <p class="text-sm text-[var(--cp-text-muted)]">
                        {{ trans('forms.submissions_description') }}
                    </p>
                </div>

                <div class="flex gap-2">
                    <a v-if="canExport" :href="forms.submissions.export.url(form.id)">
                        <Button
                            :label="trans('forms.export')"
                            severity="secondary"
                            outlined
                        />
                    </a>
                    <Link :href="forms.edit.url(form.id)">
                        <Button :label="trans('forms.back_to_form')" />
                    </Link>
                </div>
            </div>

            <div class="cp-card">
                <DataTable
                    :value="submissions"
                    data-key="id"
                    lazy
                    :loading="loading"
                >
                    <Column field="id" :header="trans('forms.columns.id')" />
                    <Column
                        field="locale"
                        :header="trans('forms.columns.locale')"
                    />
                    <Column
                        field="submittedAt"
                        :header="trans('forms.columns.submitted_at')"
                    />
                    <Column :header="trans('forms.columns.data')">
                        <template #body="{ data }">
                            <pre
                                class="overflow-x-auto whitespace-pre-wrap text-xs text-[var(--cp-text-muted)]"
                                >{{ JSON.stringify(data.data, null, 2) }}</pre>
                            <div
                                v-if="data.attachments?.length"
                                class="grid gap-1"
                            >
                                <a
                                    v-for="attachment in data.attachments"
                                    :key="attachment.id"
                                    :href="
                                        forms.submissions.attachment.url({
                                            form: form.id,
                                            submission: data.id,
                                            attachment: attachment.id,
                                        })
                                    "
                                    class="underline"
                                    >{{ attachment.name }}</a
                                >
                            </div>
                        </template>
                    </Column>
                </DataTable>
                <TablePagination
                    :pagination="paginationState"
                    :disabled="loading"
                    @page="loadPage($event.page, $event.rows)"
                />
            </div>
        </div>
    </AppLayout>
</template>
