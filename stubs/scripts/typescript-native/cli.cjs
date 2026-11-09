const { spawnSync } = require('node:child_process')
const path = require('node:path')

const packagePath = require.resolve('typescript/package.json')
if (!require(packagePath).version.startsWith('7.')) {
    console.error('Native TypeScript 7 is missing. Run npm install in the host application.')
    process.exit(1)
}

const compiler = path.join(path.dirname(packagePath), 'bin/tsc')
const result = spawnSync(process.execPath, [compiler, ...process.argv.slice(2)], {
    stdio: 'inherit',
})
if (result.error) {
    console.error(result.error.message)
}
if (result.signal) {
    process.kill(process.pid, result.signal)
} else {
    process.exitCode = result.status ?? 1
}
