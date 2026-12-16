<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { trans } from 'laravel-vue-i18n'

import AppIcon from '@core-panel/components/AppIcon.vue'
import notifications from '@/routes/profile/notifications'

const events = ['login', 'operational'] as const
const channelIcons = { in_app: 'bell', mail: 'email', gotify: 'smartphone' }
const channels = ['in_app', 'mail', 'gotify'] as const
type Event = (typeof events)[number]
type Channel = (typeof channels)[number]
type Preferences = Record<Event, Record<Channel, boolean>>
type GotifyProfile = {
    server_url: string | null
    has_token: boolean
    configured: boolean
}
type Form = Preferences & {
    gotify_token: string
    clear_gotify_token: boolean
    gotify_server: string | null
}

const available = ref<Record<Channel, boolean>>({
    in_app: false,
    mail: false,
    gotify: false,
})
const gotify = ref<GotifyProfile>({
    server_url: null,
    has_token: false,
    configured: false,
})
const gotifyDialogVisible = ref(false)
const gotifyDialogTitle = computed(() =>
    trans('notifications.configure_channel', {
        channel: trans('notifications.gotify'),
    }),
)
const visibleChannels = computed(() =>
    channels.filter(
        (channel) =>
            available.value[channel] &&
            (channel !== 'gotify' || gotify.value.configured),
    ),
)
const loaded = ref(false)
const loading = ref(true)
const failed = ref(false)
let request: AbortController | null = null
const form = useForm<Form>({
    login: { in_app: false, mail: false, gotify: false },
    operational: { in_app: true, mail: false, gotify: false },
    gotify_token: '',
    clear_gotify_token: false,
    gotify_server: null,
})
const credentialsChanged = computed(
    () => form.gotify_token.trim() !== '' || form.clear_gotify_token,
)

function closeGotifyDialog(): void {
    gotifyDialogVisible.value = false
    form.resetAndClearErrors(
        'gotify_token',
        'clear_gotify_token',
        'gotify_server',
    )
}

async function load(): Promise<void> {
    request?.abort()
    const controller = new AbortController()
    request = controller
    loading.value = true
    failed.value = false

    try {
        const response = await fetch(notifications.index.url(), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
        if (!response.ok) throw new Error()
        const data = (await response.json()) as {
            channels: Record<Channel, boolean>
            preferences: Preferences
            gotify: GotifyProfile
        }
        if (controller.signal.aborted) return
        available.value = data.channels
        gotify.value = data.gotify
        form.defaults({
            ...data.preferences,
            gotify_token: '',
            clear_gotify_token: false,
            gotify_server: data.gotify.server_url,
        })
        form.reset()
        loaded.value = true
    } catch {
        if (!controller.signal.aborted) failed.value = true
    } finally {
        if (request === controller) {
            request = null
            loading.value = false
        }
    }
}

function save(): void {
    if (!loaded.value || form.processing || !form.isDirty) return

    const reloadCredentials = credentialsChanged.value
    form.transform((data) => ({
        ...data,
        gotify_token: data.clear_gotify_token ? '' : data.gotify_token,
    })).put(notifications.update.url(), {
        preserveScroll: true,
        onSuccess: async () => {
            closeGotifyDialog()
            form.defaults()

            if (reloadCredentials) await load()
        },
    })
}

onMounted(load)
onBeforeUnmount(() => request?.abort())
</script>

<template>
    <section class="cp-card grid min-w-0 gap-5 p-4 sm:p-6">
        <div class="flex items-start justify-between gap-3">
            <div class="grid min-w-0 gap-1">
                <h2 class="text-lg font-semibold text-[var(--cp-text-primary)]">
                    {{ $t('notifications.personal') }}
                </h2>
                <p
                    v-if="visibleChannels.length > 0"
                    class="text-sm text-[var(--cp-text-muted)]"
                >
                    {{ $t('notifications.personal_description') }}
                </p>
            </div>
            <Button
                v-if="
                    loaded &&
                    !loading &&
                    !failed &&
                    (available.gotify || gotify.has_token)
                "
                type="button"
                severity="secondary"
                outlined
                size="small"
                aria-haspopup="dialog"
                :aria-label="gotifyDialogTitle"
                :title="gotifyDialogTitle"
                :disabled="form.processing"
                class="size-9 shrink-0"
                @click="gotifyDialogVisible = true"
            >
                <template #icon><AppIcon name="settings" /></template>
            </Button>
        </div>

        <div v-if="loading" class="grid gap-4 xl:grid-cols-2" aria-busy="true">
            <div
                v-for="event in events"
                :key="event"
                class="grid gap-3 rounded-[var(--cp-radius-md)] border border-[var(--cp-surface-border)] p-4"
            >
                <Skeleton width="65%" height="1.5rem" />
                <Skeleton height="3rem" />
                <Skeleton height="3rem" />
            </div>
        </div>

        <div v-else-if="failed" class="grid gap-3">
            <Message severity="warn" variant="simple">
                {{ $t('notifications.unavailable') }}
            </Message>
            <div class="flex justify-end">
                <Button
                    type="button"
                    severity="secondary"
                    outlined
                    @click="load"
                >
                    <AppIcon name="refresh" />
                    <span>{{ $t('notifications.retry') }}</span>
                </Button>
            </div>
        </div>

        <p
            v-else-if="loaded && visibleChannels.length === 0"
            class="text-sm text-[var(--cp-text-muted)]"
        >
            {{ $t('notifications.no_available_channels') }}
        </p>

        <form v-else-if="loaded" class="grid gap-5" @submit.prevent="save">
            <div class="grid items-start gap-4 xl:grid-cols-2">
                <section
                    v-for="event in events"
                    :key="event"
                    class="grid min-w-0 gap-4 rounded-[var(--cp-radius-md)] border border-[var(--cp-surface-border)] bg-[var(--cp-surface-panel)] p-4"
                >
                    <div class="flex min-w-0 items-start gap-3">
                        <div
                            class="flex size-10 shrink-0 items-center justify-center rounded-[var(--cp-radius-md)] bg-[var(--cp-surface-muted)] text-[var(--cp-text-primary)]"
                        >
                            <AppIcon
                                :name="
                                    event === 'login' ? 'shield' : 'activity'
                                "
                            />
                        </div>
                        <div class="grid min-w-0 gap-1">
                            <h3
                                class="font-semibold text-[var(--cp-text-primary)]"
                            >
                                {{ $t(`notifications.${event}`) }}
                            </h3>
                            <p class="text-sm text-[var(--cp-text-muted)]">
                                {{ $t(`notifications.${event}_description`) }}
                            </p>
                        </div>
                    </div>
                    <div
                        v-for="channel in visibleChannels"
                        :key="channel"
                        class="grid gap-1 border-t border-[var(--cp-surface-border)] pt-3"
                    >
                        <div
                            class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-3"
                        >
                            <div class="flex min-w-0 items-start gap-2">
                                <AppIcon
                                    :name="channelIcons[channel]"
                                    class="mt-0.5 shrink-0 text-[var(--cp-text-muted)]"
                                />
                                <div class="grid min-w-0 gap-1">
                                    <label
                                        :for="`personal-notification-${event}-${channel}`"
                                        class="text-sm font-medium text-[var(--cp-text-primary)]"
                                        >{{
                                            $t(`notifications.${channel}`)
                                        }}</label
                                    >
                                    <div>
                                        <Tag
                                            :severity="
                                                form[event][channel]
                                                    ? 'success'
                                                    : 'secondary'
                                            "
                                            :value="
                                                $t(
                                                    form[event][channel]
                                                        ? 'notifications.enabled'
                                                        : 'notifications.disabled',
                                                )
                                            "
                                        />
                                    </div>
                                </div>
                            </div>
                            <ToggleSwitch
                                :input-id="`personal-notification-${event}-${channel}`"
                                v-model="form[event][channel]"
                                :disabled="form.processing"
                                class="shrink-0"
                            />
                        </div>
                        <p
                            v-if="form.errors[`${event}.${channel}`]"
                            class="text-sm text-[var(--cp-danger)]"
                        >
                            {{ form.errors[`${event}.${channel}`] }}
                        </p>
                    </div>
                </section>
            </div>
            <div class="flex justify-end">
                <Button
                    type="submit"
                    :disabled="!form.isDirty || form.processing"
                    :loading="form.processing"
                >
                    <AppIcon name="save" />
                    <span>{{ $t('common.ui.save') }}</span>
                </Button>
            </div>
        </form>

        <Dialog
            :visible="gotifyDialogVisible"
            modal
            :draggable="false"
            :closable="!form.processing"
            :close-on-escape="!form.processing"
            :header="gotifyDialogTitle"
            class="w-[min(34rem,calc(100vw-2rem))]"
            @update:visible="closeGotifyDialog"
        >
            <form class="grid gap-4" @submit.prevent="save">
                <div v-if="available.gotify" class="grid gap-2">
                    <p class="text-sm break-words text-[var(--cp-text-muted)]">
                        {{
                            $t('notifications.gotify_personal_token_help', {
                                server: gotify.server_url ?? '',
                            })
                        }}
                    </p>
                    <label
                        for="profile-gotify-token"
                        class="text-sm font-medium"
                    >
                        {{ $t('notifications.token') }}
                    </label>
                    <InputText
                        id="profile-gotify-token"
                        v-model="form.gotify_token"
                        type="password"
                        autocomplete="new-password"
                        :disabled="form.processing || form.clear_gotify_token"
                        :invalid="
                            !!form.errors.gotify_token ||
                            !!form.errors.gotify_server
                        "
                        fluid
                    />
                    <p
                        v-if="gotify.configured"
                        class="text-sm text-[var(--cp-text-muted)]"
                    >
                        {{ $t('notifications.token_saved') }}
                    </p>
                </div>
                <Message
                    v-if="form.errors.gotify_token || form.errors.gotify_server"
                    severity="error"
                    size="small"
                    variant="simple"
                >
                    {{ form.errors.gotify_token || form.errors.gotify_server }}
                </Message>
                <label
                    v-if="gotify.has_token"
                    class="flex items-center gap-2 text-sm"
                >
                    <Checkbox
                        v-model="form.clear_gotify_token"
                        :disabled="form.processing"
                        binary
                    />
                    {{ $t('notifications.clear_token') }}
                </label>
                <div
                    class="flex flex-wrap justify-end gap-2 border-t border-[var(--cp-surface-border)] pt-4"
                >
                    <Button
                        type="button"
                        severity="secondary"
                        text
                        :label="$t('common.ui.cancel')"
                        :disabled="form.processing"
                        @click="closeGotifyDialog"
                    />
                    <Button
                        type="submit"
                        :loading="form.processing"
                        :disabled="!credentialsChanged || form.processing"
                    >
                        <AppIcon name="save" />
                        <span>{{ $t('common.ui.save') }}</span>
                    </Button>
                </div>
            </form>
        </Dialog>
    </section>
</template>
