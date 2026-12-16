const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const ts = require('typescript')
const vue = require('vue')

test('keeps the embedded Horizon dashboard in the CorePanel theme', async () => {
    const source = fs.readFileSync(
        `${__dirname}/../../resources/js/pages/Admin/Administration/components/HorizonTab.vue`,
        'utf8',
    )
    const script = source.split('<script setup lang="ts">')[1].split('</script>')[0]
    const effectiveColorMode = vue.ref('light')
    const isDarkMode = vue.computed(() => effectiveColorMode.value === 'dark')
    const darkStyles = { media: 'all' }
    let switchHidden = false
    const dashboard = {
        body: { style: {} },
        documentElement: { style: {} },
        querySelector(selector) {
            if (selector === 'style[data-scheme="dark"]') return darkStyles
            if (selector === 'button[title="Switch Theme"]') {
                return { setAttribute: (name) => { switchHidden = name === 'hidden' } }
            }
        },
    }
    let onMutation
    let disconnected = false
    let unmount
    const context = {
        exports: {},
        defineProps: () => ({}),
        require: (name) => {
            if (name === 'vue') return { ...vue, onBeforeUnmount: (fn) => { unmount = fn } }
            if (name.endsWith('/useColorMode')) return { useColorMode: () => ({ effectiveColorMode, isDarkMode }) }
            return {}
        },
        getComputedStyle: () => ({
            backgroundColor: isDarkMode.value ? 'rgb(24, 24, 27)' : 'rgb(255, 255, 255)',
        }),
        MutationObserver: class {
            constructor(callback) { onMutation = callback }
            observe() {}
            disconnect() { disconnected = true }
        },
    }
    const scope = vue.effectScope()
    scope.run(() => vm.runInNewContext(ts.transpileModule(
        script + '\nexports.frame = frame; exports.onDashboardLoad = onDashboardLoad;',
        { compilerOptions: { module: ts.ModuleKind.CommonJS } },
    ).outputText, context))

    context.exports.frame.value = { contentDocument: dashboard }
    context.exports.onDashboardLoad()
    assert.equal(switchHidden, true)
    assert.equal(darkStyles.media, 'not all')
    assert.equal(dashboard.body.style.backgroundColor, 'rgb(255, 255, 255)')

    effectiveColorMode.value = 'dark'
    await vue.nextTick()
    assert.equal(darkStyles.media, 'all')
    assert.equal(dashboard.documentElement.style.colorScheme, 'dark')
    assert.equal(dashboard.body.style.backgroundColor, 'rgb(24, 24, 27)')

    darkStyles.media = 'not all'
    onMutation()
    assert.equal(darkStyles.media, 'all')

    unmount()
    assert.equal(disconnected, true)
    scope.stop()
})
