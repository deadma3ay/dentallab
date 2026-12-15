import { useState } from 'react'
import { ArrowRight, CalendarClock, Clock3, Users } from 'lucide-react'
import { Button } from '@/components/ui/button'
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

function JobLink({id,children}) {
  if (!id) return children
  return <a className="table-link inline-flex min-h-7 min-w-0 items-center gap-1 rounded-sm underline-offset-4 hover:underline"
    href={'#/orders/'+id+'?from='+encodeURIComponent('#/production')}>{children}<ArrowRight className="size-3.5 shrink-0" aria-hidden="true"/></a>
}

export function workloadNames(rows=[]) {
  const seen=new Set(),duplicates=new Set()
  for (const row of rows) if (row.worker) {
    if (seen.has(row.name)) duplicates.add(row.name)
    seen.add(row.name)
  }
  return new Map(rows.filter(r=>r.worker).map(r=>[r.worker,r.name+(duplicates.has(r.name)?' · '+r.worker.slice(0,4):'')]))
}

function LoadRow({row,title,select,active}) {
  const counts=states.filter(([key])=>row[key]>0).map(([key,label])=>label+' · '+row[key])
  return <li className={'min-w-0 rounded-xl border bg-card px-4 py-3 [overflow-wrap:anywhere] '+(active?'border-primary ring-1 ring-primary':'')}>
    <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
      {row.tasks>0?<button type="button" className="min-w-0 rounded-sm text-left font-semibold text-primary hover:underline focus-visible:outline-ring"
        aria-label={(select?'Показать задания · ':'Открыть наряды · ')+title} aria-pressed={select?active:undefined}
        onClick={()=>{
          if (select) return select(row)
          const params=new URLSearchParams({sort:'due'})
          if (row.worker) params.set('worker',row.worker)
          if (row.pool) params.set('assignment',row.pool)
          window.location.hash='#/orders?'+params
        }}>{title}</button>:<span className="font-semibold">{title}</span>}
      {row.remaining>0&&<span className="inline-flex items-center gap-1.5 whitespace-nowrap text-sm font-medium" title="Осталось по плану, включая ожидание">
        <Clock3 className="size-4 text-muted-foreground" aria-hidden="true"/><span className="sr-only">Осталось по плану </span>{minutes(row.remaining)}</span>}
    </div>
    {!row.tasks?<p className="mt-1 text-muted-foreground">Нет открытых заданий</p>:<>
      <p className="mt-1">Нарядов {row.orders} · Заданий {row.tasks}</p>
      {!row.pool&&!row.technician&&<p className="text-muted-foreground">Вне списка техников</p>}
      {!row.pool&&counts.length>0&&<p className="mt-1 flex flex-wrap gap-x-3 text-muted-foreground">{counts.map(text=><span key={text}>{text}</span>)}</p>}
      {row.current_step&&<div className="mt-1">Сейчас · <JobLink id={row.current_id}>{row.current_step}</JobLink>
        {row.started>1&&' и ещё '+(row.started-1)}</div>}
      {row.due&&<div className={'mt-1 flex flex-wrap items-center gap-x-1.5 '+(row.overdue?'font-medium text-destructive':'text-muted-foreground')}>
        <CalendarClock className="size-4" aria-hidden="true"/>{row.overdue?'Срок прошёл':'Ближайший срок'} · {date(row.due)}
        <JobLink id={row.nearest_id}>№ {row.nearest}</JobLink></div>}
      {row.unknown>0&&<p className="mt-1 text-muted-foreground">Заданий без оценки остатка · {row.unknown}</p>}
    </>}
  </li>
}

export function TeamLoad({data,selected,select}) {
  const [query,search]=useState('')
  return <section aria-label="Загрузка техников" className="mb-4 min-w-0">
    <Result state={data}>{rows=>{
      if (!rows.length) return null
      const names=workloadNames(rows)
      const match=workerMatch(query)
      const matches=query.trim()?rows.filter(row=>match(nameOf(row))):rows
      return <>
        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h2 className="flex items-center gap-2 font-semibold"><Users className="size-4" aria-hidden="true"/>Загрузка техников</h2>
          {(!select||rows.length>4||query)&&<div className="flex w-full sm:max-w-xs"><SearchBox label="Найти исполнителя" placeholder="Найти исполнителя" value={query} onChange={event=>search(event.target.value)}/></div>}
        </div>
        {matches.length?<ul className="grid max-h-80 grid-cols-[repeat(auto-fit,minmax(min(100%,18rem),1fr))] gap-3 overflow-y-auto p-px text-sm">
          {matches.map(row=><LoadRow key={row.worker||row.pool} row={row} title={names.get(row.worker)||nameOf(row)}
            active={selected===(row.worker||row.pool)} select={select}/>)}
        </ul>:<p className="py-2 text-sm" role="status">Исполнитель не найден</p>}
      </>
    }}</Result>
  </section>
}

export function TeamOverview() {
  const data=useQuery('orders',{workload:'1'},30000)
  return data.data?.length===0?<Empty title="Пока нет техников и открытых заданий"/>:<TeamLoad data={data}/>
}
