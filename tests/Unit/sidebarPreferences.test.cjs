const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')
const ts = require('typescript')
const vue = require('vue')

const values = new Map()
const queries = new Map()
const browser = new EventTarget()
browser.localStorage = {
    getItem: key => values.get(key) ?? null,
    setItem: (key, value) => values.set(key, String(value)),
    removeItem: key => values.delete(key),
}
browser.matchMedia = query => {
    if (!queries.has(query)) {
        const media = new EventTarget()
        media.matches = false
        media.media = query
        media.change = matches => {
            media.matches = matches
            media.dispatchEvent(Object.assign(new Event('change'), { matches }))
        }
        queries.set(query, media)
    }
    return queries.get(query)
}
global.window = browser
global.document = {}
if (typeof global.Storage === 'undefined') {
    global.Storage = class Storage {}
}
const vueUse = require('@vueuse/core')

const source = fs.readFileSync(path.resolve(__dirname, '../../resources/js/composables/useSidebar.ts'), 'utf8')
const context = {
    exports: {},
    require: name => name === 'vue' ? vue : vueUse,
}
vm.runInNewContext(ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS },
}).outputText, context)

test('persists the collapsed sidebar preference across instances', async () => {
    values.clear()
    const scope = vue.effectScope()
    try {
        const sidebar = scope.run(() => context.exports.useSidebar())
        assert.equal(sidebar.isCollapsed.value, false)
        sidebar.toggleSidebar()
        await vue.nextTick()
        assert.equal(browser.localStorage.getItem('core-panel.sidebar-collapsed'), 'true')

        const restored = scope.run(() => context.exports.useSidebar())
        assert.equal(restored.isCollapsed.value, true)
        restored.toggleSidebar()
        await vue.nextTick()
        assert.equal(browser.localStorage.getItem('core-panel.sidebar-collapsed'), 'false')
    } finally {
        scope.stop()
    }
})

test('reacts to viewport changes and closes the mobile sidebar', async () => {
    const scope = vue.effectScope()
    try {
        const sidebar = scope.run(() => context.exports.useSidebar())
        const viewport = browser.matchMedia('(max-width: 1023px)')
        viewport.change(true)
        await vue.nextTick()
        assert.equal(sidebar.isMobile.value, true)
        sidebar.toggleSidebar()
        assert.equal(sidebar.isMobileOpen.value, true)

        viewport.change(false)
        await vue.nextTick()
        viewport.change(true)
        await vue.nextTick()
        assert.equal(sidebar.isMobileOpen.value, false)
    } finally {
        scope.stop()
    }
})
