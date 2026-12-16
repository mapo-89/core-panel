const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const ts = require('typescript')
const vue = require('vue')

test('refreshes the bell after a saved channel change without waiting for a poll', async () => {
    const source = fs.readFileSync(
        `${__dirname}/../../resources/js/layouts/components/NotificationBell.vue`,
        'utf8',
    )
    const script = source
        .split('<script setup lang="ts">')[1]
        .split('</script>')[0]
    const page = vue.reactive({
        props: { notificationSettings: { in_app_enabled: true } },
    })
    const requests = []
    let mount
    let unmount
    let poll
    const modules = {
        vue: {
            ...vue,
            onMounted: (callback) => {
                mount = callback
            },
            onBeforeUnmount: (callback) => {
                unmount = callback
            },
        },
        '@inertiajs/vue3': { usePage: () => page },
        '@core-panel/composables/useDateTime': { useDateTime: () => ({}) },
        'primevue/useconfirm': { useConfirm: () => ({}) },
        '@/routes/profile/notifications': {
            default: { index: { url: () => '/notifications' } },
        },
    }
    const context = {
        exports: {},
        require: (name) => modules[name] ?? {},
        AbortController,
        document: { hidden: false },
        setInterval: (callback) => {
            poll = callback
            return 1
        },
        clearInterval() {},
        fetch: (_url, { signal }) =>
            new Promise((resolve) => {
                requests.push({
                    signal,
                    respond: (inApp) =>
                        resolve({
                            ok: true,
                            json: async () => ({
                                items: [],
                                unread: 0,
                                has_read: false,
                                has_history: false,
                                channels: { in_app: inApp },
                            }),
                        }),
                })
            }),
    }
    const scope = vue.effectScope()
    scope.run(() =>
        vm.runInNewContext(
            ts.transpileModule(script + '\nexports.enabled = enabled;', {
                compilerOptions: {
                    module: ts.ModuleKind.CommonJS,
                    esModuleInterop: false,
                },
            }).outputText,
            context,
        ),
    )
    const { enabled } = context.exports
    const tick = () => new Promise((resolve) => setImmediate(resolve))

    try {
        mount()
        requests[0].respond(true)
        await tick()
        assert.equal(enabled.value, true)

        page.props = { notificationSettings: { in_app_enabled: true } }
        await vue.nextTick()
        assert.equal(requests.length, 1)

        poll()
        const olderPoll = requests[1]
        page.props = { notificationSettings: { in_app_enabled: false } }
        await vue.nextTick()
        assert.equal(requests.length, 3)
        assert.equal(olderPoll.signal.aborted, true)
        requests[2].respond(false)
        await tick()
        olderPoll.respond(true)
        await tick()
        assert.equal(enabled.value, false)

        page.props = { notificationSettings: { in_app_enabled: true } }
        await vue.nextTick()
        assert.equal(requests.length, 4)
        requests[3].respond(true)
        await tick()
        assert.equal(enabled.value, true)
    } finally {
        unmount()
        scope.stop()
    }
})
