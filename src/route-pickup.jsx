import { useState } from 'react'
import { MapPinPlus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useQuery, useMutation } from './api'
import { Choice, Field, Problem, Result, date, fields } from './ui'
import { RouteCoordinates } from './routing-inputs'

export function RoutePickup({ plan, csrf, done, disabled }) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <Button type="button" variant="outline" disabled={disabled} onClick={()=>setOpen(true)}><MapPinPlus/>Добавить забор</Button>
    <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-xl">
      <DialogHeader>
        <DialogTitle>Добавить забор в рейс</DialogTitle>
        <DialogDescription>{plan.courier.name} · {date(plan.date)}. Курьер увидит изменения после публикации.</DialogDescription>
      </DialogHeader>
      {open&&<PickupForm plan={plan} csrf={csrf} done={result=>{setOpen(false);done(result)}}/>}
    </DialogContent>
  </Dialog>
}

function PickupForm({plan,csrf,done}) {
  const options=useQuery('routing-pickup-options')
  const [key,setKey]=useState('')
  const mutation=useMutation(csrf)
  const [ready,setReady]=useState(false)
  return <Result state={options}>{rows=>{
    const point=rows.find(row=>(row.branch||row.clinic)===key)
    if (!rows.length) return <p>Попросите администратора добавить клинику.</p>
    return <form className="space-y-4" onSubmit={event=>{
      event.preventDefault()
      if (!ready||!point) return
      mutation.send('routing-pickup',{...fields(event.currentTarget),clinic:point.clinic,branch:point.branch,
        revision:point.revision,courier:plan.courier.id,date:plan.date,validator:plan.validator,ready},done)
    }}>
      <Choice label="Клиника и филиал" required value={key} onValueChange={value=>{
        setKey(value);setReady(false);mutation.setError('')
      }} options={rows.map(row=>[row.branch||row.clinic,[...new Set([row.name,row.office,row.address].filter(Boolean))].join(' · ')])}/>
      {point&&<div key={key} className="space-y-4">
        <Field label="Адрес" name="address" maxLength={240} required readOnly={!!point.branch} defaultValue={point.address||''}/>
        <Field label="Контакт на месте" name="contact" maxLength={200} required defaultValue={[point.contact,point.phone].filter(Boolean).join(' · ')}/>
        {!point.mapped&&<details><summary>Координаты для расчёта маршрута</summary>
          <p className="my-2 text-sm text-muted-foreground">Без координат точку можно поставить в рейс вручную.</p>
          <RouteCoordinates/>
        </details>}
        <div className="grid grid-cols-2 gap-3">
          <Field label="Забрать с" name="from" type="time" required defaultValue={point.opens_at?.slice(0,5)}/>
          <Field label="До" name="to" type="time" required defaultValue={point.closes_at?.slice(0,5)}/>
        </div>
        <div className="grid grid-cols-[1fr_6rem] gap-3">
          <Field label="Что забрать" name="contents" required defaultValue="Материалы" maxLength={240}/>
          <Field label="Мест" name="count" required type="number" min={1} max={20} defaultValue={1}/>
        </div>
        <Field label="Комментарий для курьера" name="comment" maxLength={500} defaultValue={point.courier_note||''}/>
        <label className="flex items-center gap-2 text-sm"><Checkbox checked={ready} onCheckedChange={v=>setReady(v===true)}/>
          Клиника подготовит всё к началу визита</label>
      </div>}
      <Problem>{mutation.error}</Problem>
      <DialogFooter>
        <Button type="submit" disabled={!point||!ready||mutation.pending}>Добавить и пересчитать</Button>
        <DialogClose asChild><Button type="button" variant="outline">Отмена</Button></DialogClose>
      </DialogFooter>
    </form>
  }}</Result>
}
