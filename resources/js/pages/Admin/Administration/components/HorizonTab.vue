<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { trans } from 'laravel-vue-i18n'

import { useColorMode } from '@core-panel/composables/useColorMode'

defineProps<{
    url: string
}>()

const frame = ref<HTMLIFrameElement | null>(null)
const { effectiveColorMode, isDarkMode } = useColorMode()
let schemeObserver: MutationObserver | undefined

function syncDashboardTheme(): void {
    const iframe = frame.value
    const dashboard = iframe?.contentDocument
    const darkStyles = dashboard?.querySelector<HTMLStyleElement>(
        'style[data-scheme="dark"]',
    )
    if (!iframe || !dashboard?.body || !darkStyles) return

    const media = isDarkMode.value ? 'all' : 'not all'
    if (darkStyles.media !== media) {
        darkStyles.media = media
    }

    const background = getComputedStyle(iframe).backgroundColor
    dashboard.documentElement.style.colorScheme = effectiveColorMode.value
    dashboard.documentElement.style.backgroundColor = background
    dashboard.body.style.backgroundColor = background
}

function onDashboardLoad(): void {
    schemeObserver?.disconnect()
    const dashboard = frame.value?.contentDocument
    const darkStyles = dashboard?.querySelector('style[data-scheme="dark"]')
    if (!darkStyles) return

    // The embedded dashboard shares the enclosing CorePanel theme.
    dashboard
        ?.querySelector('button[title="Switch Theme"]')
        ?.setAttribute('hidden', '')
    syncDashboardTheme()
    schemeObserver = new MutationObserver(syncDashboardTheme)
    schemeObserver.observe(darkStyles, { attributeFilter: ['media'] })
}

watch(effectiveColorMode, syncDashboardTheme, { flush: 'post' })
onBeforeUnmount(() => schemeObserver?.disconnect())
</script>

<template>
    <div
        class="overflow-hidden rounded-3xl border border-[var(--cp-surface-border)] bg-[var(--cp-surface-panel)] shadow-sm"
    >
        <iframe
            ref="frame"
            :src="url"
            :class="isDarkMode ? 'bg-[var(--cp-surface-panel)]' : 'bg-white'"
            :style="{ colorScheme: effectiveColorMode }"
            class="block min-h-[75vh] w-full"
            loading="lazy"
            :title="trans('administration.horizon_title')"
            @load="onDashboardLoad"
        />
    </div>
</template>
