<script setup lang="ts">
import type { RequestPayload } from '@inertiajs/core'
import { Head, Link, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import { trans } from 'laravel-vue-i18n'

import FormRenderer from '@core-panel/components/FormBuilder/FormRenderer.vue'
import forms from '@/routes/core-panel/forms'
import publicForms from '@/routes/core-panel/forms/public'
import type {
    FormErrors,
    FormModel,
    FormRecord,
} from '@core-panel/types/core-panel'

const props = withDefaults(
    defineProps<{
        form: FormRecord
        public?: boolean
    }>(),
    {
        public: false,
    },
)

const formState = ref<FormModel>({})
const errors = ref<FormErrors>({})
const processing = ref(false)
const submitted = ref(false)
const renderKey = ref(0)

function submit(payload: FormModel): void {
    formState.value = payload

    if (!props.public || processing.value) {
        return
    }

    processing.value = true
    submitted.value = false
    errors.value = {}

    router.post(
        publicForms.store.url(props.form.slug),
        payload as RequestPayload,
        {
            preserveScroll: true,
            onError: (validationErrors) => {
                errors.value = validationErrors
            },
            onSuccess: () => {
                submitted.value = true
                formState.value = {}
                renderKey.value++
            },
            onFinish: () => {
                processing.value = false
            },
        },
    )
}
</script>

<template>
    <div
        class="min-h-screen bg-[var(--cp-surface-canvas)] px-4 py-8 text-[var(--cp-text-primary)] md:px-6"
    >
        <Head :title="props.form.name" />

        <div class="grid gap-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="grid gap-2">
                    <h1 class="text-2xl font-semibold">
                        {{ props.form.name }}
                    </h1>
                    <p class="text-sm text-[var(--cp-text-muted)]">
                        {{ props.form.slug }}
                    </p>
                </div>

                <div class="flex gap-2">
                    <Link
                        v-if="!props.public"
                        :href="forms.edit.url(props.form.id)"
                    >
                        <Button
                            :label="trans('common.ui.edit')"
                            severity="secondary"
                            outlined
                        />
                    </Link>
                </div>
            </div>

            <div class="cp-card">
                <Message v-if="submitted" severity="success">{{
                    trans('forms.submitted')
                }}</Message>
                <Message v-if="Object.keys(errors).length" severity="error">{{
                    trans('forms.validation_failed')
                }}</Message>
                <FormRenderer
                    :key="renderKey"
                    :errors="errors"
                    :processing="processing"
                    :model-value="formState"
                    :schema="props.form.schema"
                    :submit-label="trans('common.ui.submit')"
                    @submit="submit"
                    @update:model-value="formState = $event"
                />
            </div>
        </div>
    </div>
</template>
