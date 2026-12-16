const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const ts = require('typescript')
const vue = require('vue')
const { compileScript, parse } = require('@vue/compiler-sfc')

function mountNotifications({ deliveries = [], profile } = {}) {
    const component = profile
        ? 'PersonalNotificationsTab'
        : 'NotificationSettingsTab'
    const source = fs.readFileSync(
        `${__dirname}/../../resources/js/pages/Admin/Settings/components/${component}.vue`,
        'utf8',
    )
    const { descriptor } = parse(source)
    const { content } = compileScript(descriptor, {
        id: 'notification-settings',
        inlineTemplate: true,
    })
    let submission
    let defaults = {}
    let transform = (data) => data
    const form = {
        errors: {},
        get isDirty() {
            return Object.keys(defaults).some(
                (field) =>
                    JSON.stringify(this[field]) !==
                    JSON.stringify(defaults[field]),
            )
        },
        defaults(data = this.data()) {
            defaults = structuredClone(data)
        },
        data() {
            return Object.fromEntries(
                Object.keys(defaults).map((field) => [
                    field,
                    vue.toRaw(this[field]),
                ]),
            )
        },
        reset(...fields) {
            for (const field of fields.length
                ? fields
                : Object.keys(defaults)) {
                this[field] = structuredClone(defaults[field])
            }
        },
        resetAndClearErrors(...fields) {
            this.reset(...fields)
            for (const field of fields) delete this.errors[field]
        },
        transform(callback) {
            transform = callback
            return this
        },
        put(url, options) {
            submission = { url, options, data: transform(this.data()) }
        },
    }
    const trans = (key, values) => (values ? `${key} ${values.channel}` : key)
    const emptyComponent = () => null
    const modules = {
        vue,
        '@inertiajs/vue3': {
            useForm: (data) => {
                form.defaults(data)
                return vue.reactive(Object.assign(form, data))
            },
            useHttp: () => ({ cancel() {} }),
            usePoll: () => ({ start() {}, stop() {} }),
        },
        '@vueuse/core': { useIntervalFn: () => ({}) },
        'laravel-vue-i18n': { trans },
        'primevue/usetoast': { useToast: () => ({}) },
        '@core-panel/composables/useDateTime': { useDateTime: () => ({}) },
        '@core-panel/components/TableBuilder/DataTable.vue': {
            default: () => vue.h('div', { id: 'delivery-table' }),
        },
        '@/routes/core-panel/settings/notifications': {
            default: { update: { url: () => '/settings/notifications' } },
        },
        '@/routes/profile/notifications': {
            default: {
                index: { url: () => '/profile/notifications' },
                update: { url: () => '/profile/notifications' },
            },
        },
    }
    const context = {
        exports: {},
        require: (name) => modules[name] ?? { default: emptyComponent },
        AbortController,
        fetch: async () => ({
            ok: true,
            json: async () => structuredClone(profile),
        }),
    }
    vm.runInNewContext(
        ts.transpileModule(content, {
            compilerOptions: {
                module: ts.ModuleKind.CommonJS,
                esModuleInterop: false,
            },
        }).outputText,
        context,
    )

    const createNode = (tag) => ({ tag, attrs: {}, children: [] })
    const renderer = vue.createRenderer({
        createElement: createNode,
        createComment: () => createNode('#comment'),
        createText: () => createNode('#text'),
        setText() {},
        setElementText(node, value) {
            node.text = value
        },
        patchProp: (node, key, _old, value) => {
            node.attrs[key] = value
        },
        parentNode: (node) => node.parent,
        nextSibling: (node) =>
            node.parent?.children[node.parent.children.indexOf(node) + 1],
        insert(node, parent, anchor) {
            node.parent = parent
            const index =
                anchor == null
                    ? parent.children.length
                    : parent.children.indexOf(anchor)
            parent.children.splice(index, 0, node)
        },
        remove(node) {
            node.parent.children.splice(node.parent.children.indexOf(node), 1)
        },
    })
    const app = renderer.createApp(
        context.exports.default,
        profile ? undefined : { settings: null, deliveries },
    )
    app.config.globalProperties.$t = trans
    app.component('Button', (_, { attrs, slots }) =>
        vue.h('button', attrs, [
            ...(slots.default?.() ?? []),
            ...(slots.icon?.() ?? []),
        ]),
    )
    app.component('Dialog', {
        props: ['visible', 'header'],
        render() {
            if (this.visible)
                return vue.h(
                    'dialog',
                    { header: this.header },
                    this.$slots.default(),
                )
        },
    })
    app.component('InputText', (_, { attrs }) => vue.h('input', attrs))
    app.component('Textarea', (_, { attrs }) => vue.h('textarea', attrs))
    for (const component of [
        'ToggleSwitch',
        'Tag',
        'Message',
        'Checkbox',
        'Skeleton',
    ]) {
        app.component(component, emptyComponent)
    }
    const root = createNode('root')
    app.mount(root)

    const descendants = (node) => [node, ...node.children.flatMap(descendants)]
    return {
        app,
        find: (predicate) => descendants(root).find(predicate),
        submission: () => submission,
    }
}

test('opens the configuration for each channel from its icon button', async () => {
    const { app, find } = mountNotifications()
    const gear = (channel) =>
        find(
            (node) =>
                node.attrs['aria-label'] ===
                `notifications.configure_channel notifications.${channel}`,
        )

    assert.equal(gear('in_app'), undefined)
    gear('mail').attrs.onClick()
    await vue.nextTick()
    assert.ok(find((node) => node.attrs.id === 'notification-mail-recipients'))
    assert.equal(
        find((node) => node.attrs.id === 'notification-gotify-url'),
        undefined,
    )

    gear('gotify').attrs.onClick()
    await vue.nextTick()
    assert.ok(find((node) => node.attrs.id === 'notification-gotify-url'))
    assert.ok(find((node) => node.attrs.id === 'notification-gotify-token'))
    assert.equal(
        find((node) => node.attrs.id === 'notification-mail-recipients'),
        undefined,
    )
    app.unmount()
})

test('opens the matching configuration after a save fails validation', async () => {
    const { app, find, submission } = mountNotifications()
    const mailGear = find(
        (node) =>
            node.attrs['aria-label'] ===
            'notifications.configure_channel notifications.mail',
    )
    mailGear.attrs.onClick()
    await vue.nextTick()

    const recipients = find(
        (node) => node.attrs.id === 'notification-mail-recipients',
    )
    recipients.attrs['onUpdate:modelValue']('admin@example.test')
    await vue.nextTick()

    const modal = find((node) => node.tag === 'dialog')
    modal.children
        .find((node) => node.tag === 'form')
        .attrs.onSubmit({ preventDefault() {} })
    assert.equal(submission().url, '/settings/notifications')

    submission().options.onError({ gotify_url: 'Required' })
    await vue.nextTick()
    assert.ok(find((node) => node.attrs.id === 'notification-gotify-url'))
    app.unmount()
})

test('shows a compact empty state and renders the table for recorded deliveries', () => {
    const empty = mountNotifications()
    assert.ok(
        empty.find((node) => node.text === 'notifications.deliveries_empty'),
    )
    assert.equal(
        empty.find((node) => node.attrs.id === 'delivery-table'),
        undefined,
    )
    empty.app.unmount()

    const withDelivery = mountNotifications({
        deliveries: [{ id: 'sent-mail', channel: 'mail', status: 'sent' }],
    })
    assert.ok(withDelivery.find((node) => node.attrs.id === 'delivery-table'))
    assert.ok(
        withDelivery.find((node) =>
            node.attrs.class?.split(' ').includes('cp-section--sticky-table'),
        ),
    )
    assert.equal(
        withDelivery.find(
            (node) => node.text === 'notifications.deliveries_empty',
        ),
        undefined,
    )
    withDelivery.app.unmount()
})

test('edits the personal Gotify token in a dialog and discards a cancelled draft', async () => {
    const server = 'https://gotify.example.test'
    const profile = {
        channels: { in_app: true, mail: false, gotify: true },
        preferences: {
            login: { in_app: true, mail: false, gotify: false },
            operational: { in_app: true, mail: false, gotify: true },
        },
        gotify: { server_url: server, has_token: false, configured: false },
    }
    const { app, find, submission } = mountNotifications({ profile })
    await new Promise((resolve) => setImmediate(resolve))

    const tokenField = () =>
        find((node) => node.attrs.id === 'profile-gotify-token')
    const gear = () => find((node) => node.attrs['aria-haspopup'] === 'dialog')
    const channelLabel = (channel) =>
        find(
            (node) =>
                node.attrs.for === `personal-notification-login-${channel}`,
        )
    assert.ok(gear())
    assert.ok(channelLabel('in_app'))
    assert.equal(channelLabel('mail'), undefined)
    assert.equal(channelLabel('gotify'), undefined)
    assert.equal(tokenField(), undefined)
    gear().attrs.onClick()
    await vue.nextTick()
    tokenField().attrs['onUpdate:modelValue']('discarded-draft')

    find((node) => node.attrs.label === 'common.ui.cancel').attrs.onClick()
    await vue.nextTick()
    assert.equal(tokenField(), undefined)
    assert.equal(submission(), undefined)

    gear().attrs.onClick()
    await vue.nextTick()
    assert.equal(tokenField().attrs.modelValue, '')
    tokenField().attrs['onUpdate:modelValue']('synthetic-profile-token')
    await vue.nextTick()

    const dialog = find((node) => node.tag === 'dialog')
    dialog.children
        .find((node) => node.tag === 'form')
        .attrs.onSubmit({ preventDefault() {} })
    assert.equal(submission().url, '/profile/notifications')
    assert.equal(submission().data.gotify_token, 'synthetic-profile-token')
    assert.equal(submission().data.gotify_server, server)
    assert.equal(submission().data.operational.gotify, true)

    profile.gotify.has_token = true
    profile.gotify.configured = true
    await submission().options.onSuccess()
    await vue.nextTick()
    assert.equal(tokenField(), undefined)
    assert.ok(gear())
    assert.ok(channelLabel('gotify'))
    assert.equal(channelLabel('mail'), undefined)
    app.unmount()
})

test('omits the event form when no profile notification channel is available', async () => {
    const { app, find } = mountNotifications({
        profile: {
            channels: { in_app: false, mail: false, gotify: false },
            preferences: {
                login: { in_app: true, mail: true, gotify: true },
                operational: { in_app: true, mail: true, gotify: true },
            },
            gotify: { server_url: null, has_token: false, configured: false },
        },
    })
    await new Promise((resolve) => setImmediate(resolve))

    assert.ok(
        find((node) => node.text === 'notifications.no_available_channels'),
    )
    assert.equal(
        find((node) => node.tag === 'form'),
        undefined,
    )
    assert.equal(
        find((node) => node.attrs['aria-haspopup'] === 'dialog'),
        undefined,
    )
    app.unmount()
})
