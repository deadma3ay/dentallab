import { useState } from 'react'
import { Check, ClipboardCheck, Plus, Undo2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { InspectQualityModel } from './quality-models'
import { DeleteButton, HistorySummary, Choice, Field, Problem, date, fields } from './ui'

const checks=item=>item.review_source?.checks??[]
const marked=(item,answers={})=>answers[item.review_version]??[]
export const completeReview=(items,answers)=>items.length>0&&items.every(item=>
  checks(item).every((_,index)=>marked(item,answers).includes(index)))

export const reviewProof=(items,answers)=>({
  review_tasks:Object.fromEntries(items.filter(i=>i.review_task).map(i=>[i.id,i.review_task])),
  review_versions:Object.fromEntries(items.filter(i=>i.review_version).map(i=>[i.id,i.review_version])),
  quality_checks:Object.fromEntries(items.filter(i=>checks(i).length).map(i=>
    [i.id,checks(i).filter((_,index)=>marked(i,answers).includes(index))])),
})
const name=item=>[item.name,item.teeth,item.shade].filter(Boolean).join(' · ')
const qty=amount=>String(Number(amount)/1000).replace('.',',')

export function CheckEditor({rows,onChange,manual}) {
  return <section className="space-y-3 rounded-lg border p-4" aria-label="Пункты контроля">
    <h3 className="font-semibold">{manual?'Дополнительные проверки':'Контроль качества'}</h3>
    <p className="text-sm text-muted-foreground">{manual?
      'Эти пункты дополнят проверки из каталога только для выбранного изделия.':
      'Каждый пункт нужно будет подтвердить отдельно для каждого изделия. Изменения действуют для новых планов.'}</p>
    {rows.map((entry,index)=><div key={entry.key} className="flex items-end gap-2">
      <Field className="min-w-0 flex-1" label={'Пункт '+(index+1)} value={entry.label} required maxLength={180}
        placeholder="Например, сверить маркировку с нарядом"
        onChange={event=>onChange(rows.map((row,i)=>i===index?{...row,label:event.target.value}:row))}/>
      <DeleteButton size="icon" aria-label={'Удалить пункт '+(index+1)}
        onClick={()=>onChange(rows.filter((_,i)=>i!==index))}/>
    </div>)}
    <Button type="button" variant="outline" size="sm" disabled={rows.length>=24}
      onClick={()=>onChange([...rows,{key:crypto.randomUUID(),label:''}])}><Plus/>Добавить пункт</Button>
  </section>
}

export function ReviewFields({items,answers,onChange}) {
  return items.map(item=>{
    const source=item.review_source
    const product=source?.product??item
    const labels=checks(item)
    const selected=marked(item,answers)
    return <fieldset key={item.review_version??item.id} className="min-w-0 space-y-3 rounded-lg border p-3 text-sm">
      <legend className="max-w-full break-words px-1 font-semibold">{name(product)}</legend>
      <div className="space-y-1 break-words">
        <p>{[product.material,product.implant_system,product.quantity&&[product.quantity,product.unit].filter(Boolean).join(' ')].filter(Boolean).join(' · ')}</p>
        {product.no_input_reason&&<p>Без исходника · {product.no_input_reason}</p>}
        {product.work_content&&<p>{product.work_content}</p>}
        {product.technical_note&&<p className="whitespace-pre-wrap break-words">{product.technical_note}</p>}
        <ReviewSources source={source}/>
      </div>
      {labels.length>0&&<p className="text-muted-foreground" aria-live="polite">Проверено {selected.length} из {labels.length}</p>}
      {labels.map((label,index)=><Label key={index} className="items-start leading-normal">
        <Checkbox className="mt-0.5 shrink-0" checked={selected.includes(index)} onCheckedChange={value=>{
          const next=value===true?[...selected,index]:selected.filter(i=>i!==index)
          onChange({...answers,[item.review_version]:next})
        }}/><span className="min-w-0 break-words">{label}</span>
      </Label>)}
    </fieldset>
  })
}

export function ReviewDetails({item,order,csrf,refresh}) {
  const events=item.quality_history||[]
  const source=item.review_source
  const canCheck=item.review_steps?.length&&!order.paused&&!order.production_paused_at&&!item.cad_blocked&&
    ['production','quality','ready'].includes(order.status)
  const canRepeat=canCheck&&(Boolean(order.handover_mode)||Boolean(source?.model))
  if (!canCheck&&!events.length) return null
  return <section className="mt-2 space-y-2 text-sm">
    {item.review_repeat&&!item.quality_checked_at&&<p className="font-medium text-amber-800">
      {item.needs_check||item.production_state==='finished'?'Нужен повторный контроль':'На доработке'}</p>}
    {events[0]?.repeat_task&&<p className="break-words">{events[0].stage} · {events[0].reason}</p>}
    {canCheck&&<ReviewSources source={source} />}
    {events.length>0&&<details><HistorySummary count={events.length}>История контроля</HistorySummary>
      <ul className="divide-y">{events.map(event=><li className="break-words py-2" key={event.id}>
        <p>{event.repeat_task?'Возврат · '+event.stage+' · '+event.reason:'Контроль пройден'}</p>
        <p className="text-muted-foreground">{date(event.created_at,true)} · {event.author}</p>
        {event.source_snapshot?.product&&<p>{name(event.source_snapshot.product)}</p>}
        <ReviewSources source={event.source_snapshot} current={order.controller?source?.versions:undefined} />
        {!event.repeat_task&&event.source_snapshot?.checks?.length>0&&<ul className="mt-1 space-y-1">
          {event.source_snapshot.checks.map(text=><li key={text} className="flex gap-2">
            <Check className="mt-0.5 size-4 shrink-0 text-green-700" aria-hidden="true"/><span className="min-w-0 break-words">{text}</span>
          </li>)}
        </ul>}
        {event.prior_check&&<p>Предыдущее решение отменено · {date(event.prior_check,true)} · {event.prior_checker}</p>}
      </li>)}</ul>
    </details>}
    {canCheck&&<div className="flex flex-wrap gap-2">
      {(item.needs_check||item.production_state==='finished')&&<InspectItem key={item.review_version} item={item} order={order} csrf={csrf} refresh={refresh} autoOpen={Boolean(order.controller&&source?.model)} />}
      {canRepeat&&<ReturnStep item={item} order={order} csrf={csrf} refresh={refresh} />}
    </div>}
  </section>
}

function ReviewSources({source,current}) {
  if (!source) return null
  return <div className="break-words text-sm text-muted-foreground">
    {source.reference&&<p>Исходник · {source.reference}</p>}
    {source.versions?.map(v=>{
      const title=v.title+'.'+v.format+' · версия '+v.version
      return current&&!current.some(row=>row.id===v.id)?<p key={v.id}>{title}</p>:
        <a key={v.id} className="table-link block" href={'/api.php?action=cad-download&id='+v.id}>{title}</a>
    })}
    {source.samples?.map(id=><p className="break-all" key={id}>Образец · DLP-{id.replaceAll('-','').toUpperCase()}</p>)}
  </div>
}

// Read the card when the register action opens. Never substitute a different
// tooth if someone has already checked, paused or reassigned this one.
function CurrentInspection({row,form,close,refresh}) {
  const {loading,error,data:order}=useQuery('order',{id:row.id})
  const item=order?.items.find(i=>String(i.id)===row.office_check.id)
  if (item?.review_steps?.length&&item.production_state==='finished'&&!item.cad_blocked&&!item.fitting_id&&
      !order.production_paused_at&&['production','quality'].includes(order.status)) {
    return <InspectionForm item={item} order={order} form={form} close={close} refresh={refresh}/>
  }
  return <DialogContent>
    <DialogHeader><DialogTitle>Контроль качества</DialogTitle>
      <DialogDescription>{loading?'Загружаем наряд…':error||'Изделие больше не ожидает проверки. Обновите список нарядов.'}</DialogDescription>
    </DialogHeader>
    {!loading&&<DialogFooter><Button type="button" onClick={()=>{close();refresh()}}>Обновить список</Button></DialogFooter>}
  </DialogContent>
}

export function InspectItem({item,order,csrf,refresh,row,children,autoOpen=false}) {
  const [open,setOpen]=useState(autoOpen)
  const form=useMutation(csrf)
  const props={form,refresh,close:()=>setOpen(false)}
  return <Dialog open={open} onOpenChange={v=>{if(!form.pending){setOpen(v);form.setError('')}}}>
    <DialogTrigger asChild>{children||<Button type="button" size="sm" aria-label={'Контроль · '+name(item)}>
      {item.review_repeat?'Повторный контроль':'Проверить изделие'}</Button>}</DialogTrigger>
    {open&&(row?<CurrentInspection {...props} row={row}/>:<InspectionForm {...props} item={item} order={order}/>)}
  </Dialog>
}

function InspectionForm({item,order,form,close,refresh}) {
  const [checked,confirm]=useState(false)
  const [answers,setAnswers]=useState({})
  const [modelReady,setModelReady]=useState(false)
  const model=item.review_source?.model
  const ready=completeReview([item],answers)&&(!model||(modelReady&&model.basis_task===item.review_task))
  const [returning,setReturning]=useState(false)
  const decision=returning?<ReworkFields item={item} order={order} form={form} refresh={()=>{close();refresh()}}
    cancel={()=>{form.setError('');setReturning(false)}}/>:<>
      {item.quality_history[0]?.repeat_task&&<p>Доработка · {item.quality_history[0].reason}</p>}
      <ReviewFields items={[item]} answers={answers} onChange={values=>{setAnswers(values);confirm(false)}}/>
      <Label className="items-start leading-normal"><Checkbox className="mt-0.5" disabled={!ready} checked={checked} onCheckedChange={v=>confirm(v===true)} />
        Сверил изделие с нарядом и исходниками. Качество подтверждаю.</Label>
      <Problem>{form.error}</Problem>
      <DialogFooter><Button type="button" variant="outline" disabled={form.pending} onClick={close}>Отмена</Button>
        <Button type="button" disabled={form.pending||!checked||!ready} onClick={()=>form.send('production-quality',
          {order_id:order.id,item_id:String(item.id),checked,...reviewProof([item],answers),
            ...(model&&{review_models:{[item.id]:model.id}})},()=>{close();refresh()})}>
          Подтвердить качество</Button></DialogFooter>
      {model&&item.review_steps?.length>0&&<Button type="button" variant="outline" disabled={form.pending}
        onClick={()=>{form.setError('');setReturning(true);confirm(false)}}><Undo2/>Вернуть на доработку</Button>}
    </>
  return <DialogContent className={model?'qc-dialog':'max-h-[94dvh] overflow-y-auto'}>
      <DialogHeader className={model?'qc-header':''}>{model&&<ClipboardCheck/>}
        <div><DialogTitle>Контроль качества</DialogTitle>
        <DialogDescription>Наряд № {order.number} · {name(item)}</DialogDescription></div>
      </DialogHeader>
      {model?<InspectQualityModel item={item} order={order} onReady={setModelReady}>{decision}</InspectQualityModel>:decision}
    </DialogContent>
}

function ReturnStep({item,order,csrf,refresh}) {
  const [open,setOpen]=useState(false)
  const form=useMutation(csrf)
  return <Dialog open={open} onOpenChange={value=>{
    if (form.pending) return
    setOpen(value)
    form.setError('')
  }}>
    <DialogTrigger asChild><Button variant="outline" type="button" size="sm" aria-label={'Вернуть на доработку · '+name(item)}>
      <Undo2 />Вернуть на доработку</Button></DialogTrigger>
    <DialogContent className="max-h-[90dvh] overflow-y-auto">
      <DialogHeader><DialogTitle>Вернуть на доработку</DialogTitle>
        <DialogDescription>Наряд № {order.number} · {name(item)}</DialogDescription>
      </DialogHeader>
      <ReworkFields item={item} order={order} form={form} refresh={()=>{setOpen(false);refresh()}} cancel={()=>setOpen(false)}/>
    </DialogContent>
  </Dialog>
}

function ReworkFields({item,order,form,refresh,cancel}) {
  const [stepId,pick]=useState('')
  const choices=item.review_steps
  const step=choices.length===1?choices[0]:choices.find(t=>t.id===stepId)
  return <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        if (!step) return
        form.send('production-rework',{order_id:order.id,item_id:String(item.id),review_task:item.review_task,
          review_version:item.review_version,checked_at:item.quality_checked_at,step_id:step.id,...fields(event.currentTarget)},refresh)
      }}>
        {choices.length>1?<Choice label="Этап возврата" value={stepId} onValueChange={pick}
          options={choices.map(t=>[t.id,(Number(t.position)+1)+'. '+t.name])} />:<p className="font-semibold">{step.name}</p>}
        {step&&<section key={step.id} className="space-y-3">
          {step.outsourced?<p className="text-sm text-muted-foreground">Для доработки появится новый внешний этап. Передачу и стоимость нужно подтвердить заново.</p>:<>
          <p className="text-sm text-muted-foreground">Предыдущий исполнитель · {step.assignee||'Не назначен'}</p>
          <div className="form-grid">
            {step.untimed?<input type="hidden" name="minutes" value={step.planned_minutes}/>:<Field label="План доработки, мин."
              name="minutes" type="number" min={1} max={1440} required defaultValue={step.planned_minutes} />}
            {step.material&&<Field label={step.material+', '+step.unit} name="quantity" inputMode="decimal" required defaultValue={qty(step.norm)} />}
            {step.extra_materials?.map(s=><Field key={s.material_id} label={s.material+', '+s.unit}
              name={'repeat_'+s.material_id} inputMode="decimal" required defaultValue={qty(s.norm)} />)}
          </div>
          {step.material&&<p className="text-sm text-muted-foreground">Зарезервируем указанное количество. Если материал не нужен, укажите 0.</p>}
          </>}
        </section>}
        <Field label="Причина доработки" name="reason" maxLength={500} required />
        <p className="text-sm text-muted-foreground">Повторится только выбранный этап этого изделия. Потребуется новый контроль качества. Сумма для клиники не изменится.</p>
        <Problem>{form.error}</Problem>
        <DialogFooter><Button type="button" variant="outline" disabled={form.pending} onClick={cancel}>Отмена</Button>
          <Button type="submit" disabled={!step||form.pending}>Создать задание</Button></DialogFooter>
      </form>
}
