<script setup lang="ts">
import { router, useForm, useHttp, usePoll } from '@inertiajs/vue3'
import { useIntervalFn } from '@vueuse/core'
import { useToast } from 'primevue/usetoast'
import AppIcon from '@core-panel/components/AppIcon.vue'
import TableBuilderDataTable from '@core-panel/components/TableBuilder/DataTable.vue'
import { useDateTime } from '@core-panel/composables/useDateTime'
import { trans } from 'laravel-vue-i18n'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import settingsRoutes from '@/routes/core-panel/settings/notifications'
import { notificationTestStatus } from '@/routes/profile'
import type {
    DataTableSchema,
    NotificationSettingsPayload,
    NotificationDeliveryRecord,
} from '@core-panel/types/core-panel'

const props = defineProps<{
    settings: NotificationSettingsPayload | null
    deliveries?: NotificationDeliveryRecord[]
}>()
const poll = usePoll(
    10000,
    {
        only: ['notificationDeliveries'],
        showProgress: false,
    },
    { autoStart: false },
)
type Channel = 'mail' | 'gotify'
type ChannelStatus = 'enabled' | 'configured' | 'not_configured' | 'disabled'

const channelCards = [
    { channel: 'in_app', icon: 'bell' },
    { channel: 'mail', icon: 'email' },
    { channel: 'gotify', icon: 'smartphone' },
] as const

const channels: Channel[] = ['mail', 'gotify']
const { formatDateTime } = useDateTime()
const testing = ref<Channel | null>(null)
const testIds = ref<Partial<Record<Channel, string>>>({})
const testDeliveries = ref<
    Partial<Record<Channel, NotificationDeliveryRecord>>
>({})
const testRequests = new Map<Channel, AbortController>()
const testForm = useHttp<Record<string, never>, NotificationDeliveryRecord>({})
const toast = useToast()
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
const canSave = computed(
    () => dirty.value && !form.processing && testing.value === null,
)
const configurationChannel = ref<Channel>('mail')
const configurationVisible = ref(false)
const configurationTitle = computed(() =>
    configureLabel(configurationChannel.value),
)
const recipientErrors = computed(() =>
    Object.entries(form.errors).filter(([field]) =>
        field.startsWith('mail_recipients'),
    ),
)

function configureLabel(channel: Channel): string {
    return trans('notifications.configure_channel', {
        channel: trans(`notifications.${channel}`),
    })
}

function openConfiguration(channel: Channel): void {
    configurationChannel.value = channel
    configurationVisible.value = true
}

function channelStatus(channel: Channel | 'in_app'): ChannelStatus {
    if (!form[`${channel}_enabled`]) return 'disabled'
    if (channel === 'in_app') return 'enabled'
    const configured =
        channel === 'mail'
            ? recipients.value
                  .split(/\r?\n/)
                  .some((value) => value.trim() !== '')
            : form.gotify_url.trim() !== '' &&
              !form.clear_gotify_token &&
              (form.gotify_token.trim() !== '' ||
                  !!props.settings?.has_gotify_token)
    return configured ? 'configured' : 'not_configured'
}

function statusSeverity(
    status: string,
): 'success' | 'danger' | 'warn' | 'secondary' {
    if (status === 'sent' || status === 'configured' || status === 'enabled')
        return 'success'
    if (status === 'failed') return 'danger'
    if (status === 'queued' || status === 'not_configured') return 'warn'
    return 'secondary'
}

function canTest(channel: Channel): boolean {
    return (
        !dirty.value &&
        !form.processing &&
        testing.value === null &&
        channelStatus(channel) === 'configured'
    )
}

function testDelivery(
    channel: Channel,
): NotificationDeliveryRecord | undefined {
    return testDeliveries.value[channel]
}

async function refreshTestDelivery(channel: Channel): Promise<void> {
    const id = testIds.value[channel]
    if (
        !id ||
        testDeliveries.value[channel]?.status !== 'queued' ||
        testRequests.has(channel)
    )
        return

    const request = new AbortController()
    testRequests.set(channel, request)
    try {
        const response = await fetch(notificationTestStatus.url(id), {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            signal: request.signal,
        })
        if (request.signal.aborted || testIds.value[channel] !== id) return
        if (response.status === 404 || response.status === 403) {
            delete testDeliveries.value[channel]
        } else if (response.ok) {
            const delivery =
                (await response.json()) as NotificationDeliveryRecord
            if (!request.signal.aborted && testIds.value[channel] === id) {
                testDeliveries.value[channel] = delivery
            }
        }
    } catch {
        // Keep the last known status and retry on the next interval.
    } finally {
        if (testRequests.get(channel) === request) testRequests.delete(channel)
    }
}

const testPoll = useIntervalFn(
    () => channels.forEach((channel) => void refreshTestDelivery(channel)),
    10000,
    { immediate: false },
)
watch(
    () =>
        channels.some((channel) => testDelivery(channel)?.status === 'queued'),
    (pending) => (pending ? testPoll.resume() : testPoll.pause()),
)
watch(
    () => props.deliveries?.some((delivery) => delivery.status === 'queued'),
    (pending) => (pending ? poll.start() : poll.stop()),
    { immediate: true },
)
onBeforeUnmount(() => {
    testForm.cancel()
    testRequests.forEach((request) => request.abort())
})

const deliveryTable = computed<DataTableSchema>(() => {
    const rows = (props.deliveries ?? []).map((delivery) => ({
        ...delivery,
        channelLabel: trans(`notifications.${delivery.channel}`),
        statusLabel: trans(`notifications.status_${delivery.status}`),
    }))
    const columns = [
        {
            key: 'channel',
            labelKey: 'notifications.channel',
            searchKeys: ['channelLabel'],
        },
        {
            key: 'status',
            labelKey: 'notifications.delivery_status',
            searchKeys: ['statusLabel'],
        },
        {
            key: 'created_at',
            labelKey: 'notifications.delivery_created',
            localSortType: 'date',
        },
        {
            key: 'sent_at',
            labelKey: 'notifications.delivery_sent',
            localSortType: 'date',
        },
        { key: 'last_error', labelKey: 'notifications.delivery_error' },
    ]
    return {
        actions: [],
        bulkActions: [],
        columns: columns.map(({ key, labelKey, ...meta }) => ({
            key,
            label: null,
            meta: { labelKey, ...meta },
            searchable:
                key === 'channel' || key === 'status' || key === 'last_error',
            sortable: key !== 'last_error',
            toggleable: true,
            type: 'text',
            visible: true,
        })),
        filters: [],
        mode: 'local',
        pagination: {
            page: 1,
            perPage: 10,
            total: rows.length,
            lastPage: Math.max(1, Math.ceil(rows.length / 10)),
            from: rows.length ? 1 : null,
            to: rows.length ? Math.min(rows.length, 10) : null,
        },
        rows,
        state: {
            filters: {},
            search: '',
            sort: '-created_at',
            visibleColumns: columns.map((column) => column.key),
        },
    }
})

function save(): void {
    if (!canSave.value) return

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
        onError: (errors) => {
            const invalidChannels = channels.filter((channel) =>
                Object.keys(errors).some((key) =>
                    key.startsWith(`${channel}_`),
                ),
            )
            if (
                configurationVisible.value &&
                invalidChannels.includes(configurationChannel.value)
            ) {
                return
            }
            const firstInvalidChannel = invalidChannels[0]
            if (firstInvalidChannel) openConfiguration(firstInvalidChannel)
        },
    })
}

async function test(channel: Channel): Promise<void> {
    if (!canTest(channel)) return
    testing.value = channel
    try {
        const delivery = await testForm.submit(settingsRoutes.test(channel), {
            headers: { Accept: 'application/json' },
        })
        testRequests.get(channel)?.abort()
        testRequests.delete(channel)
        testIds.value[channel] = delivery.id
        testDeliveries.value[channel] = delivery
        toast.add({
            detail: trans('notifications.test_queued'),
            life: 3500,
            severity: 'success',
        })
        router.reload({ only: ['notificationDeliveries'], showProgress: false })
    } catch {
        toast.add({
            detail: trans('notifications.test_request_failed'),
            life: 3500,
            severity: 'error',
        })
    } finally {
        testing.value = null
    }
}
</script>

<template>
    <div class="cp-settings-card-stack">
        <form @submit.prevent="save">
            <section class="cp-section cp-section--sticky-actions">
                <div class="cp-section__body">
                    <h2
                        class="mb-3 text-lg font-semibold text-[var(--cp-text-primary)]"
                    >
                        {{ $t('notifications.title') }}
                    </h2>
                    <div class="grid gap-2">
                        <section
                            v-for="{ channel, icon } in channelCards"
                            :key="channel"
                            class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 rounded-[var(--cp-radius-md)] border border-[var(--cp-surface-border)] bg-[var(--cp-surface-panel)] px-3 py-2"
                        >
                            <div class="flex min-w-0 items-center gap-2">
                                <div
                                    class="flex size-8 shrink-0 items-center justify-center rounded-[var(--cp-radius-md)] bg-[var(--cp-surface-muted)] text-[var(--cp-text-primary)]"
                                >
                                    <AppIcon :name="icon" />
                                </div>
                                <div
                                    class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1"
                                >
                                    <label
                                        :for="`notification-${channel}-enabled`"
                                        class="text-sm font-semibold text-[var(--cp-text-primary)]"
                                    >
                                        {{ $t(`notifications.${channel}`) }}
                                    </label>
                                    <Tag
                                        class="min-w-0 whitespace-normal text-xs"
                                        :severity="
                                            statusSeverity(
                                                channelStatus(channel),
                                            )
                                        "
                                        :value="
                                            $t(
                                                `notifications.${channelStatus(channel)}`,
                                            )
                                        "
                                    />
                                </div>
                            </div>
                            <div class="flex items-center gap-2">
                                <Button
                                    v-if="channel !== 'in_app'"
                                    type="button"
                                    severity="secondary"
                                    outlined
                                    size="small"
                                    aria-haspopup="dialog"
                                    :aria-label="configureLabel(channel)"
                                    :title="configureLabel(channel)"
                                    class="size-9 shrink-0"
                                    :disabled="form.processing"
                                    @click="openConfiguration(channel)"
                                >
                                    <template #icon>
                                        <AppIcon name="settings" />
                                    </template>
                                </Button>
                                <ToggleSwitch
                                    :input-id="`notification-${channel}-enabled`"
                                    :pt="{
                                        input: {
                                            'aria-describedby': `notification-${channel}-description`,
                                        },
                                    }"
                                    v-model="form[`${channel}_enabled`]"
                                    :disabled="
                                        form.processing || testing !== null
                                    "
                                    class="shrink-0"
                                />
                            </div>
                            <p
                                :id="`notification-${channel}-description`"
                                class="col-span-full text-sm text-[var(--cp-text-muted)] sm:pl-10"
                            >
                                {{ $t(`notifications.${channel}_description`) }}
                            </p>
                        </section>
                    </div>
                    <div
                        class="cp-settings-group-panel__actions cp-settings-group-panel__actions--sticky"
                    >
                        <Button
                            type="submit"
                            :loading="form.processing"
                            :disabled="!canSave"
                        >
                            <AppIcon name="save" />
                            <span>{{ $t('common.ui.save') }}</span>
                        </Button>
                    </div>
                </div>
            </section>
        </form>
        <Dialog
            v-model:visible="configurationVisible"
            modal
            :draggable="false"
            :closable="!form.processing"
            :close-on-escape="!form.processing"
            :header="configurationTitle"
            class="w-[min(34rem,calc(100vw-2rem))]"
        >
            <form class="grid gap-4" @submit.prevent="save">
                <fieldset
                    :disabled="form.processing || testing !== null"
                    class="grid min-w-0 gap-4"
                >
                    <template v-if="configurationChannel === 'gotify'">
                        <div class="grid gap-2">
                            <label for="notification-gotify-url">
                                {{ $t('notifications.url') }}
                            </label>
                            <InputText
                                id="notification-gotify-url"
                                v-model="form.gotify_url"
                                type="url"
                                placeholder="https://gotify.example.com"
                                :invalid="!!form.errors.gotify_url"
                                :aria-describedby="
                                    form.errors.gotify_url
                                        ? 'notification-gotify-url-error'
                                        : undefined
                                "
                                fluid
                            />
                            <Message
                                v-if="form.errors.gotify_url"
                                id="notification-gotify-url-error"
                                severity="error"
                                size="small"
                                variant="simple"
                            >
                                {{ form.errors.gotify_url }}
                            </Message>
                        </div>
                        <div class="grid gap-2">
                            <label for="notification-gotify-token">
                                {{ $t('notifications.token') }}
                            </label>
                            <InputText
                                id="notification-gotify-token"
                                v-model="form.gotify_token"
                                type="password"
                                autocomplete="new-password"
                                :invalid="!!form.errors.gotify_token"
                                :aria-describedby="
                                    form.errors.gotify_token
                                        ? 'notification-gotify-token-error'
                                        : settings?.has_gotify_token
                                          ? 'notification-gotify-token-help'
                                          : undefined
                                "
                                fluid
                            />
                            <p
                                v-if="settings?.has_gotify_token"
                                id="notification-gotify-token-help"
                                class="text-sm text-[var(--cp-text-muted)]"
                            >
                                {{ $t('notifications.token_saved') }}
                            </p>
                            <Message
                                v-if="form.errors.gotify_token"
                                id="notification-gotify-token-error"
                                severity="error"
                                size="small"
                                variant="simple"
                            >
                                {{ form.errors.gotify_token }}
                            </Message>
                        </div>
                        <label
                            v-if="settings?.has_gotify_token"
                            class="flex items-center gap-2 text-sm"
                        >
                            <Checkbox
                                v-model="form.clear_gotify_token"
                                binary
                            />
                            {{ $t('notifications.clear_token') }}
                        </label>
                    </template>
                    <div v-else class="grid gap-2">
                        <label for="notification-mail-recipients">
                            {{ $t('notifications.recipients') }}
                        </label>
                        <Textarea
                            id="notification-mail-recipients"
                            v-model="recipients"
                            rows="5"
                            :invalid="recipientErrors.length > 0"
                            :aria-describedby="
                                recipientErrors.length > 0
                                    ? 'notification-mail-recipients-help notification-mail-recipients-errors'
                                    : 'notification-mail-recipients-help'
                            "
                            fluid
                        />
                        <p
                            id="notification-mail-recipients-help"
                            class="text-sm text-[var(--cp-text-muted)]"
                        >
                            {{ $t('notifications.recipients_help') }}
                        </p>
                        <div
                            v-if="recipientErrors.length"
                            id="notification-mail-recipients-errors"
                        >
                            <Message
                                v-for="[field, error] in recipientErrors"
                                :key="field"
                                severity="error"
                                size="small"
                                variant="simple"
                            >
                                {{ error }}
                            </Message>
                        </div>
                    </div>
                </fieldset>

                <div
                    v-if="testIds[configurationChannel]"
                    class="grid gap-2 rounded-[var(--cp-radius-md)] border border-[var(--cp-surface-border)] bg-[var(--cp-surface-muted)] p-3 text-sm"
                    aria-live="polite"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <span class="font-medium">{{
                            $t('notifications.test_feedback')
                        }}</span>
                        <Tag
                            v-if="testDelivery(configurationChannel)"
                            :severity="
                                statusSeverity(
                                    testDelivery(configurationChannel)!.status,
                                )
                            "
                            :value="
                                $t(
                                    `notifications.status_${testDelivery(configurationChannel)!.status}`,
                                )
                            "
                        />
                    </div>
                    <p
                        v-if="testDelivery(configurationChannel)?.last_error"
                        class="break-words text-[var(--cp-text-muted)]"
                    >
                        {{ testDelivery(configurationChannel)?.last_error }}
                    </p>
                    <p
                        v-else-if="!testDelivery(configurationChannel)"
                        class="text-[var(--cp-text-muted)]"
                    >
                        {{ $t('notifications.test_status_unavailable') }}
                    </p>
                </div>

                <div
                    class="grid gap-3 border-t border-[var(--cp-surface-border)] pt-4"
                >
                    <p
                        v-if="
                            dirty ||
                            channelStatus(configurationChannel) !== 'configured'
                        "
                        class="text-sm text-[var(--cp-text-muted)]"
                    >
                        {{
                            $t(
                                dirty
                                    ? 'notifications.save_before_test'
                                    : 'notifications.test_channel_first',
                            )
                        }}
                    </p>
                    <p v-else class="text-sm text-[var(--cp-text-muted)]">
                        {{ $t('notifications.worker_hint') }}
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <Button
                            type="button"
                            severity="secondary"
                            outlined
                            :label="$t('notifications.test')"
                            :loading="testing === configurationChannel"
                            :disabled="!canTest(configurationChannel)"
                            @click="test(configurationChannel)"
                        />
                        <Button
                            type="submit"
                            :loading="form.processing"
                            :disabled="!canSave"
                        >
                            <AppIcon name="save" />
                            <span>{{ $t('common.ui.save') }}</span>
                        </Button>
                    </div>
                </div>
            </form>
        </Dialog>

        <section class="cp-section cp-section--sticky-table">
            <div class="cp-section__header">
                <h2 class="text-lg font-semibold text-[var(--cp-text-primary)]">
                    {{ $t('notifications.deliveries') }}
                </h2>
                <p
                    v-if="deliveryTable.rows.length === 0"
                    class="text-sm text-[var(--cp-text-muted)]"
                >
                    {{ $t('notifications.deliveries_empty') }}
                </p>
            </div>
            <div v-if="deliveryTable.rows.length > 0" class="cp-section__body">
                <TableBuilderDataTable
                    :schema="deliveryTable"
                    :empty-message="$t('notifications.deliveries_empty')"
                >
                    <template #cell-channel="{ row }">{{
                        row.channelLabel
                    }}</template>
                    <template #cell-status="{ row }"
                        ><Tag
                            :severity="statusSeverity(String(row.status))"
                            :value="String(row.statusLabel)"
                    /></template>
                    <template #cell-created_at="{ row }">{{
                        formatDateTime(
                            typeof row.created_at === 'string'
                                ? row.created_at
                                : null,
                        )
                    }}</template>
                    <template #cell-sent_at="{ row }">{{
                        formatDateTime(
                            typeof row.sent_at === 'string'
                                ? row.sent_at
                                : null,
                        )
                    }}</template>
                    <template #cell-last_error="{ row }">
                        <details
                            v-if="row.last_error"
                            class="max-w-sm break-words whitespace-normal"
                        >
                            <summary class="cursor-pointer text-sm font-medium">
                                {{ $t('notifications.delivery_error') }}
                            </summary>
                            <p
                                class="mt-2 whitespace-pre-wrap text-sm text-[var(--cp-text-muted)]"
                            >
                                {{ row.last_error }}
                            </p>
                        </details>
                        <span v-else>—</span>
                    </template>
                </TableBuilderDataTable>
            </div>
        </section>
    </div>
</template>
