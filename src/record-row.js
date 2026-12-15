// Forward to the existing detail control so route state, focus restoration
// and role-specific destinations remain owned by the original link.
const control='a,button,input,select,textarea,label,summary,form,[contenteditable],[role="button"],[role="checkbox"],[role="menuitem"],[role="combobox"],[data-no-row-click]'
const link='a.table-link[href^="#/"]:not([download]),button.table-link[type="button"],[data-row-link]'

export function recordTarget(row) {
  // Use source column order even after users move columns or hide the title.
  const targets=Array.from(row.querySelectorAll(link)).filter(el=>el.closest('tr,li')===row)
  const index=el=>el.hasAttribute('data-row-link')?0:Number(el.closest('td')?.dataset.columnSource||1)
  return targets.sort((a,b)=>index(a)-index(b))[0]
}

function openRecord(event,row) {
  if (!row||event.defaultPrevented||event.button!==0||event.altKey||event.ctrlKey||event.metaKey||event.shiftKey) return
  const source=event.target
  if (!row.contains(source)||source.closest(control)&&row.contains(source.closest(control))) return
  const selection=window.getSelection()
  if (selection&&!selection.isCollapsed&&selection.containsNode(row,true)) return
  const primary=recordTarget(row)
  if (!primary||primary.matches(':disabled,[aria-disabled="true"]')) return
  if (primary.tagName==='BUTTON') primary.focus({preventScroll:true})
  primary.click()
}

export function openTableRecord(event) {
  if (event.target.closest('tr')===event.currentTarget) openRecord(event,event.currentTarget)
}

export function openListRecord(event) {
  const item=event.target.closest('li')
  if (item&&event.currentTarget.contains(item)&&!event.target.closest('tr')) openRecord(event,item)
}
