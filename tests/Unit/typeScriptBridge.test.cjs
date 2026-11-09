const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const { spawnSync } = require('node:child_process')

const nativeCompiler = require.resolve('@core-panel/typescript-native')
const vueCompiler = path.join(path.dirname(require.resolve('vue-tsc/package.json')), 'bin/vue-tsc.js')

function run(compiler, args) {
    const result = spawnSync(process.execPath, [compiler, ...args], {
        encoding: 'utf8',
        timeout: 30000,
    })
    assert.ifError(result.error)
    return { status: result.status, output: result.stdout + result.stderr }
}

function fixture(t, filename, content) {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'core-panel-ts7-'))
    t.after(() => fs.rmSync(directory, { recursive: true, force: true }))
    const config = path.join(directory, 'tsconfig.json')
    fs.writeFileSync(config, JSON.stringify({
        compilerOptions: {
            strict: true,
            noEmit: true,
            skipLibCheck: true,
            target: 'ES2022',
            module: 'ESNext',
            moduleResolution: 'Bundler',
            baseUrl: '.',
            ignoreDeprecations: '6.0',
            types: [],
            paths: { vue: [path.dirname(require.resolve('vue/package.json'))] },
        },
        include: [filename],
    }))
    const source = path.join(directory, filename)
    fs.writeFileSync(source, content)
    return { config, source, directory }
}

test('uses native TypeScript 7 alongside the compatible compiler API', () => {
    const native = run(nativeCompiler, ['--version'])
    assert.equal(native.status, 0, native.output)
    assert.match(native.output, /Version 7\./)
    const legacyCompiler = path.join(path.dirname(require.resolve('typescript/package.json')), 'bin/tsc')
    assert.match(run(legacyCompiler, ['--version']).output, /Version 6\./)
    assert.match(require('typescript').version, /^6\./)
    assert.equal(typeof require('typescript').transpileModule, 'function')
})

test('native incremental checks reject new TypeScript errors', t => {
    const files = fixture(t, 'sample.ts', 'export const answer: string = "valid";')
    const nativeConfig = path.join(files.directory, 'tsconfig.native.json')
    fs.copyFileSync(path.resolve(__dirname, '../../stubs/tsconfig.native.json'), nativeConfig)
    const args = ['--pretty', 'false', '-p', nativeConfig, '--incremental', '--tsBuildInfoFile', path.join(files.directory, 'native.tsbuildinfo')]
    const valid = run(nativeCompiler, args)
    assert.equal(valid.status, 0, valid.output)
    fs.writeFileSync(files.source, 'export const answer: string = 42;')
    const invalid = run(nativeCompiler, args)
    assert.notEqual(invalid.status, 0, invalid.output)
    assert.match(invalid.output, /TS2322/)
})

test('the Vue compatibility check still rejects template type errors', t => {
    const files = fixture(t, 'App.vue', '<script setup lang="ts">const label: string = "valid";</script><template>{{ label.toUpperCase() }}</template>')
    const args = ['--pretty', 'false', '-p', files.config]
    const valid = run(vueCompiler, args)
    assert.equal(valid.status, 0, valid.output)
    fs.writeFileSync(files.source, '<script setup lang="ts">const label: string = "valid";</script><template>{{ label.toFixed(2) }}</template>')
    const invalid = run(vueCompiler, args)
    assert.notEqual(invalid.status, 0, invalid.output)
    assert.match(invalid.output, /TS(?:2339|2551)/)
})
