<script setup lang="ts">
import { onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import Popover from 'primevue/popover'
import { useConfirm } from 'primevue/useconfirm'
import { trans } from 'laravel-vue-i18n'
import AppIcon from '@core-panel/components/AppIcon.vue'
import { useDateTime } from '@core-panel/composables/useDateTime'
import notifications from '@/routes/profile/notifications'
import type { NotificationSettingsPayload } from '@core-panel/types/core-panel'

type Item = {
    id: string
    payload: { title: string; message: string }
    read_at: string | null
    created_at: string
}
type Status = 'all' | 'unread' | 'read'
type Pagination = {
    page: number
    last_page: number
    total: number
    per_page: number
}
type Inbox = {
    items: Item[]
    unread: number
    has_history: boolean
    has_read: boolean
    channels: { in_app: boolean }
    pagination: Pagination
}

const page = usePage<{
    notificationSettings?: Pick<
        NotificationSettingsPayload,
        'in_app_enabled'
    > | null
}>()
const { formatDateTime } = useDateTime()
const confirm = useConfirm()
const items = ref<Item[]>([])
const unread = ref(0)
const enabled = ref(false)
const mutating = ref(false)
const hasRead = ref(false)
const panel = ref<InstanceType<typeof Popover> | null>(null)
const historyVisible = ref(false)
const historyFilter = ref<Status>('all')
const historyItems = ref<Item[]>([])
const historyPagination = ref<Pagination>({
    page: 1,
    last_page: 1,
    total: 0,
    per_page: 30,
})
const historyLoading = ref(false)
const historyError = ref(false)
const filters: Status[] = ['all', 'unread', 'read']
let timer: ReturnType<typeof setInterval> | undefined
let inboxRequest: AbortController | undefined
let historyRequest: AbortController | undefined
let disposed = false

async function fetchInbox(
    status: Status,
    page: number,
    signal: AbortSignal,
): Promise<Inbox> {
    const response = await fetch(
        notifications.index.url({ query: { status, page } }),
        {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store',
            signal,
        },
    )
    if (!response.ok) throw new Error('Unable to load notifications')
    return (await response.json()) as Inbox
}

async function refresh(force = false) {
    if (disposed || (!force && (inboxRequest || mutating.value))) return
    inboxRequest?.abort()
    const request = new AbortController()
    inboxRequest = request
    try {
        const data = await fetchInbox('unread', 1, request.signal)
        if (request.signal.aborted) return
        items.value = data.items.filter((item) => !item.read_at)
        unread.value = data.unread
        enabled.value = data.channels.in_app || data.has_history
        hasRead.value = data.has_read
    } catch {
        // Retry on the next poll.
    } finally {
        if (inboxRequest === request) inboxRequest = undefined
    }
}

async function loadHistory(page = 1) {
    if (disposed || !historyVisible.value) return
    historyRequest?.abort()
    const request = new AbortController()
    historyRequest = request
    historyLoading.value = true
    historyError.value = false
    try {
        const data = await fetchInbox(historyFilter.value, page, request.signal)
        if (request.signal.aborted) return
        if (page > data.pagination.last_page) {
            void loadHistory(data.pagination.last_page)
            return
        }
        hasRead.value = data.has_read
        historyItems.value = data.items
        historyPagination.value = data.pagination
    } catch {
        if (!request.signal.aborted) historyError.value = true
    } finally {
        if (historyRequest === request) {
            historyRequest = undefined
            historyLoading.value = false
        }
    }
}

function open(event: MouseEvent) {
    panel.value?.toggle(event)
    void refresh()
}

function openHistory() {
    panel.value?.hide()
    historyVisible.value = true
    historyFilter.value = 'all'
    void loadHistory()
}

function filterHistory(status: Status) {
    historyFilter.value = status
    void loadHistory()
}

function read(id?: string) {
    if (mutating.value) return
    mutating.value = true
    inboxRequest?.abort()
    router.post(
        notifications.read.url(),
        { id: id ?? null },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                items.value = id
                    ? items.value.filter((item) => item.id !== id)
                    : []
                unread.value = id ? Math.max(0, unread.value - 1) : 0
                void refresh(true)
                if (historyVisible.value)
                    void loadHistory(historyPagination.value.page)
            },
            onFinish: () => {
                mutating.value = false
            },
        },
    )
}

function remove(id?: string) {
    if (mutating.value) return
    confirm.require({
        header: trans('notifications.delete_header'),
        message: trans(
            id
                ? 'notifications.delete_confirm'
                : 'notifications.delete_read_confirm',
        ),
        acceptLabel: trans('common.ui.delete'),
        rejectLabel: trans('common.ui.cancel'),
        acceptProps: { severity: 'danger' },
        rejectProps: { severity: 'secondary', outlined: true },
        accept: () => {
            if (mutating.value) return
            mutating.value = true
            inboxRequest?.abort()
            historyRequest?.abort()
            router.delete(
                id
                    ? notifications.destroy.url(id)
                    : notifications.destroyRead.url(),
                {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: () => {
                        void refresh(true)
                        if (historyVisible.value)
                            void loadHistory(historyPagination.value.page)
                    },
                    onHttpException: (response) => {
                        if (!id || response.status !== 404) return
                        void refresh(true)
                        if (historyVisible.value)
                            void loadHistory(historyPagination.value.page)
                        return false
                    },
                    onFinish: () => {
                        mutating.value = false
                    },
                },
            )
        },
    })
}

watch(historyVisible, (visible) => {
    if (!visible) historyRequest?.abort()
})

watch(
    () => page.props.notificationSettings?.in_app_enabled,
    (savedEnabled) => {
        if (typeof savedEnabled === 'boolean') void refresh(true)
    },
)

onMounted(() => {
    void refresh()
    timer = setInterval(() => {
        if (!document.hidden) void refresh()
    }, 30000)
})
onBeforeUnmount(() => {
    disposed = true
    inboxRequest?.abort()
    historyRequest?.abort()
    if (timer) clearInterval(timer)
})
</script>

<template>
    <div v-if="enabled || historyVisible" class="flex items-center">
        <button
            v-if="enabled"
            class="app-header__icon-button relative"
            type="button"
            :aria-label="$t('notifications.title') + ': ' + unread"
            @click="open"
        >
            <AppIcon name="bell" />
            <span
                v-if="unread"
                class="absolute -right-1 -top-1 rounded-full bg-red-600 px-1 text-xs text-white"
                >{{ unread > 99 ? '99+' : unread }}</span
            >
        </button>
        <Popover ref="panel">
            <div class="w-[min(20rem,75vw)]">
                <div
                    class="mb-3 flex flex-wrap items-center justify-between gap-2"
                >
                    <h2 class="font-semibold">
                        {{ $t('notifications.title') }}
                    </h2>
                    <Button
                        v-if="unread"
                        size="small"
                        text
                        :disabled="mutating"
                        :label="$t('notifications.read_all')"
                        @click="read()"
                    />
                </div>
                <div
                    v-if="!items.length"
                    class="flex flex-col items-center gap-2 py-6 text-center text-sm"
                >
                    <AppIcon name="bell" class="text-xl opacity-60" />
                    {{ $t('notifications.unread_empty') }}
                </div>
                <div class="max-h-96 overflow-y-auto">
                    <button
                        v-for="item in items"
                        :key="item.id"
                        class="block w-full border-b border-[var(--cp-surface-border)] p-3 text-left font-semibold transition-colors hover:bg-[var(--cp-surface-panel-alt)]"
                        type="button"
                        :disabled="mutating"
                        @click="read(item.id)"
                    >
                        <span class="mr-1 text-primary" aria-hidden="true"
                            >●</span
                        >{{ item.payload.title }}
                        <p class="mt-1 text-sm font-normal">
                            {{ item.payload.message }}
                        </p>
                        <time
                            :datetime="item.created_at"
                            class="text-xs font-normal"
                            >{{ formatDateTime(item.created_at) }}</time
                        >
                    </button>
                </div>
                <Button
                    class="mt-3 w-full"
                    severity="secondary"
                    outlined
                    size="small"
                    :label="$t('notifications.open_history')"
                    @click="openHistory"
                />
            </div>
        </Popover>
        <Dialog
            v-model:visible="historyVisible"
            modal
            :header="$t('notifications.title')"
            :style="{ width: '42rem', maxWidth: 'calc(100vw - 2rem)' }"
        >
            <p class="mb-4 text-sm">
                {{ $t('notifications.history_description') }}
            </p>
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div
                    class="flex flex-wrap gap-1"
                    role="group"
                    :aria-label="$t('notifications.title')"
                >
                    <Button
                        v-for="status in filters"
                        :key="status"
                        size="small"
                        :severity="
                            historyFilter === status ? undefined : 'secondary'
                        "
                        :outlined="historyFilter !== status"
                        :aria-pressed="historyFilter === status"
                        :label="$t('notifications.' + status)"
                        @click="filterHistory(status)"
                    />
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        v-if="unread"
                        size="small"
                        text
                        :disabled="mutating"
                        :label="$t('notifications.read_all')"
                        @click="read()"
                    />
                    <Button
                        v-if="hasRead"
                        severity="danger"
                        size="small"
                        text
                        :disabled="mutating"
                        :label="$t('notifications.delete_read')"
                        @click="remove()"
                    >
                        <template #icon><AppIcon name="trash" /></template>
                    </Button>
                </div>
            </div>
            <div
                v-if="historyLoading"
                class="py-10 text-center text-sm"
                role="status"
            >
                {{ $t('notifications.loading') }}
            </div>
            <div
                v-else-if="historyError"
                class="space-y-3 py-6 text-center text-sm"
                role="alert"
            >
                <p>{{ $t('notifications.unavailable') }}</p>
                <Button
                    size="small"
                    outlined
                    :label="$t('notifications.retry')"
                    @click="loadHistory()"
                />
            </div>
            <div
                v-else-if="!historyItems.length"
                class="py-10 text-center text-sm"
            >
                {{
                    $t(
                        historyFilter === 'unread'
                            ? 'notifications.unread_empty'
                            : 'notifications.empty',
                    )
                }}
            </div>
            <div
                v-else
                class="max-h-[min(50vh,30rem)] divide-y divide-[var(--cp-surface-border)] overflow-y-auto rounded-lg border border-[var(--cp-surface-border)]"
            >
                <article
                    v-for="item in historyItems"
                    :key="item.id"
                    class="space-y-2 p-4"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <h3 class="font-semibold">{{ item.payload.title }}</h3>
                        <Tag
                            :severity="item.read_at ? 'secondary' : 'info'"
                            :value="
                                $t(
                                    item.read_at
                                        ? 'notifications.read'
                                        : 'notifications.unread',
                                )
                            "
                        />
                    </div>
                    <p class="text-sm">{{ item.payload.message }}</p>
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <time
                            :datetime="item.created_at"
                            class="text-xs opacity-75"
                            >{{ formatDateTime(item.created_at) }}</time
                        >
                        <Button
                            v-if="!item.read_at"
                            size="small"
                            text
                            :disabled="mutating"
                            :label="$t('notifications.read_one')"
                            @click="read(item.id)"
                        />
                        <Button
                            v-else
                            size="small"
                            severity="danger"
                            text
                            :disabled="mutating"
                            :label="$t('common.ui.delete')"
                            @click="remove(item.id)"
                        >
                            <template #icon><AppIcon name="trash" /></template>
                        </Button>
                    </div>
                </article>
            </div>
            <div
                v-if="
                    !historyLoading &&
                    !historyError &&
                    historyPagination.last_page > 1
                "
                class="mt-4 flex items-center justify-between gap-2"
            >
                <Button
                    size="small"
                    outlined
                    severity="secondary"
                    :disabled="historyPagination.page <= 1"
                    :label="$t('notifications.previous')"
                    @click="loadHistory(historyPagination.page - 1)"
                />
                <span class="text-sm"
                    >{{ historyPagination.page }} /
                    {{ historyPagination.last_page }}</span
                >
                <Button
                    size="small"
                    outlined
                    severity="secondary"
                    :disabled="
                        historyPagination.page >= historyPagination.last_page
                    "
                    :label="$t('notifications.next')"
                    @click="loadHistory(historyPagination.page + 1)"
                />
            </div>
        </Dialog>
    </div>
</template>
