import { useState } from 'react'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Field, date } from './ui'

export function ShipmentFields() {
  const [count,setCount]=useState('1')
  const size=Math.max(0,Math.min(20,Math.floor(Number(count))))||0
  return <section className="space-y-3 rounded-lg border p-3" aria-label="Отправления">
    <Field label="Количество отправлений" name="shipment_count" type="number" min={1} max={20} required
      value={count} onChange={event=>setCount(event.target.value)} />
    {Array.from({length:size},(_,index)=><Field key={index} label={'Состав отправления '+(index+1)}
      name="shipment_contents" maxLength={240} placeholder="Например, слепки и модели" />)}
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
