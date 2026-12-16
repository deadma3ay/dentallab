import { RegisterTools } from './register-tools'
import { useState } from 'react'
import { ArrowRight } from 'lucide-react'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Button } from '@/components/ui/button'
import { useRegisterQuery, useQuery } from './api'
import { clearedFilters, workerLabel } from './assignment-filter'
import { foldName as fold, workerMatch } from './worker-search'
import { Empty, Result, date } from './ui'

const pools={free:'Без исполнителя',scan:'По бирке'}
const counts=[['orders','Нарядов'],['tasks','Заданий'],['assigned','Назначено'],['started','В работе'],['paused','На паузе']]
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
  function openTasks() {
    if (select) return select(row)
    const params=new URLSearchParams({sort:'due'})
    if (row.worker) params.set('worker',row.worker)
    if (row.pool) params.set('assignment',row.pool)
    window.location.hash='#/orders?'+params
  }
  return <TableRow>
    <TableCell data-label="Техник">
      {row.tasks>0?<button type="button" data-row-link="" className="table-link text-left font-semibold hover:underline"
        aria-label={(select?'Показать задания · ':'Открыть наряды · ')+title} aria-pressed={select?active:undefined}
        onClick={openTasks}>{title}</button>:<span className="font-semibold">{title}</span>}
      {!row.tasks?<small className="block text-muted-foreground">Нет открытых заданий</small>:
        !row.pool&&!row.technician&&<small className="block text-muted-foreground">Вне списка техников</small>}
    </TableCell>
    {counts.map(([key,label])=><TableCell key={key} data-label={label}>
      {row.pool&&key!=='orders'&&key!=='tasks'?'—':row[key]||0}
    </TableCell>)}
    <TableCell data-label="Осталось по плану">
      {row.remaining>0?<span className="whitespace-nowrap font-medium">{minutes(row.remaining)}</span>:!row.unknown&&'—'}
      {row.unknown>0&&<small className="block text-muted-foreground">Без оценки · {row.unknown}</small>}
    </TableCell>
    <TableCell data-label="Сейчас">{row.current_step?<><JobLink id={row.current_id}>{row.current_step}</JobLink>
      {row.started>1&&' и ещё '+(row.started-1)}</>:'—'}</TableCell>
    <TableCell data-label="Ближайший срок">{row.due?<div className="flex flex-wrap items-center gap-x-2">
      <span className={row.overdue?'font-medium text-destructive':''}>{row.overdue&&<span className="sr-only">Срок прошёл · </span>}{date(row.due)}</span>
      <JobLink id={row.nearest_id}>№ {row.nearest}</JobLink></div>:'—'}</TableCell>
  </TableRow>
}

export function TeamLoad({data,selected,select,children}) {
  const [query,search]=useState('')
  const [filters,setFilters]=useState({work:'all',deadline:'all'})
  return <section aria-label="Загрузка техников" className="panel min-w-0">
    <RegisterTools label="Найти исполнителя" query={query} onSearch={search}
      values={filters} onApply={setFilters} groups={[
        {key:'work',label:'Загрузка',options:[['all','Все'],['busy','Есть задания'],['idle','Без заданий'],
          ['assigned','Назначено'],['started','В работе'],['paused','На паузе'],['unknown','Без оценки']]},
        {key:'deadline',label:'Ближайший срок',options:[['all','Все'],['overdue','Просрочен'],['planned','В срок']]},
      ]}>
      <span data-production-columns="" className="empty:hidden"/>
      {children}
    </RegisterTools>
    <Result state={data}>{rows=>{
      if (!rows.length) return <Empty title="Пока нет техников и открытых заданий"/>
      const names=workloadNames(rows)
      const match=workerMatch(query)
      const {work,deadline}=filters
      const matches=rows.filter(row=>(!query.trim()||match(names.get(row.worker)||nameOf(row)))&&
        (work==='all'||(work==='busy'?row.tasks>0:work==='idle'?!Number(row.tasks):row[work]>0))&&
        (deadline==='all'||row.due&&(deadline==='overdue'?row.overdue:!row.overdue)))
      return matches.length?<Table className="supply-lines team-workload" aria-label="Загрузка техников">
        <TableHeader><TableRow>
          <TableHead>Техник</TableHead>
          {counts.map(([key,label])=><TableHead key={key} className="text-right">{label}</TableHead>)}
          <TableHead>Осталось по плану</TableHead><TableHead>Сейчас</TableHead><TableHead>Ближайший срок</TableHead>
        </TableRow></TableHeader>
        <TableBody>{matches.map(row=><LoadRow key={row.worker||row.pool} row={row} title={names.get(row.worker)||nameOf(row)}
          active={selected===(row.worker||row.pool)} select={select}/>)}</TableBody>
      </Table>:<p className="p-5 text-sm" role="status">Исполнитель не найден</p>
    }}</Result>
  </section>
}

export function TeamOverview({children}) {
  const data=useRegisterQuery('orders',{workload:'1'},30000)
  return <TeamLoad data={data}>{children}</TeamLoad>
}
