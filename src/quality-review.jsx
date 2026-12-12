import { useState } from 'react'
import { Undo2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Choice, Field, Problem, date, fields } from './ui'

export const reviewProof=items=>({
  review_tasks:Object.fromEntries(items.filter(i=>i.review_task).map(i=>[i.id,i.review_task])),
  review_versions:Object.fromEntries(items.filter(i=>i.review_version).map(i=>[i.id,i.review_version])),
})
const name=item=>[item.name,item.teeth,item.shade].filter(Boolean).join(' · ')
const qty=amount=>String(Number(amount)/1000).replace('.',',')

export function ReviewDetails({item,order,csrf,refresh}) {
  const events=item.quality_history||[]
  const source=item.review_source
  const canRepeat=item.review_steps?.length&&!order.paused&&!order.production_paused_at&&
    ['production','quality','ready'].includes(order.status)
  if (!canRepeat&&!events.length) return null
  return <section className="mt-2 space-y-2 text-sm">
    {item.review_repeat&&!item.quality_checked_at&&<p className="font-medium text-amber-800">
      {item.needs_check||item.production_state==='finished'?'Нужен повторный контроль':'На доработке'}</p>}
    {events[0]?.repeat_task&&<p className="break-words">{events[0].stage} · {events[0].reason}</p>}
    {canRepeat&&<ReviewSources source={source} />}
    {events.length>0&&<details><summary className="cursor-pointer text-muted-foreground">История контроля · {events.length}</summary>
      <ul className="divide-y">{events.map(event=><li className="break-words py-2" key={event.id}>
        <p>{event.repeat_task?'Возврат · '+event.stage+' · '+event.reason:'Контроль пройден'}</p>
        <p className="text-muted-foreground">{date(event.created_at,true)} · {event.author}</p>
        <ReviewSources source={event.source_snapshot} />
        {event.prior_check&&<p>Предыдущее решение отменено · {date(event.prior_check,true)} · {event.prior_checker}</p>}
      </li>)}</ul>
    </details>}
    {canRepeat&&<div className="flex flex-wrap gap-2">
      {item.needs_check&&<InspectItem item={item} order={order} csrf={csrf} refresh={refresh} />}
      <ReturnStep item={item} order={order} csrf={csrf} refresh={refresh} />
    </div>}
  </section>
}

function ReviewSources({source}) {
  if (!source) return null
  return <div className="text-sm text-muted-foreground">
    {source.reference&&<p>Исходник · {source.reference}</p>}
    {source.versions?.map(v=><a key={v.id} className="table-link block"
      href={'/api.php?action=cad-download&id='+v.id}>{v.title}.{v.format} · версия {v.version}</a>)}
    {source.samples?.map(id=><p className="break-all" key={id}>Образец · DLP-{id.replaceAll('-','').toUpperCase()}</p>)}
  </div>
}

function InspectItem({item,order,csrf,refresh}) {
  const [open,setOpen]=useState(false)
  const [checked,confirm]=useState(false)
  const form=useMutation(csrf)
  return <Dialog open={open} onOpenChange={v=>{if(!form.pending){setOpen(v);confirm(false);form.setError('')}}}>
    <DialogTrigger asChild><Button type="button" size="sm" aria-label={'Контроль · '+name(item)}>
      {item.review_repeat?'Повторный контроль':'Проверить изделие'}</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader><DialogTitle>Контроль качества</DialogTitle>
        <DialogDescription>Наряд № {order.number} · {name(item)}</DialogDescription>
      </DialogHeader>
      {item.quality_history[0]?.repeat_task&&<p>Доработка · {item.quality_history[0].reason}</p>}
      <ReviewSources source={item.review_source} />
      {item.technical_note&&<p className="break-words text-sm">{item.technical_note}</p>}
      <Label className="items-start leading-normal"><Checkbox className="mt-0.5" checked={checked} onCheckedChange={v=>confirm(v===true)} />
        Сверил изделие с нарядом и исходниками. Качество подтверждаю.</Label>
      <Problem>{form.error}</Problem>
      <DialogFooter><Button type="button" variant="outline" disabled={form.pending} onClick={()=>setOpen(false)}>Отмена</Button>
        <Button type="button" disabled={form.pending||!checked} onClick={()=>form.send('production-quality',
          {order_id:order.id,item_id:String(item.id),checked,...reviewProof([item])},()=>{setOpen(false);refresh()})}>
          Подтвердить качество</Button></DialogFooter>
    </DialogContent>
  </Dialog>
}

function ReturnStep({item,order,csrf,refresh}) {
  const [open,setOpen]=useState(false)
  const [stepId,pick]=useState('')
  const form=useMutation(csrf)
  const choices=item.review_steps
  const step=choices.length===1?choices[0]:choices.find(t=>t.id===stepId)
  return <Dialog open={open} onOpenChange={value=>{
    if (form.pending) return
    setOpen(value)
    pick('')
    form.setError('')
  }}>
    <DialogTrigger asChild><Button variant="outline" type="button" size="sm" aria-label={'Вернуть на доработку · '+name(item)}>
      <Undo2 />Вернуть на доработку</Button></DialogTrigger>
    <DialogContent className="max-h-[90dvh] overflow-y-auto">
      <DialogHeader><DialogTitle>Вернуть на доработку</DialogTitle>
        <DialogDescription>Наряд № {order.number} · {name(item)}</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        if (!step) return
        form.send('production-rework',{order_id:order.id,item_id:String(item.id),review_task:item.review_task,
          review_version:item.review_version,checked_at:item.quality_checked_at,step_id:step.id,...fields(event.currentTarget)},()=>{
          setOpen(false)
          refresh()
        })
      }}>
        {choices.length>1?<Choice label="Этап возврата" value={stepId} onValueChange={pick}
          options={choices.map(t=>[t.id,(Number(t.position)+1)+'. '+t.name])} />:<p className="font-semibold">{step.name}</p>}
        {step&&<section key={step.id} className="space-y-3">
          <p className="text-sm text-muted-foreground">Предыдущий исполнитель · {step.assignee||'Не назначен'}</p>
          <div className="form-grid">
            <Field label="План доработки, мин." name="minutes" type="number" min={1} max={1440} required defaultValue={step.planned_minutes} />
            {step.material&&<Field label={step.material+', '+step.unit} name="quantity" inputMode="decimal" required defaultValue={qty(step.norm)} />}
            {step.extra_materials?.map(s=><Field key={s.material_id} label={s.material+', '+s.unit}
              name={'repeat_'+s.material_id} inputMode="decimal" required defaultValue={qty(s.norm)} />)}
          </div>
          {step.material&&<p className="text-sm text-muted-foreground">Зарезервируем указанное количество. Если материал не нужен, укажите 0.</p>}
        </section>}
        <Field label="Причина доработки" name="reason" maxLength={500} required />
        <p className="text-sm text-muted-foreground">Повторится только выбранный этап этого изделия. Потребуется новый контроль качества. Сумма для клиники не изменится.</p>
        <Problem>{form.error}</Problem>
        <DialogFooter><Button type="button" variant="outline" disabled={form.pending} onClick={()=>setOpen(false)}>Отмена</Button>
          <Button type="submit" disabled={!step||form.pending}>Создать задание</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}
