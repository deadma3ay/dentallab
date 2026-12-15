import { zonedFormatter } from './lab-time'
import { useId, useState } from 'react'
import { ArrowRightLeft, History } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Choice, date, Field, fields, Problem } from './ui'
import { useMutation, useQuery } from './api'

const muted='text-sm text-muted-foreground'
const pct=bp=>(Number(bp)/100).toLocaleString('ru-RU')+' %'
const span=s=>[Math.floor(s/3600),Math.floor(s/60)%60,s%60].map(v=>String(v).padStart(2,'0')).join(':')
const states={accepted:'Принято',pending:'Ожидает ответа',declined:'Отклонено',withdrawn:'Отозвано'}
const local=zonedFormatter('ru-RU',{dateStyle:'short',timeStyle:'medium'})
const instant=value=>local.format(new Date(value))

function Interval({start,end,seconds}) {
  const active=Number(seconds)
  // Both boundaries come from the server. An order pause and a task
  // pause can overlap. Their durations cannot be added independently.
  const wait=end?Math.max(0,Math.floor((Date.parse(end)-Date.parse(start))/1000)-active):0
  return <div className="text-sm proportional-nums">
    <p className={muted}>С {instant(start)}{end&&' до '+instant(end)}</p>
    <p>Активное время {span(active)}{end&&' · ожидание '+span(wait)}</p>
  </div>
}

function HistoryRows({task}) {
  const end=task.timer_seconds??task.elapsed_seconds
  return <div className="space-y-3 text-sm [overflow-wrap:anywhere]">
    {task.shifts.map(row=><div key={row.id} className="space-y-1 border-b pb-3">
      <p className="font-medium">{row.from_name} → {row.to_name}</p>
      <p>{row.note}</p>
      <p className={muted}>{date(row.requested_at,true)} · {row.author}</p>
      <p>{states[row.outcome]}{row.resolved_at&&' · '+date(row.resolved_at,true)+' · '+row.resolved_by}</p>
      {row.response&&<p>{row.response}</p>}
      {row.outcome==='accepted'&&<>
        <Interval start={row.since} end={row.resolved_at} seconds={row.seconds}/>
        {row.share_bp!=null&&<p>{row.from_name} · доля {pct(row.share_bp)}</p>}
      </>}
    </div>)}
    {task.shift_id&&<div className="space-y-1">
      <p className="font-medium">{task.assignee}</p>
      {end!=null&&<Interval start={task.shift_since} end={task.finished_at} seconds={Math.max(0,Number(end)-Number(task.shift_offset))}/>}
      {task.work_code_id&&!task.finished_at&&<p>Осталось распределить {pct(10000-task.shift_allocated)}</p>}
    </div>}
  </div>
}

export function ShiftControl({task,csrf,refresh}) {
  const noteId=useId()
  const [mode,setMode]=useState('')
  const form=useMutation(csrf)
  const rows=task.shifts??[]
  const last=rows.at(-1)
  if (!task.shift_options&&!last) return null
  const offer=rows.find(row=>row.outcome==='pending')
  const history=mode==='history'
  const remaining=10000-Number(task.shift_allocated??0)
  function send(data) {
    form.send('production-shift',{order_id:task.order_id,id:task.id,...data},()=>{
      setMode('')
      refresh()
    })
  }
  function show(next) {form.setError('');setMode(next)}
  return <div className="mt-2 max-w-80 space-y-2 whitespace-normal text-sm [overflow-wrap:anywhere]">
    {offer&&<p>Передача · ждём ответа от {offer.to_name}</p>}
    {last?.outcome==='declined'&&<p>Отказ · {last.response}</p>}
    {task.shift_id&&!task.finished_at&&<p className={muted}>Смена с {date(task.shift_since,true)}
      {task.shift_allocated>0?' · распределено '+pct(task.shift_allocated):''}</p>}
    <Dialog open={!!mode} onOpenChange={v=>{if(!v&&!form.pending)show('')}}>
      <div className="flex flex-wrap gap-2">
        {task.shift_options&&<DialogTrigger asChild>
          <Button type="button" className="min-h-11 lg:min-h-8" size="sm" variant="outline"
            disabled={!offer&&task.order_paused} onClick={()=>show('offer')}>
            <ArrowRightLeft/>{offer?'Запрос передачи':'Передать смену'}
          </Button>
        </DialogTrigger>}
        {last&&<Button type="button" className="min-h-11 lg:min-h-8" size="sm" variant="ghost" onClick={()=>show('history')}>
          <History/>История смен
        </Button>}
      </div>
      <DialogContent className="max-h-[92dvh] overflow-y-auto p-4 sm:max-w-lg sm:p-5 [&>[data-slot=dialog-close]]:right-1 [&>[data-slot=dialog-close]]:top-1 [&>[data-slot=dialog-close]]:grid [&>[data-slot=dialog-close]]:size-11 [&>[data-slot=dialog-close]]:place-items-center">
        <DialogHeader className="pr-7 text-left">
          <DialogTitle>{history?'История смен':offer?'Передача смены':'Передать смену'}</DialogTitle>
          <DialogDescription className="[overflow-wrap:anywhere]">№ {task.number} · {[task.name,task.item_teeth,task.assignee].filter(Boolean).join(' · ')}</DialogDescription>
        </DialogHeader>
        {history?<HistoryRows task={task}/>:offer?<>
          <div className="space-y-2 text-sm [overflow-wrap:anywhere]">
            <p>Ожидаем подтверждения · {offer.to_name}</p><p>{offer.note}</p>
            {offer.share_bp!=null&&<p>Выполнено за смену {pct(offer.share_bp)}</p>}
            <p className={muted}>До подтверждения задание остаётся у текущего исполнителя.</p>
          </div>
          <DialogFooter><Button type="button" variant="outline" disabled={form.pending}
            onClick={()=>send({decision:'withdraw',offer:offer.id})}>Отозвать запрос</Button></DialogFooter>
        </>:!task.shift_options?.length?<p className={muted}>Нет другого техника с действующим допуском. Сообщите владельцу.</p>:
        <form className="min-w-0 space-y-4" onSubmit={e=>{
          e.preventDefault()
          send({...fields(e.currentTarget),decision:'offer',revision:Number(task.assignment_revision)})
        }}>
          <Choice label="Кто продолжит работу" name="to_id" required placeholder="Выберите техника"
            options={task.shift_options.map(p=>[p.id,p.name])}/>
          {task.work_code_id&&<div className="space-y-2">
            <Field label="Выполнено за эту смену, %" name="percent" inputMode="decimal" maxLength={6} required/>
            <p className={muted}>Укажите долю от всей операции. Доступно {pct(remaining)}. Оставьте часть коллеге. Доли проверит владелец.</p>
          </div>}
          <div className="field">
            <Label htmlFor={noteId}>Что осталось сделать</Label>
            <Textarea id={noteId} name="note" className="max-h-44 min-h-20 resize-y" maxLength={300} required/>
          </div>
          <p className={muted}>{task.task_paused_at?'При приёмке таймер продолжит следующий техник.':
            'До приёмки таймер идёт у текущего исполнителя. Если работа остановилась, поставьте её на паузу.'} Резерв останется у задания.</p>
          <DialogFooter>
            <Button type="button" variant="outline" disabled={form.pending} onClick={()=>show('')}>Отмена</Button>
            <Button type="submit" disabled={form.pending}>Предложить передачу</Button>
          </DialogFooter>
        </form>}
        <Problem>{form.error}</Problem>
      </DialogContent>
    </Dialog>
  </div>
}

function IncomingShift({row,csrf,reload}) {
  const form=useMutation(csrf)
  const [decline,show]=useState(false)
  const submit=(decision,extra={})=>form.send('production-shift',
    {id:row.id,order_id:row.order_id,decision,offer:row.offer,...extra},reload)
  return <article className="panel mb-4 min-w-0 space-y-3 p-4 text-sm [overflow-wrap:anywhere]" aria-label="Входящая передача">
    <h2 className="text-base font-semibold">Передача смены · № {row.number} · {row.operation}</h2>
    <p>{[row.item_name,row.teeth,row.case_code].filter(Boolean).join(' · ')}</p>
    <div className="rounded-lg bg-muted p-3">
      <p className={muted}>{row.from_name} · {date(row.requested_at,true)}</p>
      <p className="mt-1">{row.note}</p>
    </div>
    {row.share_bp!=null&&<p>За эту смену выполнено {pct(row.share_bp)}. Осталось распределить {pct(row.remaining)}.</p>}
    <p className={muted}>{row.paused?'Заказ на паузе. Принять можно после возобновления.':
      row.resume?'После приёмки пауза закончится и таймер пойдёт у вас.':'После приёмки таймер продолжится у вас. Резерв сохранится.'}</p>
    <Problem>{form.error}</Problem>
    {decline?<form className="space-y-2" onSubmit={e=>{e.preventDefault();submit('decline',fields(e.currentTarget))}}>
      <Field label="Причина отказа" name="response" maxLength={300} required/>
      <div className="flex flex-wrap gap-2"><Button type="button" variant="outline" onClick={()=>show(false)}>Назад</Button>
        <Button type="submit" disabled={form.pending}>Подтвердить отказ</Button></div>
    </form>:<div className="flex flex-wrap gap-2">
      <Button type="button" className="min-h-11" disabled={row.paused||form.pending} onClick={()=>submit('accept')}>Принять смену</Button>
      <Button type="button" className="min-h-11" disabled={form.pending} variant="outline" onClick={()=>show(true)}>Отклонить</Button>
    </div>}
  </article>
}

export function ShiftInbox({orderId,csrf,reload}) {
  const params=orderId?{order:orderId}:{}
  const result=useQuery('production-shifts',params,15000)
  if (result.error) return <Problem>{result.error}</Problem>
  if (result.dataKey!==JSON.stringify(params)) return null
  return result.data?.map(row=><IncomingShift key={row.offer} row={row} csrf={csrf} reload={reload}/>)
}
