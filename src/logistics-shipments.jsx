import { useId, useState } from 'react'
import { Minus, Plus, ListPlus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Field, date } from './ui'

export function ShipmentFields() {
  const id=useId()
  const [count,setCount]=useState('1')
  const [expanded,setExpanded]=useState(false)
  const [items,setItems]=useState([])
  const size=Math.max(0,Math.min(20,Math.floor(Number(count))))||0
  return <section className="space-y-3" aria-label="Отправления">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div className="space-y-1">
        <Label htmlFor={id}>Количество отправлений</Label>
        <p id={id+'-hint'} className="text-sm text-muted-foreground">Одна коробка или пакет — одно отправление.</p>
      </div>
      <div className="flex items-center gap-2">
        <Button type="button" className="size-11" size="icon" variant="outline" aria-label="Убрать одно отправление"
          disabled={size<=1} onClick={()=>setCount(String(size-1))}><Minus /></Button>
        <Input id={id} className="h-11 w-16 text-center proportional-nums [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none"
          name="shipment_count" type="number" inputMode="numeric" min={1} max={20} required aria-describedby={id+'-hint'}
          value={count} onChange={event=>setCount(event.target.value)} />
        <Button type="button" className="size-11" size="icon" variant="outline" aria-label="Добавить одно отправление"
          disabled={size>=20} onClick={()=>setCount(String(size+1))}><Plus /></Button>
      </div>
    </div>
    {!expanded&&<Button type="button" variant="ghost" className="text-primary" disabled={!size}
      onClick={()=>setExpanded(true)}><ListPlus />Указать содержимое</Button>}
    {Array.from({length:size},(_,index)=>expanded?
      <Field key={index} label={'Состав отправления '+(index+1)} autoFocus={index===0}
        name="shipment_contents" maxLength={240} placeholder="Например, слепки и модели" value={items[index]??''}
        onChange={event=>{const next=items.slice();next[index]=event.target.value;setItems(next)}} />:
      <input key={index} type="hidden" name="shipment_contents" value="" />)}
  </section>
}

function shipmentRef(item) {
  return 'Место '+item.number+' · '+item.id.slice(0,8).toUpperCase()
}

export function ShipmentChoices({ items }) {
  return <fieldset className="space-y-2 rounded-lg border p-3">
    <legend className="px-1 text-sm font-medium">Фактически переданные отправления</legend>
    {items.map(item=><Label key={item.id} className="flex items-start gap-2 whitespace-normal">
      <Checkbox name="shipment_id" value={item.id} /><span>{shipmentRef(item)}{item.contents&&' · '+item.contents}</span>
    </Label>)}
  </fieldset>
}

export function ShipmentList({ items,kind }) {
  if (!items?.length) return null
  const atOrigin=kind==='pickup'?'Клиника':'Лаборатория'
  const destination=kind==='pickup'?'Лаборатория':'Клиника'
  return <ul className="divide-y rounded-lg border px-3 text-sm" aria-label="Отправления">
    {items.map(item=><li key={item.id} className="py-2">
      <span className="font-medium" title={item.id}>{shipmentRef(item)}</span>{item.contents&&' · '+item.contents}
      {item.waiting&&<span className="ml-1 text-amber-800">· Ожидает отправки</span>}
      <small className="block text-muted-foreground">{item.waiting?'На сервере · ':''}{{
        origin:atOrigin,courier:item.incident?'Последний держатель · '+(item.holder_name||'курьер'):
          item.holder_name?'У курьера · '+item.holder_name:'У курьера',
        received:'Принято · '+destination,unknown:'Местонахождение не было зафиксировано',
      }[item.state]}</small>
      {item.incident&&<span className="block font-medium text-amber-800">{item.incident==='lost'?'Утрата':'Повреждение'} · передача остановлена</span>}
    </li>)}
  </ul>
}

export function ShipmentHistory({ rows }) {
  if (!rows.length) return null
  return <section className="rounded-lg border p-4" aria-label="История передачи отправлений">
    <h2 className="mb-2 text-sm font-semibold">История передачи отправлений</h2>
    <ul className="divide-y text-sm">{rows.map(event=><li key={event.id} className="py-2">
      Место {event.number} · {{
        dispatch:'Получил курьер',collect:'Забрано из клиники',deliver:'Передано клинике',
        accept:'Принято лабораторией',return_to_lab:'Возвращено в лабораторию',
      }[event.action]}{event.holder_name?' · '+event.holder_name:''}
      <div className="text-muted-foreground">{event.author} · {date(event.created_at,true)}</div>
    </li>)}</ul>
  </section>
}
