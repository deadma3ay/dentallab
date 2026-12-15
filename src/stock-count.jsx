import { useEffect, useState } from 'react'
import { ClipboardCheck, RefreshCw, Save } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { useMutation, useQuery } from './api'
import { Problem, date } from './ui'

const keyOf=row=>row.material+':'+(row.lot_id??'new')
function milli(value) {
  const match=/^(\d{1,7})(?:[,.](\d{1,3}))?$/.exec(value.trim())
  return match?Number(match[1])*1000+Number((match[2]||'').padEnd(3,'0')):null
}

export function useStockCount(csrf,onSaved) {
  const [params,setParams]=useState(null)
  const [draft,setDraft]=useState({})
  const [discard,setDiscard]=useState(false)
  const [conflict,setConflict]=useState(false)
  const action=useMutation(csrf)
  const result=useQuery(params?'stock':null,{count:'1'})
  function close() {
    setParams(null)
    setDraft({})
    setDiscard(false)
    setConflict(false)
    action.setError('')
  }
  const all=params&&result.data?result.data:[]
  const groups=new Map()
  const keys=new Set(all.map(keyOf))
  const removed=Object.keys(draft).filter(key=>!keys.has(key)&&draft[key].value.trim())
  const changes=[]
  const invalid=new Set()
  for (const row of all) {
    if (!groups.has(row.material)) groups.set(row.material,[])
    groups.get(row.material).push(row)
    const key=keyOf(row), entry=draft[key]
    if (!entry?.value.trim()) continue
    const amount=milli(entry.value)
    if (amount===null||entry.revision!==row.revision) invalid.add(key)
    else if (amount!==Number(row.remaining)) changes.push({material:row.material,lot_id:row.lot_id,revision:row.revision,quantity:entry.value.trim()})
  }
  function edit(row,value) {
    action.setError('')
    setDraft(prev=>({...prev,[keyOf(row)]:{value,revision:row.revision,name:row.sku}}))
  }
  const dirty=!!(changes.length||removed.length||invalid.size)
  useEffect(()=>{
    if (!dirty) return
    function warn(e) {e.preventDefault();e.returnValue=''}
    window.addEventListener('beforeunload',warn)
    return ()=>window.removeEventListener('beforeunload',warn)
  },[dirty])
  function save() {
    action.send('stock-count',{lines:changes},result=>{close();onSaved(result.saved)},error=>setConflict(error.status===409))
  }
  const changedKeys=new Set(changes.map(keyOf))
  return {params,setParams,groups,draft,edit,invalid,changes,changedKeys,removed,action,result,conflict,discard,setDiscard,
    close,cancel:()=>dirty?setDiscard(true):close(),save,
    refresh:()=>{action.setError('');setConflict(false);result.refresh()},
    removeStale:()=>setDraft(Object.fromEntries(Object.entries(draft).filter(([key])=>keys.has(key))))}
}

export function StockCountTools({count,params,disabled,begin}) {
  if (!count.params) return <Button variant="outline" disabled={disabled}
    onClick={()=>{begin();count.setParams(new URLSearchParams(params))}}><ClipboardCheck/>Внести остатки</Button>
  const {changes,result,action,invalid,removed,discard,setDiscard}=count
  return <>
    <Button disabled={action.pending||!result.data||changes.length>250||!changes.length||!!invalid.size||!!removed.length}
      onClick={count.save}><Save/>{action.pending?'Сохранение…':'Сохранить'+(changes.length?' · '+changes.length:'')}</Button>
    <Button variant="outline" onClick={count.cancel} disabled={action.pending}>Отмена</Button>
    <Dialog open={discard} onOpenChange={setDiscard}>
      <DialogContent>
        <DialogHeader><DialogTitle>Выйти без сохранения?</DialogTitle>
          <DialogDescription>Изменения остатков не сохранятся.</DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button onClick={()=>setDiscard(false)}>Продолжить ввод</Button>
          <Button variant="destructive" onClick={count.close}>Выйти без сохранения</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </>
}

export function StockCountInfo({count,visible,reset}) {
  const {result,action,removed,invalid,changes}=count
  const shown=new Set(visible.map(row=>row.id))
  const hidden=changes.filter(row=>!shown.has(row.material)).length+[...invalid].filter(key=>!shown.has(key.split(':')[0])).length
  return <div className="flex flex-wrap items-center gap-2 border-t px-4 py-2 text-sm text-muted-foreground" role="status">
    {result.loading?'Проверяем остатки…':result.data&&<>
      <span>В столбце «На складе» укажите количество с учётом резерва. Пустое поле оставит прежний остаток. <span className="max-sm:hidden">Enter — следующая строка.</span></span>
      {hidden>0&&<Button size="sm" variant="link" onClick={reset}>Показать скрытые изменения · {hidden}</Button>}
      {!!removed.length&&<span>Партий больше нет в списке — {removed.map(k=>count.draft[k].name).join(', ')}.
        <Button size="sm" variant="outline" onClick={count.removeStale}>Убрать эти строки</Button>
      </span>}
    </>}
    <Problem>{result.error||action.error||(changes.length>250?'За один раз можно изменить до 250 строк.':invalid.size?'Проверьте выделенные строки. Ошибок — '+invalid.size:'')}</Problem>
    {(count.conflict||result.error)&&<Button variant="outline" onClick={count.refresh}><RefreshCw/>Обновить остатки</Button>}
  </div>
}

function nextField(event) {
  if (event.key!=='Enter'||event.nativeEvent.isComposing) return
  event.preventDefault()
  const inputs=Array.from(event.currentTarget.closest('table').querySelectorAll('input[data-count-value]'))
  const next=inputs[inputs.indexOf(event.target)+(event.shiftKey?-1:1)]
  if (next) next.focus()
  else if (!event.shiftKey) event.target.blur()
}

// Each lot retains its price, expiry and revision. Never allocate a typed total across lots.
export function countedRow(row,count) {
  const lots=count?.groups.get(row.id)
  if (!lots) return row
  let stock=0,blocked=0
  for (const lot of lots) {
    const key=keyOf(lot)
    const amount=count.changedKeys.has(key)?milli(count.draft[key].value):Number(lot.remaining)
    stock+=amount
    if (lot.quarantined||lot.expired&&lot.block_expired) blocked+=amount
  }
  return {...row,stock,reserved:lots[0].reserved,blocked_quantity:blocked}
}

export function StockCountFields({row,count,quantity}) {
  const lots=count.groups.get(row.id)
  if (!lots) return count.result.data?'Обновите склад':quantity(row.stock)+' '+row.unit
  return <div className="grid gap-1.5">
    {lots.map(lot=>{
      const key=keyOf(lot),entry=count.draft[key],invalid=count.invalid.has(key)
      const label=lot.lot_id===null?'Новая партия без цены':lot.opening_balance?'Начальный остаток':
        'Партия № '+lot.lot_id+(lot.label?' · '+lot.label:'')
      const detail=[label,lot.quarantined?'Карантин':'',lot.expired?'Истёк срок':lot.expires_on?'до '+date(lot.expires_on):''].filter(Boolean).join(' · ')
      const value=String(Number(lot.remaining)/1000).replace('.',',')
      return <label key={key} className="block min-w-0 text-sm">
        {(lots.length>1||lot.quarantined||lot.expired||!lot.lot_id)&&<span className="block text-xs text-muted-foreground">{detail}</span>}
        <span className="flex items-center justify-end gap-1.5">
          <Input data-count-value="" inputMode="decimal" enterKeyHint="next" autoComplete="off" disabled={count.action.pending}
            aria-label={'По факту · '+row.name+' · '+row.sku+' · '+detail+' · '+row.unit} placeholder={value}
            className={'min-w-0 max-w-32 bg-white px-2 text-right proportional-nums '+(count.changedKeys.has(key)?'border-primary':'')}
            value={entry?.value??value} aria-invalid={invalid} onFocus={e=>e.target.select()} onKeyDown={nextField}
            onChange={event=>count.edit(lot,event.target.value)}/>
          <span className="shrink-0">{row.unit}</span>
        </span>
        {invalid&&<span className="block text-sm text-destructive">
          {entry.revision!==lot.revision?'Остаток изменился. Проверьте и введите количество заново.':'Введите 0 или число до 9 999 999,999. После запятой до трёх цифр.'}
        </span>}
      </label>
    })}
  </div>
}
