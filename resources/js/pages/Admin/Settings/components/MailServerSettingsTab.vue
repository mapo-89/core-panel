<script setup lang="ts">
import { useForm, usePoll } from '@inertiajs/vue3'
import AppIcon from '@core-panel/components/AppIcon.vue'
import { ref, watch } from 'vue'
import routes from '@/routes/core-panel/settings/mail-server'
import type {
    MailServerSettingsPayload,
    NotificationDeliveryRecord,
} from '@core-panel/types/core-panel'

const props = defineProps<{
    settings: MailServerSettingsPayload | null
    testRecipient?: string
    deliveries?: NotificationDeliveryRecord[]
}>()
const form = useForm({
    host: props.settings?.host ?? '',
    port: props.settings?.port ?? 587,
    encryption: props.settings?.encryption ?? 'starttls',
    username: props.settings?.username ?? '',
    password: '',
    clear_password: false,
    from_address: props.settings?.from_address ?? '',
    from_name: props.settings?.from_name ?? '',
})
const test = useForm({ recipient: props.testRecipient ?? '' })
const testing = ref(false)
const poll = usePoll(
    10000,
    { only: ['notificationDeliveries'], showProgress: false },
    { autoStart: false },
)
watch(
    () =>
        props.deliveries?.some(
            (row) => row.channel === 'mail' && row.status === 'queued',
        ),
    (pending) => {
        if (pending) poll.start()
        else poll.stop()
    },
    { immediate: true },
)
function save(): void {
    form.put(routes.update.url(), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('password', 'clear_password')
            form.defaults()
        },
    })
}
function sendTest(): void {
    testing.value = true
    test.post(routes.test.url(), {
        preserveScroll: true,
        onFinish: () => {
            testing.value = false
        },
    })
}
</script>

<template>
    <div class="cp-settings-card-stack min-w-0 max-w-full">
        <form
            class="cp-section cp-section--sticky-actions min-w-0"
            @submit.prevent="save"
        >
            <div class="cp-section__header">
                <div class="grid gap-1">
                    <h2
                        class="text-lg font-semibold text-[var(--cp-text-primary)]"
                    >
                        {{ $t('mail_server.title') }}
                    </h2>
                    <p class="text-sm text-[var(--cp-text-muted)]">
                        {{ $t('mail_server.description') }}
                    </p>
                </div>
            </div>
            <div class="cp-section__body grid min-w-0 gap-4">
                <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-2">
                    <div class="grid min-w-0 content-start gap-2">
                        <label for="smtp-host">{{
                            $t('mail_server.host')
                        }}</label>
                        <InputText
                            id="smtp-host"
                            v-model="form.host"
                            placeholder="smtp.example.com"
                            class="w-full min-w-0"
                            fluid
                        />
                        <p v-if="form.errors.host" class="text-sm text-red-600">
                            {{ form.errors.host }}
                        </p>
                    </div>
                    <div
                        class="grid min-w-0 grid-cols-1 gap-4 sm:grid-cols-[minmax(0,0.7fr)_minmax(0,1.3fr)]"
                    >
                        <div class="grid min-w-0 content-start gap-2">
                            <label for="smtp-port">{{
                                $t('mail_server.port')
                            }}</label>
                            <InputNumber
                                v-model="form.port"
                                input-id="smtp-port"
                                :min="1"
                                :max="65535"
                                :use-grouping="false"
                                input-class="w-full min-w-0"
                                class="w-full min-w-0"
                                fluid
                            />
                            <p
                                v-if="form.errors.port"
                                class="text-sm text-red-600"
                            >
                                {{ form.errors.port }}
                            </p>
                        </div>
                        <div class="grid min-w-0 content-start gap-2">
                            <label for="smtp-encryption">{{
                                $t('mail_server.encryption')
                            }}</label>
                            <Select
                                v-model="form.encryption"
                                input-id="smtp-encryption"
                                :options="
                                    ['starttls', 'tls', 'none'].map(
                                        (value) => ({
                                            value,
                                            label: $t(`mail_server.${value}`),
                                        }),
                                    )
                                "
                                option-label="label"
                                option-value="value"
                                class="w-full min-w-0"
                                fluid
                            />
                            <p
                                v-if="form.errors.encryption"
                                class="text-sm text-red-600"
                            >
                                {{ form.errors.encryption }}
                            </p>
                        </div>
                    </div>
                    <div class="grid min-w-0 content-start gap-2">
                        <label for="smtp-username">{{
                            $t('mail_server.username')
                        }}</label>
                        <InputText
                            id="smtp-username"
                            v-model="form.username"
                            autocomplete="off"
                            class="w-full min-w-0"
                            fluid
                        />
                        <p
                            v-if="form.errors.username"
                            class="text-sm text-red-600"
                        >
                            {{ form.errors.username }}
                        </p>
                    </div>
                    <div class="grid min-w-0 content-start gap-2">
                        <label for="smtp-password">{{
                            $t('mail_server.password')
                        }}</label>
                        <InputText
                            id="smtp-password"
                            v-model="form.password"
                            type="password"
                            autocomplete="new-password"
                            class="w-full min-w-0"
                            fluid
                        />
                        <p
                            v-if="settings?.has_password"
                            class="text-sm text-[var(--cp-text-muted)]"
                        >
                            {{ $t('mail_server.password_saved') }}
                        </p>
                        <label
                            v-if="settings?.has_password"
                            class="flex items-center gap-2 text-sm"
                            ><Checkbox v-model="form.clear_password" binary />{{
                                $t('mail_server.clear_password')
                            }}</label
                        >
                        <p
                            v-if="form.errors.password"
                            class="text-sm text-red-600"
                        >
                            {{ form.errors.password }}
                        </p>
                    </div>
                    <div class="grid min-w-0 content-start gap-2">
                        <label for="smtp-from-address">{{
                            $t('mail_server.from_address')
                        }}</label>
                        <InputText
                            id="smtp-from-address"
                            v-model="form.from_address"
                            type="email"
                            class="w-full min-w-0"
                            fluid
                        />
                        <p
                            v-if="form.errors.from_address"
                            class="text-sm text-red-600"
                        >
                            {{ form.errors.from_address }}
                        </p>
                    </div>
                    <div class="grid min-w-0 content-start gap-2">
                        <label for="smtp-from-name">{{
                            $t('mail_server.from_name')
                        }}</label>
                        <InputText
                            id="smtp-from-name"
                            v-model="form.from_name"
                            class="w-full min-w-0"
                            fluid
                        />
                        <p
                            v-if="form.errors.from_name"
                            class="text-sm text-red-600"
                        >
                            {{ form.errors.from_name }}
                        </p>
                    </div>
                </div>
                <div
                    class="cp-settings-group-panel__actions cp-settings-group-panel__actions--sticky"
                >
                    <Button
                        type="submit"
                        :loading="form.processing"
                        :disabled="
                            testing ||
                            form.processing ||
                            (!form.isDirty && !!settings?.configured)
                        "
                    >
                        <AppIcon name="save" />
                        <span>{{ $t('common.ui.save') }}</span>
                    </Button>
                </div>
            </div>
        </form>
        <form class="cp-section min-w-0" @submit.prevent="sendTest">
            <div class="cp-section__header">
                <div class="grid gap-1">
                    <h2
                        class="text-lg font-semibold text-[var(--cp-text-primary)]"
                    >
                        {{ $t('mail_server.test') }}
                    </h2>
                    <p class="text-sm text-[var(--cp-text-muted)]">
                        {{ $t('mail_server.test_hint') }}
                    </p>
                </div>
            </div>
            <div class="cp-section__body grid min-w-0 gap-4">
                <p
                    v-if="!settings?.configured"
                    class="text-sm text-[var(--cp-text-muted)]"
                >
                    {{ $t('mail_server.configure_first') }}
                </p>
                <div
                    class="flex min-w-0 flex-col items-stretch gap-3 md:flex-row md:items-end"
                >
                    <div class="grid min-w-0 flex-1 content-start gap-2">
                        <label for="smtp-test-recipient">{{
                            $t('mail_server.test_recipient')
                        }}</label>
                        <InputText
                            id="smtp-test-recipient"
                            v-model="test.recipient"
                            type="email"
                            class="w-full min-w-0"
                            fluid
                        />
                        <p
                            v-if="test.errors.recipient"
                            class="text-sm text-red-600"
                        >
                            {{ test.errors.recipient }}
                        </p>
                    </div>
                    <Button
                        type="submit"
                        severity="secondary"
                        outlined
                        class="w-full shrink-0 md:w-auto"
                        :label="$t('mail_server.test')"
                        :loading="testing"
                        :disabled="
                            form.isDirty ||
                            form.processing ||
                            !settings?.configured ||
                            !test.recipient
                        "
                    />
                </div>
                <div
                    v-for="delivery in deliveries
                        ?.filter((row) => row.channel === 'mail')
                        .slice(0, 5)"
                    :key="delivery.id"
                    class="flex min-w-0 flex-wrap items-center justify-between gap-2 text-sm"
                >
                    <span>{{
                        new Date(delivery.created_at).toLocaleString()
                    }}</span>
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
                        class="w-full break-words text-[var(--cp-text-muted)]"
                    >
                        {{ delivery.last_error }}
                    </p>
                </div>
            </div>
        </form>
    </div>
</template>
