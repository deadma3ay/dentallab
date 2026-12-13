import { useEffect, useRef, useState } from 'react'
import { ArrowDown, ArrowUp, Columns3 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import {
  DropdownMenu, DropdownMenuTrigger, DropdownMenuContent, DropdownMenuLabel, DropdownMenuSeparator,
  DropdownMenuCheckboxItem, DropdownMenuRadioGroup, DropdownMenuRadioItem,
} from '@/components/ui/dropdown-menu'
import { date, rub } from './ui'

const options={created:'Дата создания',lead:'Главный техник',team:'Техники',movement:'Движение',payment:'Оплата',closed:'Закрытие'}
const kinds={delivery:'Доставка',pickup:'Забор',return:'Возврат'}
const visits={new:'заявка',scheduled:'назначен курьер',on_way:'в пути',picked_up:'у курьера',completed:'выполнено',failed:'не состоялось'}

function movement(r) {
  if (r.need_return) return 'Ждёт возврата'
  if (r.awaiting_receipt) return 'Слепок у курьера'
  if (r.next_pickup) return 'Забор · '+date(r.next_pickup.date)
  if (r.handover_mode==='self'&&r.handed_on) return 'Самовывоз · '+date(r.handed_on)
  const m=r.movement
  return m?kinds[m.kind]+' · '+visits[m.status]+' · '+date(m.date):
    r.handover_mode==='self'?'Самовывоз':r.handover_mode==='delivery'?'Доставка в филиал':'—'
}

export function payment(row) {
  if (row.warranty||row.total===0&&row.handover_mode&&!row.unpriced) return 'Без оплаты'
  if (!Object.hasOwn(row,'balance')) return '—'
  if (row.balance>0) return 'Долг '+rub(row.balance)
  if (row.balance<0) return 'Переплата '+rub(-row.balance)
  if (row.charged) return row.active&&row.accrual_basis!=='ready'?'Выданное оплачено':'Оплачено'
  return 'Без начислений'
}

const formatters={created:r=>date(r.created_on),closed:r=>date(r.closed_on),
  lead:r=>r.lead_name||'—',team:r=>r.technicians||'—',movement,payment}

export function useJournalView(storage,finance) {
  const [view,setView]=useState(()=>{
    let saved
    try { saved=JSON.parse(localStorage.getItem(storage+'-view')) } catch { /* Optional preference */ }
    return {density:saved?.density==='compact'?'compact':'normal',
      columns:Array.isArray(saved?.columns)?Object.keys(options).filter(k=>saved.columns.includes(k)):[]}
  })
  const allowed=Object.keys(options).filter(k=>finance||k!=='payment')
  const columns=allowed.filter(k=>view.columns.includes(k)).map(k=>({key:k,title:options[k],format:formatters[k]}))
  function update(next) {
    setView(next)
    try { localStorage.setItem(storage+'-view',JSON.stringify(next)) } catch { /* Session only */ }
  }
  const menu=<DropdownMenu>
    <DropdownMenuTrigger asChild>
      <Button type="button" className="hidden lg:inline-flex" variant="outline"><Columns3 />Вид</Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent align="end" className="min-w-52">
      <DropdownMenuLabel>Плотность строк</DropdownMenuLabel>
      <DropdownMenuRadioGroup value={view.density} onValueChange={density=>update({...view,density})}>
        <DropdownMenuRadioItem value="normal">Обычная</DropdownMenuRadioItem>
        <DropdownMenuRadioItem value="compact">Компактная</DropdownMenuRadioItem>
      </DropdownMenuRadioGroup>
      <DropdownMenuSeparator />
      <DropdownMenuLabel>Дополнительные столбцы</DropdownMenuLabel>
      {allowed.map(key=><DropdownMenuCheckboxItem key={key} checked={view.columns.includes(key)}
        onSelect={event=>event.preventDefault()}
        onCheckedChange={checked=>update({...view,columns:checked?[...view.columns,key]:view.columns.filter(k=>k!==key)})}>
        {options[key]}
      </DropdownMenuCheckboxItem>)}
    </DropdownMenuContent>
  </DropdownMenu>
  return {compact:view.density==='compact',columns,menu}
}

export function AdjacentOrders({row}) {
  if (!row?.prev_id&&!row?.next_id) return null
  return <nav className="flex items-center gap-2" aria-label="Переход по нарядам">
    <Button asChild={!!row.prev_id} variant="outline" size="sm" disabled={!row.prev_id}>
      {row.prev_id?<a href={'#/journal/'+row.prev_id}><ArrowUp />Предыдущий</a>:<span>Предыдущий</span>}
    </Button>
    <Button asChild={!!row.next_id} variant="outline" size="sm" disabled={!row.next_id}>
      {row.next_id?<a href={'#/journal/'+row.next_id}>Следующий<ArrowDown /></a>:<span>Следующий</span>}
    </Button>
  </nav>
}

// Keep the return position in memory only. Use the filtered server result even
// after moving across pages or after an action that reordered the queue.
export function useJournalFocus(id,anchor,setAnchor,rows) {
  const root=useRef(null)
  const restore=useRef(null)
  function find(order) {
    return [...root.current.querySelectorAll('[data-journal-id]')].find(a=>a.dataset.journalId===order&&a.getClientRects().length)
  }
  function focus(target,top) {
    target.focus({preventScroll:true})
    if (top!=null&&top>0&&top<innerHeight-30) window.scrollBy(0,target.getBoundingClientRect().top-top)
    target.scrollIntoView({block:'nearest',inline:'nearest'})
  }
  function move(event,row) {
    if (event.altKey||event.metaKey||event.ctrlKey||event.shiftKey||event.isComposing) return
    const next=event.key==='ArrowDown'?row.next_id:event.key==='ArrowUp'?row.prev_id:null
    if (!next) return
    event.preventDefault()
    const target=find(next)
    if (target) focus(target)
    else {
      restore.current={id:next}
      setAnchor(next)
    }
  }
  function remember(event,row) {
    if (event.ctrlKey||event.metaKey||event.altKey||event.shiftKey||event.button!==0) return
    const target=find(row.id)
    restore.current={id:row.id,number:row.number,top:target?.getBoundingClientRect().top}
  }
  useEffect(()=>{
    if (id) {
      if (restore.current?.id!==id) restore.current={id}
      setAnchor(id)
    }
  },[id,setAnchor])
  useEffect(()=>{
    if (id||!rows||!anchor||restore.current?.id!==anchor) return
    const frame=requestAnimationFrame(()=>{
      if (!root.current||!restore.current) return
      const target=find(anchor)||root.current.querySelector('[data-missing-order]')
      if (target) focus(target,restore.current.top)
      restore.current=null
    })
    return ()=>cancelAnimationFrame(frame)
  },[id,anchor,rows])
  return {root,move,remember}
}
