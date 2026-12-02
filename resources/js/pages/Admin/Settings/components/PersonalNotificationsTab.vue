<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import notifications from '@/routes/profile/notifications'

const events = ['login', 'operational'] as const
const channels = ['in_app', 'mail'] as const
const available = ref({ in_app: false, mail: false })
const loaded = ref(false)
const failed = ref(false)
const form = useForm({
    login: { in_app: false, mail: false },
    operational: { in_app: true, mail: false },
})
onMounted(async () => {
    try {
        const response = await fetch(notifications.index.url(), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
        if (!response.ok) throw new Error()
        const data = await response.json()
        available.value = data.channels
        form.defaults(data.preferences)
        form.reset()
        loaded.value = true
    } catch {
        failed.value = true
    }
})
</script>

<template>
    <form
        class="cp-side-tabs__panel-surface cp-side-tabs__panel-surface--spacious"
        @submit.prevent="
            form.put(notifications.update.url(), {
                preserveScroll: true,
                onSuccess: () => form.defaults(),
            })
        "
    >
        <section class="cp-section">
            <h2 class="text-lg font-semibold">
                {{ $t('notifications.personal') }}
            </h2>
            <p v-if="failed">{{ $t('notifications.unavailable') }}</p>
            <div v-if="loaded" class="grid gap-4">
                <div
                    v-for="event in events"
                    :key="event"
                    class="rounded-lg border border-[var(--cp-surface-border)] p-4"
                >
                    <h3 class="mb-3 font-semibold">
                        {{ $t('notifications.' + event) }}
                    </h3>
                    <label
                        v-for="channel in channels"
                        :key="channel"
                        class="flex items-center justify-between gap-4 py-2"
                    >
                        {{ $t('notifications.' + channel) }}
                        <ToggleSwitch
                            v-model="form[event][channel]"
                            :disabled="!available[channel]"
                        />
                    </label>
                </div>
                <div class="flex justify-end">
                    <Button
                        type="submit"
                        :label="$t('notifications.save')"
                        :disabled="!form.isDirty || form.processing"
                        :loading="form.processing"
                    />
                </div>
            </div>
        </section>
    </form>
</template>
