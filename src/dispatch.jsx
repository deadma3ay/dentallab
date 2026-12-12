import { useState } from 'react'
import { CalendarClock, RefreshCw, UserRound } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Field, Problem, Result, date } from './ui'

const time=value=>value?value.slice(8,10)+'.'+value.slice(5,7)+' в '+value.slice(11,16):'срок уточняется'
const muted='text-sm text-muted-foreground'
export const guided=task=>task.journal_order&&task.can_pause_task&&task.work_dispatch==='assign'&&
  !task.started_at&&!task.finished_at&&!task.item_canceled_at&&['accepted','production','quality'].includes(task.order_status)

export function TechnicianDecision({task,csrf,refresh}) {
  const [open,show]=useState(false)
  const mutation=useMutation(csrf)
  if (!guided(task)) return null
  return <Dialog open={open} onOpenChange={value=>{if(!mutation.pending){mutation.setError('');show(value)}}}>
    <DialogTrigger asChild>
      <Button type="button" className="mt-1 flex max-lg:min-h-11" size="sm" variant="outline">
        <UserRound/>{task.technician_id?'Заменить':'Подобрать техника'}
      </Button>
    </DialogTrigger>
    <DialogContent className="max-h-[92dvh] overflow-y-auto p-4 sm:max-w-xl sm:p-5 [&>[data-slot=dialog-close]]:right-1 [&>[data-slot=dialog-close]]:top-1 [&>[data-slot=dialog-close]]:grid [&>[data-slot=dialog-close]]:size-11 [&>[data-slot=dialog-close]]:place-items-center">
      <DialogHeader className="pr-7 text-left">
        <DialogTitle>Исполнитель · наряд № {task.number}</DialogTitle>
        <DialogDescription className="[overflow-wrap:anywhere]">{[task.name,task.item_teeth,task.planned_minutes+' мин'].filter(Boolean).join(' · ')}</DialogDescription>
      </DialogHeader>
      {open&&<Decision task={task} mutation={mutation} done={()=>{show(false);refresh()}}/>}
    </DialogContent>
  </Dialog>
}

function Decision({task,mutation,done}) {
  const [choice,select]=useState('')
  const [reason,explain]=useState('')
  const params={id:task.id,...(choice&&{technician_id:choice})}
  const review=useQuery('production-dispatch',params)
  const reset=()=>{select('');mutation.setError('');review.refresh()}
  if (review.error) return <><Problem>{review.error}</Problem>
    <Button type="button" variant="outline" onClick={reset}>Обновить расчёт</Button></>
  if (review.loading||review.dataKey!==JSON.stringify(params)) return <p className={muted}>Проверяем смены и очередь…</p>
  const data=review.data
  const {choices,selected,slot,station,history,impacts,reason:warning}=data
  const replacing=!!data.task.technician_id
  const same=selected===data.task.technician_id
  const needReason=replacing||!!warning||impacts.length>0||selected!==data.recommended
  return <>
    <div className="space-y-2 rounded-lg border p-3 text-sm [overflow-wrap:anywhere]">
      <p className="font-medium">Срок наряда · {date(data.task.due_on)}</p>
      {data.task.assignee&&<p>Назначен · {data.task.assignee}</p>}
      {station&&<p>Оборудование · {station}</p>}
      <p className={muted}>{data.automatic?'Для новых заданий включено автоназначение.':'Окончательный выбор за владельцем.'} Учтены допуски, смены и время в очереди.</p>
    </div>
    {choices.length>0?<div className="min-w-0 space-y-2" role="group" aria-label="Доступные техники">
      {choices.map(c=><Button type="button" variant="outline" className="block h-auto min-h-11 w-full whitespace-normal px-3 py-2 text-left aria-pressed:border-primary aria-pressed:bg-accent"
        key={c.technician} aria-pressed={selected===c.technician} disabled={mutation.pending}
        onClick={()=>{if(c.technician!==selected){select(c.technician);mutation.setError('')}}}>
        <span className="block font-semibold [overflow-wrap:anywhere]">{c.name}{c.technician===data.recommended&&' · Рекомендован'}</span>
        <span className="block text-sm font-normal text-muted-foreground">
          {c.start?time(c.start)+'–'+c.end.slice(11,16)+' · Загрузка до этапа '+c.load+' мин':'Свободное время не подтверждено'}
        </span>
      </Button>)}
    </div>:<p className="text-sm">Нет техников с действующим допуском. <a className="table-link" href="#/piecework/settings">Проверить допуски</a></p>}
    {slot?.waits_for_station&&<p className={muted}>Начало сдвинуто до освобождения оборудования.</p>}
    {warning&&<p className="text-sm text-amber-900" role="status">{warning}</p>}
    {impacts.length>0&&<div role="status" className="space-y-1 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
      <p className="font-semibold">Сроки под риском</p>
      {impacts.map((r,i)=><p key={i}>№ {r.number} · {r.label} · до {time(r.due)}, расчёт — {time(r.estimate)}</p>)}
      <p>Проверьте сроки до назначения. Обещанные даты сохранятся.</p>
    </div>}
    {history.length>0&&<details className="text-sm">
      <summary className="cursor-pointer font-medium text-primary">История назначений · {history.length}</summary>
      <ol className="mt-2 divide-y">{history.map(h=><li key={h.revision} className="py-2 [overflow-wrap:anywhere]">
        <p>{h.technician_name} · {h.method==='rule'?'Автоматически':h.author}</p>
        <p className={muted}>{date(h.changed_at,true)}{h.reason&&' · '+h.reason}</p>
      </li>)}</ol>
    </details>}
    {needReason&&selected&&!same&&<Field label="Причина решения" maxLength={240} value={reason} onChange={event=>explain(event.target.value)} />}
    <Problem>{mutation.error}</Problem>
    <DialogFooter className="border-t pt-3 max-lg:[&_button]:min-h-11">
      <Button type="button" variant="outline" disabled={mutation.pending} onClick={reset}><RefreshCw/>Обновить расчёт</Button>
      <Button type="button" disabled={mutation.pending||same||!selected||(needReason&&!reason.trim())}
        onClick={()=>mutation.send('production-assign',{id:task.id,order_id:task.order_id,technician_id:selected,
          version:data.version,reason:needReason?reason.trim():''},done)}>
        {replacing?'Заменить техника':'Назначить'}
      </Button>
    </DialogFooter>
  </>
}

export function LeadSuggestions({number}) {
  const [show,toggle]=useState(false)
  return <>
    <Button type="button" variant="outline" className="max-lg:min-h-11" onClick={()=>toggle(!show)} aria-expanded={show}>
      <CalendarClock/>{show?'Скрыть подбор':'Подбор техников'}</Button>
    {show&&<Advice number={number}/>}
  </>
}

function Advice({number}) {
  const result=useQuery('production-advice',{number},30000)
  return <Result state={result}>{data=><div className="space-y-2 rounded-lg border p-3 text-sm">
    {data.reason||(!data.rows.length?'Свободных заданий для назначения нет.':'Подбор по допускам и сменам. Назначение подтверждает владелец.')}
    {data.rows.map((r,i)=><p key={i}>{[r.operation,r.teeth,r.person,time(r.start)+'–'+r.end.slice(11,16)].filter(Boolean).join(' · ')}</p>)}
    {data.late&&<p className="font-medium text-amber-900">Под угрозой срок этапа или наряда. Сообщите владельцу.</p>}
  </div>}</Result>
}
