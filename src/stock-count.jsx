import { useState } from 'react'
import { ClipboardCheck, RefreshCw, Save } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { useMutation, useQuery } from './api'
import { Problem, Result, SearchBox, date } from './ui'
import { supplyMatch } from './supply-search'

const keyOf=row=>row.material+':'+(row.lot_id??'new')
function milli(value) {
  const match=/^(\d{1,7})(?:[,.](\d{1,3}))?$/.exec(value.trim())
  return match?Number(match[1])*1000+Number((match[2]||'').padEnd(3,'0')):null
}

export function StockCount({csrf,quantity,selected,onSaved}) {
  const [scope,setScope]=useState(null)
  const [draft,setDraft]=useState({})
  const [discard,setDiscard]=useState(false)
  const action=useMutation(csrf)
  function close() {
    setScope(null)
    setDraft({})
    setDiscard(false)
    action.setError('')
  }
  function toggle(open) {
    if (action.pending) return
    if (open) setScope(new Set(selected()))
    else if (Object.values(draft).some(d=>d.value.trim())) setDiscard(true)
    else close()
  }
  return <Dialog open={scope!==null} onOpenChange={toggle}>
    <DialogTrigger asChild><Button variant="outline"><ClipboardCheck/>Внести остатки</Button></DialogTrigger>
    {scope&&<DialogContent className="stock-count flex max-h-[92dvh] flex-col gap-3 p-4 sm:max-w-3xl sm:p-5"
      onInteractOutside={event=>event.preventDefault()} showCloseButton={!action.pending}>
      <DialogHeader className="pr-7 text-left">
        <DialogTitle>Внести остатки</DialogTitle>
        <DialogDescription>Введите, сколько есть по факту, включая резерв. Пустые поля не изменят остатки.</DialogDescription>
      </DialogHeader>
      {discard?<div className="space-y-4">
        <p>Закрыть без сохранения? Введённые количества пропадут.</p>
        <DialogFooter>
          <Button onClick={()=>setDiscard(false)}>Продолжить ввод</Button>
          <Button variant="destructive" onClick={close}>Закрыть без сохранения</Button>
        </DialogFooter>
      </div>:<CountForm scope={scope} draft={draft} setDraft={setDraft} quantity={quantity} action={action}
        cancel={()=>toggle(false)} saved={result=>{close();onSaved(result.saved)}}/>}
    </DialogContent>}
  </Dialog>
}

function CountForm({scope,draft,setDraft,quantity,action,cancel,saved}) {
  const result=useQuery('stock',{count:'1'})
  const [search,setSearch]=useState('')
  const [showAll,setShowAll]=useState(!scope.size)
  const [conflict,setConflict]=useState(false)
  const matches=supplyMatch(search)
  const all=result.data??[]
  const subset=all.filter(row=>scope.has(row.material))
  const rows=(showAll?all:subset).filter(row=>matches(row.name,row.sku,row.label))
  const keys=new Set(all.map(keyOf))
  const removed=Object.keys(draft).filter(key=>!keys.has(key)&&draft[key].value.trim())
  const changes=[]
  const invalid=new Set()
  for (const row of all) {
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
  function nextField(event) {
    if (event.key!=='Enter'||event.nativeEvent.isComposing) return
    event.preventDefault()
    const inputs=Array.from(event.currentTarget.querySelectorAll('input'))
    const next=inputs[inputs.indexOf(event.target)+(event.shiftKey?-1:1)]
    if (next) { next.focus();next.select() }
    else if (!event.shiftKey) event.target.blur()
  }
  function save() {
    action.send('stock-count',{lines:changes},saved,error=>setConflict(error.status===409))
  }
  const changedKeys=new Set(changes.map(keyOf))
  const hidden=changes.length-rows.filter(row=>changedKeys.has(keyOf(row))).length
  const tooMany=changes.length>250
  return <Result state={result}>{()=> <>
    <div className="flex flex-wrap items-center gap-2">
      <SearchBox label="Поиск при пересчёте" placeholder="Найти материал или партию" value={search}
        onChange={event=>setSearch(event.target.value)} />
      {!showAll&&subset.length!==all.length&&<Button size="sm" variant="outline" onClick={()=>setShowAll(true)}>Весь склад</Button>}
    </div>
    <div className="min-h-0 overflow-y-auto overscroll-contain rounded-lg border bg-white" onKeyDown={nextField}>
      <div className="count-line sticky top-0 z-10 hidden border-b bg-secondary text-xs font-medium sm:grid" aria-hidden="true">
        <span>Материал и партия</span><span className="text-right">По учёту</span><span>По факту</span>
      </div>
      {rows.map(row=>{
        const key=keyOf(row),entry=draft[key]
        const stale=entry?.value.trim()&&entry.revision!==row.revision
        const lot=row.lot_id===null?'Новая партия без цены':row.opening_balance?'Начальный остаток':
          'Партия № '+row.lot_id+(row.label?' · '+row.label:'')
        const detail=[row.sku,lot,row.quarantined?'Карантин':'',row.expired?'Истёк срок':row.expires_on?'до '+date(row.expires_on):''].filter(Boolean).join(' · ')
        return <label key={key} className="count-line grid border-b text-sm last:border-0 focus-within:bg-accent/50">
          <span className="min-w-0 [overflow-wrap:anywhere] max-sm:col-span-2">
            <span className="block font-medium">{row.name}</span>
            <span className="text-xs text-muted-foreground">{detail}</span>
          </span>
          <span className="proportional-nums sm:text-right"><span className="sm:hidden">По учёту </span>{quantity(row.remaining)} {row.unit}</span>
          <Input inputMode="decimal" enterKeyHint="next" autoComplete="off" disabled={action.pending}
            aria-label={'По факту · '+row.name+' · '+detail+' · '+row.unit} placeholder="По факту"
            className="bg-white proportional-nums" value={entry?.value??''} aria-invalid={invalid.has(key)}
            onChange={event=>edit(row,event.target.value)}/>
          {invalid.has(key)&&<span className="col-span-full text-sm text-destructive">
            {stale?'Остаток изменился. Проверьте и введите количество заново.':'Введите 0 или число до 9 999 999,999. После запятой до трёх цифр.'}
          </span>}
        </label>
      })}
      {!rows.length&&<p className="px-3 py-6 text-center text-sm text-muted-foreground">Материалы не найдены</p>}
    </div>
    {!!removed.length&&<div role="alert" className="text-sm">Партий больше нет в списке — {removed.map(k=>draft[k].name).join(', ')}.
      <Button size="sm" variant="outline" onClick={()=>setDraft(Object.fromEntries(Object.entries(draft).filter(([k])=>keys.has(k))))}>Убрать эти строки</Button>
    </div>}
    <Problem>{action.error||(tooMany?'За один раз можно изменить до 250 строк.':invalid.size?'Проверьте выделенные строки. Ошибок — '+invalid.size:'')}</Problem>
    <DialogFooter className="flex-wrap sm:items-center">
      <Button variant="outline" onClick={cancel} disabled={action.pending}>Отмена</Button>
      <Button onClick={save} disabled={action.pending||tooMany||!changes.length||!!invalid.size||!!removed.length}>
        <Save/>{action.pending?'Сохранение…':'Сохранить'+(changes.length?' · '+changes.length:'')}
      </Button>
      {!conflict&&(hidden>0||invalid.size>0)&&search&&<Button variant="link" onClick={()=>setSearch('')}>Показать все{hidden>0?' · скрыто изменений '+hidden:''}</Button>}
      {conflict?<Button variant="outline" onClick={()=>{action.setError('');setConflict(false);setSearch('');result.refresh()}}><RefreshCw/>Обновить остатки</Button>:
        !search&&<span className="hidden text-xs text-muted-foreground sm:inline">Enter — следующая строка</span>}
    </DialogFooter>
  </>}</Result>
}
