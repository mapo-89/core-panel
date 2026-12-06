<script setup lang="ts">
import { onMounted, onBeforeUnmount, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import Popover from 'primevue/popover'
import AppIcon from '@core-panel/components/AppIcon.vue'
import { useDateTime } from '@core-panel/composables/useDateTime'
import notifications from '@/routes/profile/notifications'

type Item = {
    id: string
    payload: { title: string; message: string }
    read_at: string | null
    created_at: string
}
const { formatDateTime } = useDateTime()
const items = ref<Item[]>([])
const unread = ref(0)
const enabled = ref(false)
const panel = ref<InstanceType<typeof Popover> | null>(null)
let timer: ReturnType<typeof setInterval> | undefined
let pending = false
let disposed = false
async function refresh() {
    if (pending || disposed) return
    pending = true
    try {
        const response = await fetch(notifications.index.url(), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store',
        })
        if (!response.ok || disposed) return
        const data = await response.json()
        items.value = data.items
        unread.value = data.unread
        enabled.value = data.channels.in_app || data.items.length > 0
    } catch {
        // Retry on the next poll.
    } finally {
        pending = false
    }
}
function open(event: MouseEvent) {
    panel.value?.toggle(event)
    void refresh()
}
function read(id?: string) {
    router.post(
        notifications.read.url(),
        { id: id ?? null },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                void refresh()
            },
        },
    )
}
onMounted(() => {
    void refresh()
    timer = setInterval(() => {
        if (!document.hidden) void refresh()
    }, 30000)
})
onBeforeUnmount(() => {
    disposed = true
    if (timer) clearInterval(timer)
})
</script>

<template>
    <div v-if="enabled" class="flex items-center">
        <button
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
                <div class="mb-3 flex items-center justify-between gap-2">
                    <h2 class="font-semibold">
                        {{ $t('notifications.title') }}
                    </h2>
                    <Button
                        v-if="unread"
                        size="small"
                        text
                        :label="$t('notifications.read_all')"
                        @click="read()"
                    />
                </div>
                <p v-if="!items.length" class="p-3 text-sm">
                    {{ $t('notifications.empty') }}
                </p>
                <div class="max-h-96 overflow-y-auto">
                    <button
                        v-for="item in items"
                        :key="item.id"
                        class="block w-full border-b border-[var(--cp-surface-border)] p-3 text-left"
                        :class="{ 'font-semibold': !item.read_at }"
                        type="button"
                        @click="read(item.id)"
                    >
                        <span v-if="!item.read_at" class="mr-1 text-primary"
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
            </div>
        </Popover>
    </div>
</template>
