import assert from 'node:assert/strict'
import { readFileSync, readdirSync } from 'node:fs'

const src = new URL('../src/', import.meta.url)
for (const name of readdirSync(src).filter(n=>/\.jsx?$/.test(n))) {
  const code = readFileSync(new URL(name,src),'utf8')
  assert.doesNotMatch(code,/Где это теперь|Перейти к действию|journalShortcut|helpTopics|findTopics|aria-label="Помощь"/,name)
  assert.doesNotMatch(code,/<Button\b[^<]*>Удалить(?: |<)/,name)
  if (name!=='ui.jsx') assert.doesNotMatch(code,/<Trash2\b/,name)
}
const header = readFileSync(new URL('workspace-help.jsx',src),'utf8')
assert.match(header,/onWorkspace\(space\)/)
assert.match(header,/#\/support/)
assert.match(header,/function ActionHint/)
console.log('PASS workspace header and shared delete actions')
