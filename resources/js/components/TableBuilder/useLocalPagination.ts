import { computed, ref, toValue, watch } from 'vue'
import type { MaybeRefOrGetter } from 'vue'
import type { DataTablePagination, DataTablePageSize } from './types'

export function useLocalPagination<T>(source: MaybeRefOrGetter<readonly T[]>) {
    const page = ref(1)
    const choice = ref<DataTablePageSize>(10)
    const total = computed(() => toValue(source).length)
    const perPage = computed(() =>
        choice.value === 'all' ? Math.max(1, total.value) : choice.value,
    )
    const lastPage = computed(() =>
        Math.max(1, Math.ceil(total.value / perPage.value)),
    )
    const rows = computed(() =>
        toValue(source).slice(
            (page.value - 1) * perPage.value,
            page.value * perPage.value,
        ),
    )
    const pagination = computed<DataTablePagination>(() => ({
        page: page.value,
        perPage: perPage.value,
        showAll: choice.value === 'all',
        canShowAll: true,
        total: total.value,
        lastPage: lastPage.value,
        from: total.value === 0 ? null : (page.value - 1) * perPage.value + 1,
        to:
            total.value === 0
                ? null
                : Math.min(page.value * perPage.value, total.value),
    }))
    watch(
        lastPage,
        (value) => {
            page.value = Math.min(page.value, value)
        },
        { flush: 'sync' },
    )
    function setPage(event: { page: number; rows: DataTablePageSize }): void {
        choice.value = event.rows
        page.value =
            event.rows === 'all' ? 1 : Math.min(event.page + 1, lastPage.value)
    }
    return { rows, pagination, setPage }
}
