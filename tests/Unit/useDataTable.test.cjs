const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const ts = require('typescript')
const vue = require('vue')

function setup(mode = 'remote', rows = [], url = '/users', tab = undefined) {
    const requests = []
    const timers = new Map()
    const cleanups = []
    const schema = vue.ref({
        mode, columns: [{ key: 'name', searchable: true, visible: true }], rows, actions: [], bulkActions: [],
        state: { search: '', filters: {}, sort: '', visibleColumns: [] },
        pagination: { page: 1, perPage: 10, lastPage: 1 },
    })
    const source = fs.readFileSync(`${__dirname}/../../resources/js/components/TableBuilder/useDataTable.ts`, 'utf8')
    const context = {
        exports: {},
        URLSearchParams,
        require: (name) => name === 'vue'
            ? { ...vue, onBeforeUnmount: (fn) => cleanups.push(fn) }
            : { usePage: () => ({ url }), router: {
                get: (url, data, options) => {
                    const request = { data, options, cancelled: false }
                    requests.push(request)
                    options.onCancelToken?.({ cancel: () => { request.cancelled = true } })
                },
            } },
        setTimeout: (fn) => { const id = Symbol(); timers.set(id, fn); return id },
        clearTimeout: (id) => timers.delete(id),
    }
    vm.runInNewContext(ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.CommonJS },
    }).outputText, context)
    const scope = vue.effectScope()
    const table = scope.run(() => context.exports.useDataTable(schema, {tab}))
    return { table, requests, schema, timers,
        flush: () => { for (const [id, fn] of timers) { timers.delete(id); fn() } },
        dispose: () => { cleanups.forEach((fn) => fn()); scope.stop() },
    }
}

test('keeps newer input when an older search response arrives', async () => {
    const s = setup()
    s.table.setSearch('a')
    s.flush()
    s.table.setSearch('abc')
    assert.equal(s.requests[0].cancelled, true)
    s.schema.value.state = { ...s.schema.value.state, search: 'a' }
    await vue.nextTick()
    assert.equal(s.table.search.value, 'abc')
    s.flush()
    assert.equal(s.requests.at(-1).data.search, 'abc')
    s.dispose()
})

test('coalesces typing and cancels pending searches on unmount', () => {
    const s = setup()
    s.table.setSearch('a')
    s.table.setSearch('ab')
    s.flush()
    assert.equal(s.requests.length, 1)
    assert.equal(s.requests[0].data.search, 'ab')
    s.table.setSearch('abc')
    s.dispose()
    s.flush()
    assert.equal(s.requests.length, 1)
})

test('accepts server search changes when there is no newer input', async () => {
    const s = setup()
    s.schema.value.state = { ...s.schema.value.state, search: 'restored' }
    await vue.nextTick()
    assert.equal(s.table.search.value, 'restored')
    s.dispose()
})


test('retains the selected page size when search, sort or filters change', async () => {
    const s = setup()
    s.schema.value.pagination = { ...s.schema.value.pagination, perPage: 25 }
    await vue.nextTick()
    s.table.setSearch('Anna')
    s.flush()
    assert.equal(s.requests.at(-1).data.per_page, 25)
    s.table.setSort('name', 1)
    assert.equal(s.requests.at(-1).data.per_page, 25)
    s.table.setFilter('name', 'Anna')
    assert.equal(s.requests.at(-1).data.per_page, 25)
    s.dispose()
})


test('preserves a newly selected page size before the response arrives', () => {
    const s = setup()
    s.table.setPage({ page: 0, rows: 25 })
    s.table.setSearch('Anna')
    s.flush()
    assert.equal(s.requests[0].data.per_page, 25)
    assert.equal(s.requests.at(-1).data.per_page, 25)
    s.dispose()
})

test('keeps all selected on remote search and resets to the first page', async () => {
    const s = setup()
    s.table.setPage({ page: 4, rows: 'all' })
    assert.equal(s.requests[0].data.page, 1)
    assert.equal(s.requests[0].data.per_page, 'all')
    s.schema.value.pagination = { page: 1, perPage: 100, lastPage: 1, total: 100, showAll: true, canShowAll: true }
    await vue.nextTick()
    s.table.setSearch('match')
    s.flush()
    assert.equal(s.requests.at(-1).data.per_page, 'all')
    s.table.setPage({ page: 0, rows: 10 })
    assert.equal(s.requests.at(-1).data.per_page, 10)
    s.dispose()
})


test('shows all local filtered rows and preserves choice as rows change', async () => {
    const rows = Array.from({length: 125}, (_, i) => ({id: i, name: i < 120 ? 'match' : 'other'}))
    const s = setup('local', rows)
    assert.equal(s.table.rows.value.length, 10)
    s.table.setPage({page: 3, rows: 'all'})
    assert.equal(s.table.rows.value.length, 125)
    assert.equal(s.table.pagination.value.page, 1)
    s.table.setSearch('match')
    assert.equal(s.table.rows.value.length, 120)
    assert.equal(s.table.pagination.value.showAll, true)
    s.table.setSearch('missing')
    assert.equal(s.table.rows.value.length, 0)
    assert.equal(s.table.pagination.value.perPage, 1)
    s.table.setSearch('')
    s.schema.value.rows = rows.slice(0, 15)
    await vue.nextTick()
    assert.equal(s.table.rows.value.length, 15)
    assert.equal(s.table.pagination.value.showAll, true)
    s.table.setPage({page: 0, rows: 10})
    assert.equal(s.table.rows.value.length, 10)
    s.dispose()
})

test('requires the remote response to confirm all instead of trusting the URL', async () => {
    const s = setup('remote', [{name: 'Anna'}], '/users?per_page=all')
    assert.notEqual(s.table.pagination.value.showAll, true)
    assert.notEqual(s.table.pagination.value.canShowAll, true)
    s.table.setPage({page: 2, rows: 10})
    assert.equal(s.requests[0].data.page, 3)

    s.schema.value.pagination = {page: 1, perPage: 100, lastPage: 1, total: 100, showAll: true, canShowAll: true}
    await vue.nextTick()
    assert.equal(s.table.pagination.value.showAll, true)
    s.schema.value.pagination = {page: 1, perPage: 10, lastPage: 11, total: 101, showAll: false, canShowAll: false}
    await vue.nextTick()
    assert.equal(s.table.pagination.value.showAll, false)
    s.table.setSearch('match')
    s.flush()
    assert.equal(s.requests.at(-1).data.per_page, 10)
    s.dispose()
})

test('uses the table tab for paging and searching even if the Inertia URL is stale', () => {
    for (const url of ['/admin/logs', '/admin/logs?tab=activity']) {
        const s = setup('remote', [], url, 'authentication')
        s.table.setPage({page: 0, rows: 'all'})
        assert.equal(s.requests[0].data.tab, 'authentication')
        assert.equal(s.requests[0].data.per_page, 'all')
        s.table.setSearch('Ada')
        s.flush()
        assert.equal(s.requests.at(-1).data.tab, 'authentication')
        s.dispose()
    }
})
