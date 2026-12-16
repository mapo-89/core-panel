<script setup lang="ts">
import { computed } from 'vue'
import { trans } from 'laravel-vue-i18n'
import Select from 'primevue/select'

import type { DataTablePagination, DataTablePageSize } from './types'

const props = defineProps<{
    pagination: DataTablePagination
    disabled?: boolean
}>()

const emit = defineEmits<{
    page: [event: { page: number; rows: DataTablePageSize }]
}>()

const sizes = computed(() => {
    const values = [10, 20, 50, 100]
    if (
        !props.pagination.showAll &&
        !values.includes(props.pagination.perPage)
    ) {
        values.push(props.pagination.perPage)
        values.sort((a, b) => a - b)
    }
    return [
        ...values.map((value) => ({ label: String(value), value })),
        ...(props.pagination.canShowAll || props.pagination.showAll
            ? [
                  {
                      label: trans('table-builder.labels.all'),
                      value: 'all' as const,
                  },
              ]
            : []),
    ]
})

const resultsLabel = computed(() => ({
    from: String(props.pagination.from ?? 0),
    to: String(props.pagination.to ?? 0),
    total: String(props.pagination.total),
}))
</script>

<template>
    <div class="cp-datatable-pagination">
        <p class="cp-datatable-pagination__summary">
            {{
                $t('table-builder.labels.results', {
                    from: resultsLabel.from,
                    to: resultsLabel.to,
                    total: resultsLabel.total,
                })
            }}
        </p>
        <Paginator
            :first="Math.max(0, (pagination.page - 1) * pagination.perPage)"
            :rows="pagination.perPage"
            :total-records="pagination.total"
            template="PrevPageLink PageLinks NextPageLink"
            @page="!disabled && !pagination.showAll && emit('page', $event)"
        >
            <template #end>
                <Select
                    class="p-paginator-rpp-dropdown"
                    :aria-label="$t('table-builder.labels.rows_per_page')"
                    :disabled="disabled"
                    :model-value="
                        pagination.showAll ? 'all' : pagination.perPage
                    "
                    :options="sizes"
                    option-label="label"
                    option-value="value"
                    @update:model-value="
                        emit('page', { page: 0, rows: $event })
                    "
                />
            </template>
        </Paginator>
    </div>
</template>
