import { useState } from 'react'
import { Ban, Check, ChevronDown, Circle, CircleCheck, CircleDot, ClipboardCheck,
  ClipboardList, Clock3, FileSearch, Minus, PencilRuler, Truck, Wrench } from 'lucide-react'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useQuery } from './api'
import { orderStage, orderTimeline } from './order-stage'
import { Result, date, statusLabels } from './ui'

const registerIcons={
  new:ClipboardList, waiting:Clock3, accepted:ClipboardCheck, modeling:PencilRuler,
  production:Wrench, quality:FileSearch, ready:CircleCheck, transferred:Truck,
  delivered:CircleCheck, closed:CircleCheck, canceled:Ban,
}
const registerTones={waiting:'wait',ready:'ready',delivered:'done',closed:'done',canceled:'cancel'}
const green='border-emerald-500/65 bg-emerald-50 text-emerald-800 hover:bg-emerald-100'
const colors={
  active:'border-primary/45 bg-accent text-primary hover:bg-primary/15',
  wait:'border-amber-600/60 bg-amber-100 text-amber-900 hover:bg-amber-200',
  cancel:'border-red-500/60 bg-red-50 text-red-800 hover:bg-red-100',
  ready:green, done:green,
}

function Timeline({row,office}) {
  const request=useQuery('order',{id:row.id,timeline:1})
  return <Result state={request}>{data=>{
    const current=data.status===row.status?orderStage(row,office):null
    const alsoMissingScan=office&&current?.text==='Нужен план'&&row.scan_state==='missing'
    return <ol className="space-y-0.5">
      {orderTimeline(data).map(({status,state,created_at},i)=>{
        const now=state==='current'
        const terminal=status==='canceled'
        const Icon=terminal?Ban:now?CircleDot:state==='past'?Check:state==='skipped'?Minus:Circle
        const caption=created_at?date(created_at,true):state==='skipped'?'Без отметки':
          state==='future'&&['waiting','modeling'].includes(status)?'При необходимости':''
        return <li key={i} aria-current={now?'step':undefined}
          className={'flex items-start gap-2 rounded-lg px-2.5 py-2 text-sm '+(now?
            (terminal?'bg-red-50 text-red-800':'bg-accent text-primary'):state==='past'?'':'text-muted-foreground')}>
          <Icon aria-hidden="true" className={'mt-0.5 size-4 shrink-0 '+(state==='past'?'text-emerald-700':'')}/>
          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
              <span className={now?'font-semibold':''}>{statusLabels[status]}</span>
              {caption&&<span className="text-xs tabular-nums">{caption}</span>}
            </div>
            {now&&current&&current.text!==statusLabels[status]&&<p className="mt-0.5 text-foreground">
              <span>{current.text}</span>{alsoMissingScan&&<> · <span>Ждём скан</span></>}
            </p>}
          </div>
        </li>
      })}
    </ol>
  }}</Result>
}

export function OrderProgress({row,office,label=statusLabels[row.status],
  tone=registerTones[row.status]??'active',icon:Icon=registerIcons[row.status]??CircleDot}) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild>
      <button type="button" data-order-progress="" title="Посмотреть этапы наряда"
        className={'inline-flex max-w-full cursor-pointer items-center gap-1.5 rounded-full border py-1.5 pl-3 pr-2 text-sm font-semibold leading-5 align-middle motion-safe:transition-colors outline-offset-2 focus-visible:outline-2 focus-visible:outline-ring '+colors[tone]}>
        <Icon aria-hidden="true" className="size-4 shrink-0"/>
        <span className="min-w-0 whitespace-normal text-balance">{label}</span>
        <ChevronDown aria-hidden="true" className="size-3.5 shrink-0"/>
      </button>
    </DialogTrigger>
    {open&&<DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-md">
      <DialogHeader>
        <DialogTitle>Этапы наряда № {row.number}</DialogTitle>
        <DialogDescription>Создан {date(row.created_at,true)}</DialogDescription>
      </DialogHeader>
      <Timeline row={row} office={office}/>
    </DialogContent>}
  </Dialog>
}
