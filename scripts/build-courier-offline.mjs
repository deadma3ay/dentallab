import { createHash } from 'node:crypto'
import { readFile, readdir, writeFile } from 'node:fs/promises'

const shell = await readFile('dist/index.html')
const files = (await readdir('dist/assets')).filter(file => /\.(js|css|woff2)$/.test(file)).sort()
const worker = await readFile('scripts/courier-offline-worker.js', 'utf8')
const revision = createHash('sha256').update(shell).update(files.join('\n')).update(worker).digest('hex').slice(0, 20)
await writeFile('dist/courier-offline.js', `const revision = ${JSON.stringify(revision)}
const assets = ${JSON.stringify(files.map(file => '/assets/' + file))}
${worker}`)
