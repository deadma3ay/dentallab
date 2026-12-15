import { zonedFormatter } from './lab-time'
import { useEffect, useState } from 'react'
import { Cpu, History } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Problem } from './ui'

const seconds=value=>[Math.floor(value/3600),Math.floor(value/60)%60,value%60].map(n=>String(n).padStart(2,'0')).join(':')
const local=zonedFormatter('ru-RU',{dateStyle:'short',timeStyle:'medium'})
const moment=value=>local.format(new Date(value))
const starts={start:'Начало задания',resume:'Возобновление',shift:'Передача смены',manual:'Повторное занятие'}
const ends={finish:'Завершение',release:'Освобождено вручную',pause:'Пауза задания',cancel:'Заказ отменён'}

function StationTime({station}) {
  const [total,setTotal]=useState(station.seconds)
  useEffect(()=>{
    const at=performance.now()
    setTotal(station.seconds)
    if (!station.held) return
    const id=setInterval(()=>setTotal(station.seconds+Math.floor((performance.now()-at)/1000)),1000)
    return ()=>clearInterval(id)
  },[station.seconds,station.held,station.version])
  return <span className="proportional-nums" aria-label="Занятость оборудования">{seconds(total)}</span>
}

function StationHistory({task,station}) {
  return <Dialog>
    <DialogTrigger asChild>
      <Button type="button" className="min-h-11 lg:min-h-8" size="sm" variant="ghost">
        <History/>История оборудования
      </Button>
    </DialogTrigger>
    <DialogContent className="max-h-[92dvh] overflow-y-auto p-4 sm:max-w-lg sm:p-5 [&>[data-slot=dialog-close]]:right-1 [&>[data-slot=dialog-close]]:top-1 [&>[data-slot=dialog-close]]:size-11">
      <DialogHeader className="pr-7 text-left">
        <DialogTitle className="[overflow-wrap:anywhere]">{station.name}</DialogTitle>
        <DialogDescription>№ {task.number} · {[task.name,task.item_teeth].filter(Boolean).join(' · ')}</DialogDescription>
      </DialogHeader>
      <div className="flex items-center justify-between gap-2 rounded-lg bg-muted p-3 text-sm">
        <span>Занятость оборудования</span>
        <strong><StationTime station={station}/></strong>
      </div>
      <ul className="divide-y text-sm [overflow-wrap:anywhere]">
        {station.history.map((row,i)=><li className="space-y-1 py-3" key={row.started_at}>
          <div className="flex items-center justify-between gap-2 font-semibold">
            <span>Интервал {station.history.length-i}</span>
            <span>{row.ended_at?ends[row.end_kind]:'Занято'}</span>
          </div>
          <p>{moment(row.started_at)} · {row.starter}</p>
          <p className="text-muted-foreground">{starts[row.start_kind]}</p>
          {row.ended_at&&<p>До {moment(row.ended_at)} · {row.closer}</p>}
        </li>)}
      </ul>
      <p className="text-sm text-muted-foreground">Пока станок занят заданием, время учитывается и на паузе. Периоды после освобождения в расчёт не входят.</p>
    </DialogContent>
  </Dialog>
}

export function StationControl({task,csrf,refresh}) {
  const mutation=useMutation(csrf)
  const station=task.equipment
  if (!station) return null
  const closed=!!task.finished_at||!!task.item_canceled_at||task.order_status==='canceled'
  const take=!station.held
  const status=closed?'Занятость':station.held?'В работе':station.busy?'Занято другим заданием':
    !task.started_at?'Свободно':station.retry?'Свободно для возобновления':'Освобождено'
  const change=()=>mutation.send('production-equipment',{
    id:task.id,order_id:task.order_id,equipment_version:station.version,shift_id:task.shift_id,decision:take?'take':'release',
  },refresh)
  return <div className="my-2 max-w-sm space-y-1 whitespace-normal text-sm [overflow-wrap:anywhere]" aria-label="Оборудование задания">
    <div className="flex items-center gap-2 font-medium"><Cpu className="size-4 shrink-0 text-muted-foreground"/>{station.name}</div>
    <p className={!closed&&station.busy?'text-amber-900':'text-muted-foreground'}>
      {status}{task.started_at&&<> · <StationTime station={station}/></>}
    </p>
    {station.held&&(task.task_paused_at||task.order_paused)&&<p>На паузе станок остаётся занят.</p>}
    {station.retry&&!closed&&<p>При продолжении станок потребуется снова.</p>}
    <div className="flex flex-wrap gap-1">
      {!closed&&task.started_at&&(!take||(!task.task_paused_at&&!task.order_paused&&!task.no_admission))&&
        <Button type="button" size="sm" variant="outline" className="min-h-11 lg:min-h-8"
          disabled={mutation.pending||(take&&station.busy)} onClick={change}>
          {take?'Занять станок':'Освободить станок'}
        </Button>}
      {station.history.length>0&&<StationHistory task={task} station={station}/>}
    </div>
    <Problem>{mutation.error}</Problem>
  </div>
}
