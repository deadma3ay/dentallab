import { useState } from 'react'
import { ArrowRight, Clock3, Users } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet'
import { useQuery } from './api'
import { clearedFilters, workerLabel } from './assignment-filter'
import { foldName as fold, workerMatch } from './worker-search'
import { Empty, Result, SearchBox, date } from './ui'

const pools={free:'Без исполнителя',scan:'По бирке'}
const states=[['started','В работе'],['paused','На паузе'],['assigned','Назначено']]
const nameOf=row=>pools[row.pool]||row.name
const minutes=n=>[n>=60&&Math.floor(n/60)+' ч',n%60>0&&n%60+' мин'].filter(Boolean).join(' ')

// Mount the request once per text search. Numbers and FDI codes stay local.
export function WorkerSuggestions({value,select}) {
  const term=fold(value.trim())
  if (!/^\p{L}[\p{L} .'-]*\p{L}[\p{L}\d .'-]*$/u.test(term)) return null
  return <WorkerMatches term={term} select={select}/>
}

function WorkerMatches({term,select}) {
  const {data}=useQuery('orders',{worker_options:'1'},30000)
  const match=workerMatch(term)
  const matches=data?.filter(row=>match(row.name))
  if (!matches?.length) return null
  const rank=row=>fold(row.name)===term?0:fold(row.name).startsWith(term)?1:2
  return <div role="group" aria-label="Исполнители с открытыми нарядами" className="flex flex-wrap items-center gap-2 px-5 pb-3 text-sm [.toolbar+&]:pt-3">
    <span className="text-muted-foreground">Наряды с незавершёнными заданиями</span>
    {matches.sort((a,b)=>rank(a)-rank(b)).slice(0,4).map(row=>
      <Button key={row.worker} type="button" size="sm" variant="secondary"
        className="h-auto min-h-9 min-w-0 max-w-full whitespace-normal py-2 text-left max-lg:min-h-11"
        onClick={()=>select({...clearedFilters,worker:row.worker})}>
        <span className="[overflow-wrap:anywhere]">{workerLabel(row,data)} · {row.orders}</span><ArrowRight/>
      </Button>)}
  </div>
}

function JobLink({id,orderLink,onOpen,children}) {
  if (!id) return children
  return <a className="table-link inline-flex min-h-7 items-center gap-1 rounded-sm underline-offset-4 hover:underline max-lg:min-h-10"
    href={orderLink(id)} onClick={onOpen}>{children}<ArrowRight className="size-3.5 shrink-0" aria-hidden="true"/></a>
}

function LoadRow({row,duplicate,select,orderLink,onOpen}) {
  const title=nameOf(row)+(duplicate?' · '+row.worker.slice(0,4):'')
  const open=(assignment='')=>select({worker:row.worker||'',assignment:row.pool||assignment,scan_state:''})
  return <li className="min-w-0 space-y-2.5 px-4 py-4 [overflow-wrap:anywhere]">
    {row.tasks===0?<div>
      <p className="font-semibold">{title}</p>
      <p className="mt-1 text-sm text-muted-foreground">Нет открытых заданий</p>
    </div>:<>
      <button type="button" className="group flex w-full items-center justify-between gap-3 rounded-sm text-left focus-visible:outline-ring"
        aria-label={'Открыть наряды · '+title} onClick={()=>open()}>
        <span className="min-w-0">
          <span className="block font-semibold text-primary group-hover:underline">{title}</span>
          {!row.pool&&!row.technician&&<span className="block text-xs text-muted-foreground">Вне списка техников</span>}
          <span className="mt-1 block text-sm">Нарядов {row.orders} · Заданий {row.tasks}</span>
        </span>
        <ArrowRight className="size-4 shrink-0 text-primary"/>
      </button>
      {row.current_step&&<p className="text-sm font-medium">
        <JobLink id={row.current_id} orderLink={orderLink} onOpen={onOpen}>Сейчас · {row.current_step}</JobLink>
        {row.started>1&&' и ещё '+(row.started-1)}</p>}
      {!row.pool&&<div className="flex flex-wrap gap-2">
        {states.map(([key,label])=>row[key]>0&&<Button key={key} type="button" variant="secondary" size="sm"
          className="min-h-8 max-sm:min-h-10" aria-label={title+' · '+label+' · '+row[key]} onClick={()=>open(key)}>
          {label} · {row[key]}
        </Button>)}
      </div>}
      <div className="space-y-1 text-sm text-muted-foreground">
        {row.due&&<p className={row.overdue?'font-medium text-amber-900':''}>
          {row.overdue?'Срок прошёл':'Ближайший срок'} · {date(row.due)} · <JobLink id={row.nearest_id}
            orderLink={orderLink} onOpen={onOpen}>№ {row.nearest}</JobLink>
        </p>}
        {row.remaining>0&&<p className="flex items-center gap-1.5"><Clock3 className="size-3.5"/>Осталось по плану · {minutes(row.remaining)}</p>}
        {row.unknown>0&&<p>Заданий без оценки остатка · {row.unknown}</p>}
      </div>
    </>}
  </li>
}

export function TeamLoad({select,orderLink=id=>'#/orders/'+id,onOpen}) {
  const data=useQuery('orders',{workload:'1'},30000)
  const [query,search]=useState('')
  return <Result state={data}>{rows=>{
    if (!rows.length) return <Empty title="Пока нет техников и открытых заданий"/>
    const seen=new Set(),duplicates=new Set()
    for (const row of rows) if (row.worker) {
      if (seen.has(row.name)) duplicates.add(row.name)
      seen.add(row.name)
    }
    const match=workerMatch(query)
    const matches=query.trim()?rows.filter(row=>match(nameOf(row))):rows
    return <div className="flex min-h-0 flex-col text-sm">
      <div className="space-y-3 border-b px-4 pb-4">
        <p className="text-muted-foreground">Нажмите на номер, чтобы открыть наряд, или на имя, чтобы увидеть все задания. Время включает задания в ожидании.</p>
        <SearchBox label="Найти исполнителя" placeholder="Найти исполнителя" value={query} onChange={event=>search(event.target.value)}/>
      </div>
      {matches.length?<ul aria-label="Загрузка по исполнителям" className="min-h-0 divide-y overflow-y-auto overscroll-contain bg-white">
        {matches.map(row=><LoadRow key={row.worker||row.pool} row={row} duplicate={!!row.worker&&duplicates.has(row.name)}
          select={select} orderLink={orderLink} onOpen={onOpen}/>)}
      </ul>:<p className="p-4" role="status">Исполнитель не найден</p>}
    </div>
  }}</Result>
}

export function TeamLoadButton({onSelect,orderLink}) {
  const [open,show]=useState(false)
  return <Sheet open={open} onOpenChange={show}>
    <SheetTrigger asChild><Button type="button" variant="outline"><Users/>Исполнители</Button></SheetTrigger>
    <SheetContent side="right" className="w-full gap-0 overflow-y-auto sm:max-w-md">
      <SheetHeader className="pr-10">
        <SheetTitle>Загрузка техников</SheetTitle>
        <SheetDescription>Открытые задания всей лаборатории</SheetDescription>
      </SheetHeader>
      {open&&<TeamLoad orderLink={orderLink} onOpen={()=>show(false)} select={value=>{show(false);onSelect(value)}}/>}
    </SheetContent>
  </Sheet>
}
