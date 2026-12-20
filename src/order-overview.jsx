import { useState } from 'react'
import { ArrowRightLeft, Ban, Building2, Check, CircleCheck, ClipboardCheck, Clock3, FileCheck2, FileSearch, Minus, Package, Paperclip, ScanLine, ShieldCheck, UserRound, Wrench } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, date, fields, statusLabels } from './ui'
import { orderFlow } from './order-flow'
import { OrderProgress, statusIcons } from './order-progress'
import { cardStages, orderTone } from './order-stage'
import { OrderTeam } from './order-team'
import { taskBlocker } from './task-status'

const icons={intake:ClipboardCheck,input:ScanLine,work:Wrench,quality:ShieldCheck,issue:Package}

export function CardStatus({order,office}) {
  const {label,tone,key}=orderFlow(order)
  const Icon=tone==='wait'?Clock3:tone==='cancel'?Ban:
    tone==='ready'||tone==='done'?CircleCheck:icons[key]
  return <OrderProgress row={order} office={office} label={label} icon={Icon}/>
}

function Tooth() {
  return <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" className="size-4 shrink-0" aria-hidden="true">
    <path d="M12 4C8.5 2 6 2 4.5 4c-2.7 3 .3 7 1 11 .8 5 1.5 6 2.8 6 2.3 0 1.4-8 3.7-8s1.5 8 3.7 8c1.3 0 2-1 2.8-6 .7-4 3.7-8 1-11C18 2 15.5 2 12 4Z"/>
  </svg>
}

export function CardDescription({order}) {
  const teeth=[...new Set(order.items.filter(item=>!item.canceled_at).flatMap(item=>String(item.teeth||'').match(/[1-4][1-8]/g)||[]))]
  return <span className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
    <span className="inline-flex min-w-0 items-center gap-1.5"><Building2 aria-hidden="true" className="size-4 shrink-0"/>{order.clinic}</span>
    {order.title&&<span className="border-l pl-3">{order.title}</span>}
    {!!teeth.length&&<span className="inline-flex items-center gap-1.5 border-l pl-3"><Tooth/>
      {teeth.length>6?'Зубов · '+teeth.length:(teeth.length===1?'Зуб ':'Зубы ')+teeth.join(', ')}</span>}
  </span>
}

const compactStages={waiting:'Исходные данные',production:'Производство',quality:'Контроль'}

export function CardTimeline({order}) {
  const steps=cardStages(order).filter(step=>!['waiting','transferred','delivered'].includes(step.status)||step.state==='current')
  const index=steps.findIndex(s=>s.state==='current')
  const tone=orderTone(order)
  return <div className="order-flow no-print">
    <ol aria-label="Этапы наряда">
      {steps.map(({status,state,created_at})=>{
        const current=state==='current'
        const Icon=state==='past'?Check:state==='skipped'?Minus:
          statusIcons[status]
        const label=statusLabels[status]
        const detail=created_at?date(created_at,true):state==='skipped'?'Без отметки':
          state==='future'&&['waiting','modeling'].includes(status)?'При необходимости':''
        return <li key={status} aria-current={current?'step':undefined} title={[label,detail].filter(Boolean).join(' · ')}
          data-state={current?tone:state}>
          <Icon aria-hidden="true"/>
          <span className="flow-label">{compactStages[status]?
            <><span className="flow-full">{label}</span><span className="flow-short">{compactStages[status]}</span></>:label}</span>
          {state==='skipped'&&<span className="sr-only">Без отметки</span>}
        </li>
      })}
    </ol>
    <p className="flow-caption" aria-hidden="true">{statusLabels[order.status]} · {index+1} из {steps.length}</p>
  </div>
}

function TechnicianField({task}) {
  const staff=useQuery('technicians')
  return <Result state={staff}>{people=>people.length?
    <Choice label="Техник" name="technician_id" required defaultValue={task.technician_id??undefined}
      options={people.map(person=>[person.id,person.name])}/>:
    <Field label="Исполнитель" name="assignee" defaultValue={task.assignee} required maxLength={100}/>}</Result>
}

function QuickChange({order,csrf,refresh,task}) {
  const [open,setOpen]=useState(false)
  const mutation=useMutation(csrf)
  const text=task?(task.assignee?'Сменить':'Назначить'):'Указать номер файла'
  const Icon=task?ArrowRightLeft:FileCheck2
  function submit(e) {
    e.preventDefault()
    const values=fields(e.currentTarget)
    if (task&&!values.technician_id&&!values.assignee) return
    mutation.send(task?'production-assign':'production-source',
      {order_id:order.id,...(task&&{id:task.id}),...values},()=>{
        setOpen(false)
        refresh()
      })
  }
  return <Dialog open={open} onOpenChange={v=>{if(!mutation.pending){mutation.setError('');setOpen(v)}}}>
    <DialogTrigger asChild>
      <Button variant={task?'link':'outline'} size={task?'sm':'default'} type="button"
        className={task?'h-auto px-0 py-1 has-[>svg]:px-0':undefined}><Icon/>{text}</Button>
    </DialogTrigger>
    {open&&<DialogContent className="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>{task?text+' исполнителя':'Указать номер файла'}</DialogTitle>
        <DialogDescription>{task?task.name:'Если вы уже проверили скан вне Dental, укажите, где его найти. Повторно загружать файл не нужно.'}</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={submit}>
        {task?<TechnicianField task={task}/>:<Field label="Номер файла или ссылка" name="reference" required maxLength={240}/>}
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>setOpen(false)}>Отмена</Button>
          <Button type="submit" disabled={mutation.pending}>{task?'Назначить':'Подтвердить получение файла'}</Button>
        </DialogFooter>
      </form>
    </DialogContent>}
  </Dialog>
}

function ScanCard({order,owner,open,csrf,refresh}) {
  const {scan_state:state}=order
  const canConfirm=state==='missing'&&owner&&order.planned_production&&!order.has_cad_files&&!order.production_paused_at&&
    ['accepted','modeling','production','quality'].includes(order.status)&&order.tasks?.some(t=>!t.scan_ready&&!t.finished_at&&!t.item_canceled_at)
  const action={
    missing:['Нужен скан',canConfirm?<>Файл или номер <span className="@max-[265px]:sr-only">проверенного </span>скана.</>:'Добавьте файл STL, PLY или OBJ для проверки.','Загрузить скан'],
    review:['Скан на проверке',owner?'Проверьте новую версию и примите решение.':'Скан проверяет владелец лаборатории.',owner?'Проверить скан':'Открыть файлы'],
    replace:['Нужна замена скана','В разделе «Файлы» есть причина отказа и форма загрузки исправленного скана.','Заменить скан'],
    verified:['Скан проверен',order.clarification_pending?'Открытый запрос врачу требует отдельного ответа.':'Для приёмки наряда нужно подтверждение лаборатории.','Открыть файлы'],
  }[state]
  const Icon=state==='missing'||state==='replace'?Paperclip:FileSearch
  return <section aria-label="Скан наряда" className="order-scan grid min-w-0 content-center rounded-xl border bg-card px-4 py-3">
    <ScanLine aria-hidden="true" className="order-scan-icon self-center text-primary" strokeWidth={1.35}/>
    <div className="@container">
      <h2 className="text-xl font-semibold">{action[0]}</h2>
      <p className="mt-1 text-sm text-muted-foreground">{action[1]}</p>
    </div>
    <div className="order-scan-actions flex gap-2">
      <Button type="button" onClick={open}><Icon/>{action[2]}</Button>
      {canConfirm&&<QuickChange {...{order,csrf,refresh}}/>}
    </div>
  </section>
}

function TeamCard({order,owner,csrf,refresh}) {
  const solo=order.team.length===1?order.team[0]:null
  const simple=solo&&solo.task_id&&!solo.supply_gaps?.length&&!solo.prior_open&&!solo.pause_reason&&!order.production_paused_at&&solo.state!=='scan'
  const task=simple&&owner&&order.tasks?.find(t=>String(t.id)===String(solo.task_id))
  const canAssign=task&&['accepted','production','quality'].includes(order.status)&&!task.started_at&&!task.finished_at&&
    !task.outsourced&&!task.item_canceled_at&&!(task.journal_order&&task.work_code_id)
  const initials=solo?.assignee?.trim().split(/\s+/).slice(0,2).map(s=>s[0]).join('')
  const progress=simple&&order.team_progress?.[solo.task_id]
  const reason=progress&&taskBlocker({...progress,assignee:solo.assignee,started_at:solo.state==='started'})
  return <section aria-label="Исполнители" className="flex min-w-0 flex-col justify-center rounded-xl border bg-card px-4 py-3 [overflow-wrap:anywhere]">
    <div className="mb-1.5 flex flex-wrap items-center justify-between gap-2">
      <h2 className="font-semibold">{simple?'Исполнитель':'Исполнители'}</h2>
      {canAssign&&<QuickChange {...{order,csrf,refresh,task}}/>}
    </div>
    {simple?<div className="flex items-center gap-2">
      <span className="grid size-8 shrink-0 place-items-center rounded-full bg-accent text-sm font-bold uppercase text-primary">
        {initials||<UserRound className="size-5"/>}
      </span>
      <div className="flex flex-wrap items-baseline gap-x-2">
        <p className="font-semibold @max-[350px]:text-sm">{solo.assignee||'Не назначен'}</p>
        <p className="text-sm text-muted-foreground @max-[350px]:text-[13px]">{reason==='Ожидает скан'&&solo.assignee?
          <>Зубной техник<span className="sr-only"> · {reason}</span></>:reason||({started:'В работе',done:'Выполнено',assigned:'Назначено',paused:'На паузе'})[solo.state]}</p>
      </div>
    </div>:<OrderTeam order={order} detail/>}
  </section>
}

export function OrderOverview({hideScan,order,owner,office,main,open,csrf,refresh}) {
  const scan=!hideScan&&main&&order.scan_state&&(order.scan_state!=='verified'||order.status==='waiting')&&
    !(office&&['waiting','new'].includes(order.status)&&order.scan_state==='missing')
  const team=office&&!!order.team?.length
  if (!scan&&!team) return null
  return <div className="order-overview mb-4">
    <div className={'grid gap-4 '+(scan&&team?'order-overview-pair':'')}>
      {scan&&<ScanCard {...{order,owner,open,csrf,refresh}}/>}
      {team&&<TeamCard {...{order,owner,csrf,refresh}}/>}
    </div>
  </div>
}
