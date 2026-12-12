import { useState } from 'react'
import { CalendarClock, CalendarPlus, MapPin, Truck } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, date, fields } from './ui'

const modes={delivery:'Курьер',self:'Самовывоз',digital:'По файлам'}
const states={planned:'Запланирована',packed:'Упаковано',doctor:'У врача на примерке',returning:'Ждём возврат',completed:'Завершена',canceled:'Отменена'}
const events={planned:'Назначена',moved:'Перенесена',location:'Изменена точка примерки',packed:'Промежуточный контроль',doctor:'Передано врачу',
  feedback:'Решение врача',received:'Завершение',canceled:'Отмена'}
const actions={
  new:['Назначить примерку','Выберите изделия и последнюю операцию до примерки. Следующие этапы продолжатся после возврата.'],
  move:['Перенести примерку','План заданий и окно визита обновятся. Срок окончательной сдачи сохранится.'],
  cancel:['Отменить примерку','Задания продолжатся без этой примерки. Связанный выезд будет отменён.'],
  pack:['Проверить к примерке','Подтвердите состав и промежуточную готовность. Окончательный контроль пройдёт после примерки.'],
  handoff:['Передать на примерку','Передача без акта сдачи и начислений. Укажите фактического получателя.'],
  feedback:['Результат примерки','Отметьте результат и при необходимости укажите, какие изделия нужно исправить.'],
  receive:['Принять возврат','Подтвердите, что весь комплект вернулся в лабораторию. После приёмки откроется следующий этап.'],
}
const label=i=>[i.item_name||i.name,i.teeth].filter(Boolean).join(' · ')
const windowLabel=f=>date(f.visit_date)+' · '+f.window_from.slice(0,5)+'–'+f.window_to.slice(0,5)
const hint='text-sm text-muted-foreground'

function WindowFields({data,initial,back=false}) {
  return <div className="grid gap-3 sm:grid-cols-2">
    <Field className="sm:col-span-2" label={back?'Дата обратного забора':'Дата примерки'} type="date" name="visit_date" required
      min={data.today} defaultValue={initial?.visit_date||data.today}/>
    <Field label="С" type="time" name="window_from" required defaultValue={initial?.window_from.slice(0,5)||'10:00'}/>
    <Field label="До" type="time" name="window_to" required defaultValue={initial?.window_to.slice(0,5)||'12:00'}/>
  </div>
}

function Pick({ name,checked,onChange }) {
  return <Label className="flex items-start gap-2 leading-5">
    <Checkbox className="mt-0.5" checked={checked} onCheckedChange={onChange} />{name}
  </Label>
}

function FitForm({action,ctx,f,close}) {
  const {data,orderId,csrf,refresh}=ctx
  const mutation=useMutation(csrf)
  const [picked,setPicked]=useState({})
  const [mode,setMode]=useState(data.default_mode)
  const [result,setResult]=useState('fits')
  const [confirmed,setConfirmed]=useState(false)
  const choices=new Map()
  data.options.forEach(step=>{
    if (!choices.has(step.item_id)) choices.set(step.item_id,[])
    choices.get(step.item_id).push(step)
  })
  const select=(k,v)=>setPicked(current=>({...current,[k]:v}))
  const submit=e=>{
    e.preventDefault()
    const body={order_id:orderId,...fields(e.currentTarget)}
    if (f) Object.assign(body,{id:f.id,revision:f.revision})
    if (action==='new') Object.assign(body,{mode,checkpoints:Object.values(picked).filter(Boolean)})
    if (action==='pack') body.checked=confirmed
    if (action==='feedback') Object.assign(body,{decision:result,item_ids:Object.keys(picked).filter(k=>picked[k])})
    mutation.send('fitting-'+action,body,()=>{close();refresh()})
  }
  const enabled=action==='new'||(action==='feedback'&&result==='adjust')?Object.values(picked).some(Boolean):
    ['pack','receive'].includes(action)?confirmed:true
  return <form className="min-w-0 space-y-4" onSubmit={submit}>
    {f&&<div className="space-y-1 rounded-lg bg-muted p-3 text-sm">
      <strong>{windowLabel(f)} · {modes[f.mode]}</strong>
      {f.items.map(i=><p key={i.item_id}>{label(i)}{i.correction?' · исправление':''}</p>)}
    </div>}
    {action==='new'&&<>
      <div className="space-y-3 rounded-lg border p-3">{Array.from(choices.entries()).map(([key,list])=>
        <div className="space-y-2" key={key}>
          <Pick name={label(list[0])} checked={Boolean(picked[key])} onChange={v=>select(key,v?list.at(-1).id:null)}/>
          {picked[key]&&<Choice label="После операции" options={list.map(t=>[t.id,(t.position+1)+'. '+t.name+(t.done?' · выполнено':'')])}
            value={picked[key]} onValueChange={v=>select(key,v)}/>}
        </div>)}</div>
      <Choice label="Передача" value={mode} onValueChange={setMode} options={Object.entries(modes)}/>
      {mode!=='digital'&&<Field name="address" label="Точка примерки" defaultValue={data.address} maxLength={350} required/>}
      <Field name="contact" label="Контакт" defaultValue={data.contact||data.doctor} maxLength={200} required/>
    </>}
    {['new','move'].includes(action)&&<>
      <WindowFields data={data} initial={f}/>
      <p className={hint}>Окончательная сдача · {date(data.final)}</p>
    </>}
    {['move','cancel'].includes(action)&&<Field label="Причина" name="reason" maxLength={300} required/>}
    {action==='pack'&&<Pick checked={confirmed} onChange={setConfirmed}
      name={f.mode==='digital'?'Проверил файлы для врача':'Проверил изделия и состав упаковки «На примерку»'} />}
    {action==='handoff'&&<Field label="Получатель" name="recipient" required maxLength={140}/>}
    {action==='feedback'&&<>
      {data.staff&&<Field label="Кто сообщил результат" name="reported_by" required maxLength={100}/>}
      <Choice label="Решение врача" value={result} onValueChange={setResult} options={[['fits','Подходит'],['adjust','Нужна корректировка']]}/>
      {result==='adjust'&&<div className="space-y-3"><strong className="text-sm">Что исправить</strong>
        {f.items.map(i=><Pick key={i.item_id} name={label(i)} checked={Boolean(picked[i.item_id])} onChange={v=>select(i.item_id,v)}/>)}</div>}
      <Field name="comment" label="Комментарий врача" maxLength={450} required={result==='adjust'}/>
      {f.mode==='delivery'&&<WindowFields data={data} back/>}
      {f.mode!=='digital'&&<p className={hint}>Для продолжения работ верните комплект в лабораторию.</p>}
    </>}
    {action==='receive'&&<>
      <Field label="Кто вернул изделия" name="sender" required maxLength={140}/>
      <Pick name="Все изделия приняты в цехе" checked={confirmed} onChange={setConfirmed}/>
    </>}
    <Problem>{mutation.error}</Problem>
    <DialogFooter>
      <DialogClose asChild><Button type="button" disabled={mutation.pending} variant="outline">Назад</Button></DialogClose>
      <Button type="submit" disabled={!enabled||mutation.pending}>{action==='feedback'?'Сохранить результат':
        action==='pack'&&f.mode==='digital'?'Передать врачу':'Подтвердить'}</Button>
    </DialogFooter>
  </form>
}

function FitDialog({action,ctx,f}) {
  const [open,setOpen]=useState(false)
  const [title,description]=actions[action]
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild><Button size="sm" variant={['move','cancel','new'].includes(action)?'outline':'default'}>
      {action==='new'?<CalendarPlus />:action==='move'?<CalendarClock />:null}{title}
    </Button></DialogTrigger>
    <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-lg">
      <DialogHeader><DialogTitle>{title}</DialogTitle><DialogDescription>{description}</DialogDescription></DialogHeader>
      {open&&<FitForm action={action} ctx={ctx} f={f} close={()=>setOpen(false)} />}
    </DialogContent>
  </Dialog>
}

function Appointment({f,ctx}) {
  const {staff,owner}=ctx.data
  const active=!['canceled','completed'].includes(f.status)
  const ready=f.items.every(i=>i.ready)
  const call=action=><FitDialog action={action} ctx={ctx} f={f}/>
  return <article className="space-y-3 border-t pt-3 text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <strong>{windowLabel(f)}</strong><Badge variant="secondary">{states[f.status]}</Badge>
    </div>
    <p className={hint}><MapPin className="mr-1 inline size-4" />{f.address} · {f.contact}</p>
    {f.pickup&&(f.pickup_address!==f.address||f.pickup_contact!==f.contact)&&
      <p className={hint}>Обратный забор · {f.pickup_address} · {f.pickup_contact}</p>}
    {f.conflict&&active&&<p className="font-medium text-amber-800">Проверьте сроки. До примерки может не хватить времени или она назначена после сдачи {date(ctx.data.final)}.</p>}
    <ul className="space-y-1">{f.items.map(item=><li key={item.item_id}>
      {label(item)}{item.step&&' · '+item.step}{item.correction?' · на корректировку':null}
      {f.status==='planned'&&staff&&<span className={hint}>{item.ready?' · этап выполнен':' · в плане'}</span>}
      {item.files?.map(file=><a key={file.id} className="block break-all text-primary hover:underline"
        href={'/api.php?action=cad-download&id='+file.id}>{file.title}.{file.format} · версия {file.version}</a>)}
    </li>)}</ul>
    <p className={hint}>{modes[f.mode]}{f.recipient?' · получил '+f.recipient:f.dispatched?' · у курьера':''}{f.collected?' · возврат у курьера':''}</p>
    {f.decision&&<p><strong>{f.decision==='fits'?'Подходит':'Нужна корректировка'}</strong>{f.comment&&' · '+f.comment}</p>}
    <div className="flex flex-wrap items-center gap-2">
      {f.status==='planned'&&ready&&owner&&call('pack')}
      {f.status==='packed'&&staff&&f.mode==='self'&&call('handoff')}
      {f.status==='doctor'&&call('feedback')}
      {f.status==='returning'&&staff&&f.mode==='self'&&call('receive')}
      {f.can_move&&call('move')}
      {staff&&f.can_move&&call('cancel')}
      {f.outbound&&<Button size="sm" variant="outline" asChild><a href={'#/logistics/'+f.outbound}><Truck />На примерку</a></Button>}
      {f.pickup&&<Button size="sm" variant="outline" asChild><a href={'#/logistics/'+f.pickup}><Truck />Обратный забор</a></Button>}
      {f.mode==='digital'&&<Button size="sm" variant="outline" asChild><a href={'#/orders/'+ctx.orderId+'?tab=files'}>Файлы</a></Button>}
    </div>
    <details><summary className="cursor-pointer text-muted-foreground">История примерки</summary>
      <ul className="mt-2 space-y-2">{f.events.map((ev,i)=><li className="break-words" key={i}>
        {events[ev.action]}{['planned','moved'].includes(ev.action)&&' · '+windowLabel(ev)}{ev.note&&' · '+ev.note}
        <p className={hint}>{date(ev.created_at,true)} · {ev.author}</p>
      </li>)}</ul>
    </details>
  </article>
}

export function Fittings({orderId,csrf,onUpdate}) {
  const result=useQuery('fittings',{order_id:orderId})
  const refresh=()=>{result.refresh();onUpdate()}
  return <Result state={result}>{data=>{
    if (!data.history.length&&!data.options.length) return null
    const ctx={orderId,csrf,data,refresh}
    const past=data.history.filter(f=>['completed','canceled'].includes(f.status))
    return <section className="panel space-y-3 p-4" aria-label="Примерки">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="font-semibold">Примерки</h3>
        {data.options.length>0&&<FitDialog ctx={ctx} action="new"/>}
      </div>
      {data.history.filter(f=>!past.includes(f)).map(f=><Appointment key={f.id} f={f} ctx={ctx}/>)}
      {past.length>0&&<details><summary className="cursor-pointer text-sm text-muted-foreground">Завершённые и отменённые · {past.length}</summary>
        <div className="mt-3 space-y-3">{past.map(f=><Appointment key={f.id} f={f} ctx={ctx}/>)}</div>
      </details>}
    </section>
  }}</Result>
}
