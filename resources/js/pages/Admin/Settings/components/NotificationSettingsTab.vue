<script setup lang="ts">
import { router, useForm, usePoll } from '@inertiajs/vue3'
import AppIcon from '@core-panel/components/AppIcon.vue'
import { computed, ref, watch } from 'vue'
import settingsRoutes from '@/routes/core-panel/settings/notifications'
import type {
    NotificationSettingsPayload,
    NotificationDeliveryRecord,
} from '@core-panel/types/core-panel'

const props = defineProps<{
    settings: NotificationSettingsPayload | null
    deliveries?: NotificationDeliveryRecord[]
}>()
const poll = usePoll(
    10000,
    { only: ['notificationDeliveries'], showProgress: false },
    { autoStart: false },
)
watch(
    () => props.deliveries?.some((delivery) => delivery.status === 'queued'),
    (pending) => {
        if (pending) poll.start()
        else poll.stop()
    },
    { immediate: true },
)
const testing = ref<string | null>(null)
const recipients = ref((props.settings?.mail_recipients ?? []).join('\n'))
const form = useForm({
    in_app_enabled: props.settings?.in_app_enabled ?? true,
    gotify_enabled: props.settings?.gotify_enabled ?? false,
    gotify_url: props.settings?.gotify_url ?? '',
    gotify_token: '',
    clear_gotify_token: false,
    mail_enabled: props.settings?.mail_enabled ?? false,
    mail_recipients: props.settings?.mail_recipients ?? [],
})
const dirty = computed(
    () => form.isDirty || recipients.value !== form.mail_recipients.join('\n'),
)
function save(): void {
    form.mail_recipients = recipients.value
        .split(/\r?\n/)
        .map((value) => value.trim())
        .filter(Boolean)
    form.put(settingsRoutes.update.url(), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('gotify_token', 'clear_gotify_token')
            recipients.value = form.mail_recipients.join('\n')
            form.defaults()
        },
    })
}
function test(channel: string): void {
    testing.value = channel
    router.post(
        settingsRoutes.test.url(channel),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                testing.value = null
            },
        },
    )
}
</script>

<template>
    <form
        class="cp-side-tabs__panel-surface cp-side-tabs__panel-surface--spacious"
        @submit.prevent="save"
    >
        <section class="cp-section cp-section--sticky-actions">
            <div class="cp-section__header">
                <div class="grid gap-1">
                    <h2 class="text-lg font-semibold">
                        {{ $t('notifications.title') }}
                    </h2>
                    <p class="text-sm text-[var(--cp-text-muted)]">
                        {{ $t('notifications.description') }}
                    </p>
                </div>
            </div>
            <div class="cp-section__body">
                <label class="flex items-center gap-3 pb-4">
                    <ToggleSwitch v-model="form.in_app_enabled" />
                    {{ $t('notifications.in_app') }}
                </label>
                <div class="grid gap-4 lg:grid-cols-2">
                    <section
                        v-for="channel in ['gotify', 'mail']"
                        :key="channel"
                        class="flex flex-col gap-4 rounded-[var(--cp-radius-md)] border border-[var(--cp-surface-border)] bg-[var(--cp-surface-panel)] p-4"
                    >
                        <div class="flex items-center justify-between gap-4">
                            <h3 class="font-semibold">
                                {{ $t(`notifications.${channel}`) }}
                            </h3>
                            <label class="flex items-center gap-2 text-sm">
                                {{ $t('notifications.enabled') }}
                                <ToggleSwitch
                                    v-if="channel === 'gotify'"
                                    v-model="form.gotify_enabled"
                                />
                                <ToggleSwitch
                                    v-else
                                    v-model="form.mail_enabled"
                                />
                            </label>
                        </div>
                        <p class="text-sm text-[var(--cp-text-muted)]">
                            {{ $t(`notifications.${channel}_description`) }}
                        </p>
                        <template v-if="channel === 'gotify'">
                            <label for="notification-gotify-url">{{
                                $t('notifications.url')
                            }}</label>
                            <InputText
                                id="notification-gotify-url"
                                v-model="form.gotify_url"
                                type="url"
                                placeholder="https://gotify.example.com"
                                fluid
                            />
                            <p
                                v-if="form.errors.gotify_url"
                                class="text-sm text-red-600"
                            >
                                {{ form.errors.gotify_url }}
                            </p>
                            <label for="notification-gotify-token">{{
                                $t('notifications.token')
                            }}</label>
                            <InputText
                                id="notification-gotify-token"
                                v-model="form.gotify_token"
                                type="password"
                                autocomplete="new-password"
                                fluid
                            />
                            <p
                                v-if="settings?.has_gotify_token"
                                class="text-sm text-[var(--cp-text-muted)]"
                            >
                                {{ $t('notifications.token_saved') }}
                            </p>
                            <p
                                v-if="form.errors.gotify_token"
                                class="text-sm text-red-600"
                            >
                                {{ form.errors.gotify_token }}
                            </p>
                            <label
                                v-if="settings?.has_gotify_token"
                                class="flex items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    v-model="form.clear_gotify_token"
                                    binary
                                />{{ $t('notifications.clear_token') }}
                            </label>
                        </template>
                        <template v-else>
                            <label for="notification-mail-recipients">{{
                                $t('notifications.recipients')
                            }}</label>
                            <Textarea
                                id="notification-mail-recipients"
                                v-model="recipients"
                                rows="5"
                                fluid
                            />
                            <p class="text-sm text-[var(--cp-text-muted)]">
                                {{ $t('notifications.recipients_help') }}
                            </p>
                            <p
                                v-for="(error, key) in form.errors"
                                v-show="key.startsWith('mail_recipients')"
                                :key="key"
                                class="text-sm text-red-600"
                            >
                                {{ error }}
                            </p>
                        </template>
                        <div class="mt-auto flex justify-end pt-2">
                            <Button
                                type="button"
                                severity="secondary"
                                outlined
                                :label="$t('notifications.test')"
                                :loading="testing === channel"
                                :disabled="
                                    dirty ||
                                    form.processing ||
                                    testing !== null ||
                                    !(channel === 'gotify'
                                        ? settings?.gotify_enabled
                                        : settings?.mail_enabled)
                                "
                                @click="test(channel)"
                            />
                        </div>
                    </section>
                </div>
                <p class="mt-4 text-sm text-[var(--cp-text-muted)]">
                    {{ $t('notifications.worker_hint') }}
                </p>
                <div
                    class="cp-settings-group-panel__actions cp-settings-group-panel__actions--sticky"
                >
                    <Button
                        type="submit"
                        :loading="form.processing"
                        :disabled="
                            testing !== null || form.processing || !dirty
                        "
                    >
                        <AppIcon name="save" />
                        <span>{{ $t('common.ui.save') }}</span>
                    </Button>
                </div>
            </div>
        </section>
        <section v-if="deliveries?.length" class="cp-section mt-4">
            <div class="cp-section__header">
                <h3 class="font-semibold">
                    {{ $t('notifications.deliveries') }}
                </h3>
            </div>
            <div class="cp-section__body grid gap-3">
                <div
                    v-for="delivery in deliveries"
                    :key="delivery.id"
                    class="flex flex-wrap items-center justify-between gap-2 text-sm"
                >
                    <span
                        >{{ $t(`notifications.${delivery.channel}`) }} ·
                        {{
                            new Date(delivery.created_at).toLocaleString()
                        }}</span
                    >
                    <Tag
                        :severity="
                            delivery.status === 'sent'
                                ? 'success'
                                : delivery.status === 'failed'
                                  ? 'danger'
                                  : 'secondary'
                        "
                        :value="$t(`notifications.status_${delivery.status}`)"
                    />
                    <p
                        v-if="delivery.last_error"
                        class="w-full text-[var(--cp-text-muted)]"
                    >
                        {{ delivery.last_error }}
                    </p>
                </div>
            </div>
        </section>
    </form>
</template>
