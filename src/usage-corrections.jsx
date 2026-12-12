import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { useMutation, useQuery } from './api'
import { Field, Problem, Result, date, rub } from './ui'
import { lotTag } from './labels'
import { useConsumption } from './production-lots'

const qty=value=>String(value/1000).replace('.',',')
const listing=(rows,unit)=>rows.length?rows.map(row=>
  [row.label||'Партия',lotTag(row.id),qty(row.quantity)+' '+unit,row.cost===null?'цена неизвестна':rub(row.cost)].join(' · ')
).join(', '):'без расхода'

export function UsageHistory({task,history}) {
  const events=history.filter(e=>e.task_id===task.id)
  if (!events.length) return null
  return <details className="rounded-lg border p-3 text-sm">
    <summary className="cursor-pointer font-medium">Исправления расхода · {events.length}</summary>
    <ul className="divide-y">{events.map(row=><li className="space-y-1 break-words py-2" key={row.revision}>
      <p className="font-medium">№ {row.revision} · {row.material} · {row.reason}</p>
      <p>Было · {listing(row.before_usage,row.unit)}</p>
      <p>Стало · {listing(row.after_usage,row.unit)}</p>
      <p className="text-muted-foreground">{date(row.created_at,true)} · {row.author}</p>
    </li>)}</ul>
  </details>
}

function UsageForm({state,csrf,onSaved,reload}) {
  const mutation=useMutation(csrf)
  const [accepted,setAccepted]=useState(false)
  const [reason,setReason]=useState('')
  const usage=useConsumption({...state,available_lots:state.lots.map(lot=>({...lot,remaining:lot.maximum}))},true)
  const differs=state.billed!==null&&state.billed!==usage.total
  const draft=new Map(usage.data.lot_usage.map(row=>[row.lot_id,Math.round(Number(row.quantity.replace(',','.'))*1000)]))
  const changes=state.lots.map(lot=>({...lot,delta:(draft.get(lot.id)||0)-lot.retained})).filter(lot=>lot.delta)
  function submit(e) {
    e.preventDefault()
    if (!usage.ready||!changes.length||!reason.trim()||differs&&!accepted) return
    mutation.send('usage-correct',{order_id:state.order_id,task_id:state.task_id,version:state.version,
      material_id:state.material_id,reason,keep_billing:accepted,...usage.data},onSaved)
  }
  return <form className="min-w-0 space-y-4 text-sm" onSubmit={submit}>
    <p className="break-words text-muted-foreground">Учтено · {listing(state.before,state.unit)}</p>
    {usage.input}
    {usage.ready&&changes.length>0&&<div className="space-y-1">
      <h3 className="font-medium">Движения после сохранения</h3>
      {changes.map(lot=><p key={lot.id} className="break-words">
        {lot.delta<0?'Вернуть':'Списать'} {qty(Math.abs(lot.delta))} {state.unit} · {lot.label} {lotTag(lot.id)}
      </p>)}
      {usage.total>state.required_quantity&&<p className="text-amber-800">Превышение согласованного расхода на {qty(usage.total-state.required_quantity)} {state.unit}</p>}
    </div>}
    <Field label="Причина исправления" required maxLength={240} value={reason} onChange={e=>setReason(e.target.value)} />
    {differs&&<Label className="items-start gap-2"><Checkbox checked={accepted} onCheckedChange={v=>setAccepted(v===true)} />
      Оставить в расчёте для клиники {qty(state.billed)} {state.unit}. Изменение стоимости оформляется отдельно.</Label>}
    <Problem>{mutation.error}</Problem>
    <DialogFooter>
      <Button variant="outline" type="button" onClick={reload} disabled={mutation.pending}>Обновить партии</Button>
      <Button type="submit" disabled={!usage.ready||!changes.length||!reason.trim()||differs&&!accepted||mutation.pending}>Сохранить исправление</Button>
    </DialogFooter>
  </form>
}

function LoadUsage({task,order,csrf,onSaved}) {
  const result=useQuery('usage-options',{order_id:order.id,task_id:task.id,material_id:task.material_id})
  return <Result state={result}>{state=><UsageForm key={state.version} state={state} csrf={csrf} reload={result.refresh} onSaved={onSaved}/>}</Result>
}

export function UsageCorrection({task,order,csrf,refresh}) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild><Button size="sm" variant="outline" type="button">Исправить расход{task.extra_materials?.length?' · '+task.material_sku:''}</Button></DialogTrigger>
    <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-lg">
      <DialogHeader>
        <DialogTitle>Исправление расхода</DialogTitle>
        <DialogDescription>Заказ № {order.number} · {[task.item_name,task.item_teeth,task.name].filter(Boolean).join(' · ')}.
          {' '}Укажите итог по партиям. Изменятся склад и себестоимость. Сумма для клиники и выработка сохранятся.</DialogDescription>
      </DialogHeader>
      {open&&<LoadUsage task={task} order={order} csrf={csrf} onSaved={()=>{setOpen(false);refresh()}} />}
    </DialogContent>
  </Dialog>
}
