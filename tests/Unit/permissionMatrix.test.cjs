const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const ts = require('typescript')
const vue = require('vue')

function matrix(permissions) {
    const source = fs.readFileSync(
        `${__dirname}/../../resources/js/components/PermissionMatrix.vue`,
        'utf8',
    )
    const script = source.split('<script setup lang="ts">')[1].split('</script>')[0]
    const context = {
        exports: {},
        defineProps: () => ({ permissions, permissionGroups: {} }),
        defineModel: () => vue.ref([]),
        require: (name) => name === 'vue' ? vue : {},
    }
    vm.runInNewContext(ts.transpileModule(
        script + '\nexports.groups = groups.value; exports.columns = columns.value;',
        { compilerOptions: { module: ts.ModuleKind.CommonJS } },
    ).outputText, context)

    return context.exports
}

test('displays complete labels and groups using server-provided keys', () => {
    const { groups, columns } = matrix(['Internal', 'External'].map((scope) => {
        const resource = `reports.${scope.toLowerCase()}`
        return {
            name: `${resource}.review.external`,
            group: 'reports',
            label: `Reports - ${scope} - Review - External`,
            resource,
            ability: 'review.external',
            resourceLabel: `Reports - ${scope}`,
            abilityLabel: 'Review - External',
        }
    }))

    assert.equal(groups[0].resources.length, 2)
    assert.equal(groups[0].resources[0].label, 'Reports - External')
    assert.equal(groups[0].resources[1].label, 'Reports - Internal')
    assert.equal(columns.length, 1)
    assert.equal(columns[0].ability, 'review.external')
    assert.equal(columns[0].label, 'Review - External')
    assert.equal(columns[0].names.length, 2)
})

test('accepts a legacy permission payload without separate labels', () => {
    const { groups, columns } = matrix([
        { name: 'reports.view', group: 'reports', label: 'Reports - View' },
    ])

    assert.equal(groups[0].resources[0].label, 'Reports')
    assert.equal(columns[0].ability, 'view')
    assert.equal(columns[0].label, 'View')
})
