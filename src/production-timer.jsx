import { useEffect, useState } from 'react'
import { PencilLine, Timer } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation } from './api'
import { HistorySummary, date, Field, Problem } from './ui'

function useElapsed(seconds,paused) {
  const [elapsed,setElapsed]=useState(Number(seconds))
  useEffect(()=>{
    setElapsed(Number(seconds))
    if (paused) return
    const started=performance.now()
    const tick=setInterval(()=>setElapsed(Number(seconds)+Math.floor((performance.now()-started)/1000)),1000)
    return ()=>clearInterval(tick)
  },[seconds,paused])
  return elapsed
}

const clock=value=>[Math.floor(value/3600),Math.floor(value/60)%60,value%60].map(n=>String(n).padStart(2,'0')).join(':')
const remaining=(task,elapsed)=>task.time_estimate?
  Number(task.time_estimate.elapsed_seconds)+task.time_estimate.minutes*60-elapsed:task.planned_minutes*60-elapsed

export function ProductionTimer({ task, seconds, paused:orderPaused }) {
  const paused=task?(task.order_paused||task.task_paused_at):orderPaused
  const elapsed=useElapsed(task?task.elapsed_seconds:seconds,paused)
  const left=task?remaining(task,elapsed):0
  return <div className="flex flex-wrap items-center gap-2 text-sm proportional-nums" aria-label="Учтённое время операции">
    <Timer size={16} />{clock(elapsed)}{paused&&<span className="text-muted-foreground">На паузе</span>}
    {task?.planned_minutes>0&&<span className={left<=0?'text-amber-900':'text-muted-foreground'}>
      {left>0?(task.time_estimate?'По оценке ещё ':'Осталось ')+Math.ceil(left/60)+' мин':
        task.time_estimate?'Оценка истекла':left===0?'Норматив исчерпан':'Сверх нормы '+clock(-left)}
    </span>}
  </div>
}

function EstimateDetails({entry}) {
  return <div className="space-y-1 text-sm [overflow-wrap:anywhere]">
    <p>{entry.author} · {date(entry.recorded_at,true)}</p>
    <p>По таймеру {clock(entry.elapsed_seconds)} · Ещё {entry.minutes} мин</p>
    <p className="text-muted-foreground">{entry.reason}</p>
  </div>
}

export function EstimateControl({task,csrf,refresh,onConflict}) {
  const mutation=useMutation(csrf)
  const [snapshot,setSnapshot]=useState(null)
  const history=task.estimate_history
  const canEdit=task.can_pause_task&&task.elapsed_seconds!=null&&!task.item_canceled_at&&
    ['accepted','production','quality'].includes(task.order_status)
  function open(v) {
    mutation.setError('')
    setSnapshot(v?{id:task.id,order_id:task.order_id,shift_id:task.shift_id,revision:task.time_estimate?.revision??0,
      order_paused:task.order_paused,task_paused_at:task.task_paused_at,last_pause_id:task.pauses[0]?.id}:null)
  }
  function save(event) {
    event.preventDefault()
    const form=new FormData(event.currentTarget)
    mutation.send('production-time-estimate',{...snapshot,minutes:form.get('minutes'),reason:form.get('reason')},
      ()=>{open(false);refresh()},failure=>{
        if (failure.status===409&&onConflict) {
          open(false)
          onConflict('Наряд № '+task.number+' · '+task.name+'. Оценка не сохранена. '+failure.message)
        }
      })
  }
  if (!canEdit&&!history?.length) return null
  return <div className="my-1 space-y-2 whitespace-normal">
    {canEdit&&<Dialog open={!!snapshot} onOpenChange={open}>
      <DialogTrigger asChild>
        <Button type="button" className="min-h-11 lg:min-h-8" size="sm"
          variant={remaining(task,task.elapsed_seconds)<=0?'outline':'ghost'}><PencilLine/>Оценить время</Button>
      </DialogTrigger>
      <DialogContent className="max-h-[92dvh] overflow-y-auto p-4 sm:max-w-md sm:p-5 [&>[data-slot=dialog-close]]:right-1 [&>[data-slot=dialog-close]]:top-1 [&>[data-slot=dialog-close]]:size-11">
        <DialogHeader className="pr-7 text-left">
          <DialogTitle>Сколько работы осталось?</DialogTitle>
          <DialogDescription className="[overflow-wrap:anywhere]">№ {task.number} · {[task.name,task.item_teeth].filter(Boolean).join(' · ')}</DialogDescription>
        </DialogHeader>
        <section className="space-y-2 rounded-lg bg-muted p-3 text-sm">
          <p>Норма {task.planned_minutes} мин</p>
          <ProductionTimer task={task}/>
          {task.time_estimate&&<EstimateDetails entry={task.time_estimate}/>}
        </section>
        <form className="min-w-0 space-y-4 max-lg:[&_input]:h-11" onSubmit={save}>
          <Field label="Осталось активной работы, мин" name="minutes" type="number" inputMode="numeric" min="1" max="480" required/>
          <Field label="Причина уточнения" name="reason" maxLength={240} required/>
          <p className="text-sm text-muted-foreground">Для расчёта очереди. Паузы не расходуют остаток. Норматив, оплата и обещанная дата сохранятся.</p>
          <Problem>{mutation.error}</Problem>
          <DialogFooter className="sm:flex-wrap max-lg:[&_button]:min-h-11">
            <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>open(false)}>Отмена</Button>
            <Button type="submit" disabled={mutation.pending}>Сохранить оценку</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>}
    {history?.length>0&&<details className="text-sm">
      <HistorySummary count={history.length}>Оценки времени</HistorySummary>
      <ul className="divide-y">{history.map(entry=><li className="py-2" key={entry.revision}><EstimateDetails entry={entry}/></li>)}</ul>
    </details>}
  </div>
}
