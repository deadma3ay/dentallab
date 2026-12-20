import { labTimeZone } from './lab-time'
import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { Field, Problem, Result, fields } from './ui'
import { RoutingReconciliation, RouteUsage } from './routing-reconciliation'
import { LoadSummary, StopLoad } from './route-load'
import { RoutingDay } from './route-day'

const reasons={
  depot_missing:'Укажите координаты лаборатории.',
  no_active_shift:'Нет курьера с заданной сменой.',
  no_pending_visits:'Нет новых или запланированных заявок.',
  shift_missing:'Не задана смена',
  coordinates_missing:'Нужны координаты точки',
  branch_check:'Сверьте изменения филиала в заявке',
  courier_unavailable:'Назначенный курьер недоступен',
  stop_coordinates_disagree:'Координаты заявок совмещённого визита различаются',
  outside_shift:'Окно и время обслуживания не помещаются в смену',
  combined_hold:'Нужно уточнить другую заявку этого визита',
  capacity:'Курьеру не хватит мест для заявки',
}

const calculationLabels={
  queued:'Данные рейса изменились. Пересчитайте маршрут в Dental.',
  running:'Расчёт выполняется.',
  ready:'Предложение готово.',
  published:'Предложение опубликовано.',
  failed:'Расчёт завершился ошибкой. Можно запросить его повторно.',
  interrupted:'Расчёт прерван. Можно запросить его повторно.',
  provider_waiting:'Задача принята сервисом. Для получения результата нужен разрешённый запрос статуса.',
  submission_unknown:'Сервис не подтвердил приём. Проверьте отправку перед повторным запуском.',
  stale:'Данные изменились. Запросите новый расчёт.',
  needs_input:'Перерасчёт ожидает уточнения данных.',
}

const replanLabels={
  morning:'подготовка к открытию лаборатории',
  new:'новый визит', canceled:'отмена визита', rescheduled:'перенос визита', on_way:'выезд',
  arrived:'прибытие', picked_up:'забор', completed:'завершение визита', failed:'проблема на точке',
  routing_delay:'задержка', shift_changed:'изменение смены', urgent:'срочная заявка',
  visit_changed:'изменение данных визита', scheduled:'назначение курьера',
}

const exclusionReasons={
  time_window:'Не помещается в окно визита',
  vehicle:'Нет подходящего курьера',
  capacity:'Превышена вместимость',
  unassigned:'Расчёт не разместил точку',
}

const visitKinds={pickup:'Забор',delivery:'Доставка',return:'Возврат'}

export function routeEta(seconds) {
  return [Math.floor(seconds/3600),Math.floor(seconds/60)%60].map(value=>String(value).padStart(2,'0')).join(':')
}

function travelTime(seconds) {
  if (seconds==null) return '—'
  const minutes=Math.round(seconds/60)
  const hours=Math.floor(minutes/60)
  return hours?hours+' ч '+minutes%60+' мин':minutes+' мин'
}

function windowCount(plan) {
  if (plan.stops===0) return '0'
  if (plan.covered_windows===0) return '—'
  if (plan.covered_windows===plan.stops) return String(plan.window_violations)
  return plan.window_violations+' · проверено '+plan.covered_windows+' из '+plan.stops
}

function RouteComparison({ rows }) {
  if (!rows.length) return null
  return <section className="space-y-2" aria-label="Сравнение маршрутов">
    <h4 className="text-sm font-medium">Сравнение маршрутов</h4>
    <div className="space-y-3 lg:hidden">
      {rows.map(row=><div key={row.courier_id} className="rounded-lg border p-3 text-sm">
        <strong className="break-words">{row.courier}</strong>
        <div className="mt-2 grid grid-cols-2 gap-3">
          {['published','proposed'].map(kind=>{
            const plan=row[kind]
            return <div key={kind} className="space-y-2 text-xs">
              <span className="block font-medium">{kind==='proposed'?'Предложение':'Сейчас'+(plan?' · № '+plan.revision:'')}</span>
              {plan?<dl className="space-y-2 proportional-nums">
                <div><dt className="text-muted-foreground">Остановки</dt><dd>{plan.stops}</dd></div>
                <div><dt className="text-muted-foreground">В пути</dt><dd>{travelTime(plan.travel_seconds)}</dd></div>
                <div><dt className="text-muted-foreground">Нарушения окон</dt><dd>{windowCount(plan)}</dd></div>
              </dl>:<p className="text-muted-foreground">Маршрут не опубликован</p>}
            </div>
          })}
        </div>
      </div>)}
    </div>
    <div className="hidden lg:block"><Table aria-label="Заявки для маршрута">
      <TableHeader><TableRow>
        <TableHead>Курьер</TableHead>
        <TableHead>План</TableHead>
        <TableHead className="text-right">Остановки</TableHead>
        <TableHead className="text-right">Время в пути</TableHead>
        <TableHead className="text-right">Нарушения окон</TableHead>
      </TableRow></TableHeader>
      <TableBody>{rows.flatMap(row=>[
        ['published',row.published?'Опубликован · версия '+row.published.revision:'Без опубликованного маршрута'],
        ['proposed','Предложен'],
      ].map(([kind,label])=>{
        const plan=row[kind]
        return <TableRow key={row.courier_id+kind}>
          <TableCell>{row.courier}</TableCell><TableCell>{label}</TableCell>
          <TableCell className="text-right proportional-nums">{plan?.stops??'—'}</TableCell>
          <TableCell className="text-right proportional-nums">{travelTime(plan?.travel_seconds)}</TableCell>
          <TableCell className="text-right proportional-nums">{plan?windowCount(plan):'—'}</TableCell>
        </TableRow>
      }))}</TableBody>
    </Table></div>
    <p className="text-xs text-muted-foreground">Оставшиеся остановки. Для опубликованной версии показан сохранённый прогноз, если он доступен.</p>
  </section>
}

function excludedBecause(stop) {
  if (stop.reason==='input') return stop.issues.map(code=>reasons[code]).join(' · ')
  return exclusionReasons[stop.reason]||exclusionReasons.unassigned
}

function PartialRoute({scope,count,disabled,onConfirm}) {
  return <section className="space-y-3 rounded-lg border p-3 text-sm" aria-label="Частичный расчёт">
    <h4 className="font-semibold">Готовы к расчёту {scope.included.length} из {count}</h4>
    <p className="text-muted-foreground">Останутся в очереди до уточнения</p>
    <ul className="divide-y">
      {scope.excluded.map(stop=><li key={stop.visit_ids[0]} className="break-words py-2">
        <CalculationVisit stop={stop}/>
        <p className="mt-1 text-muted-foreground">{excludedBecause(stop)}</p>
      </li>)}
    </ul>
    <Dialog>
      <DialogTrigger asChild><Button type="button" className="h-auto whitespace-normal" size="sm" disabled={disabled}>
        Рассчитать проверенные заявки
      </Button></DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Рассчитать часть маршрута?</DialogTitle>
          <DialogDescription>В расчёт войдут {scope.included.length} из {count} заявок.
            Вне расчёта останется {scope.excluded.length}. Порядок в приложении курьера сохранится до публикации.</DialogDescription>
        </DialogHeader>
        <DialogFooter className="gap-2">
          <DialogClose asChild><Button type="button" variant="outline">Отмена</Button></DialogClose>
          <DialogClose asChild><Button type="button" disabled={disabled} onClick={onConfirm}>Рассчитать маршрут</Button></DialogClose>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </section>
}

function RouteCalculation({ day,courier,csrf,inputs,onPublished,showDay,refreshInputs }) {
  const params={date:day,...(courier&&{courier})}
  const state=useQuery('routing-calculation',params,15000)
  const mutation=useMutation(csrf)
  const publish=useMutation(csrf)
  const [confirm,setConfirm]=useState(false)
  const {partial,ready,fingerprint}=inputs
  const outdated=state.data?.fingerprint&&state.data.fingerprint!==fingerprint
  const busy=state.data?.calculation?.state==='running'
  const disabled=mutation.pending||busy||!!outdated
  function calculate() {
    mutation.send('routing-optimize',{...params,fingerprint,...(partial?{partial:true}:{})},state.refresh)
  }
  return <section className="space-y-3 rounded-lg border p-4" aria-label="Предложение маршрута">
    <h3 className="text-sm font-semibold">Предложение маршрута</h3>
    <Problem>{mutation.error}</Problem>
    {outdated&&<div className="flex flex-wrap items-center gap-2"><Problem>Заявки или смены изменились.</Problem>
      <Button type="button" size="sm" variant="outline" onClick={refreshInputs}>Обновить данные</Button></div>}
    {state.data?.review_required&&<Problem>Владельцу нужно сверить отправку в сервис. Доступно ручное планирование.</Problem>}
    <Result state={state}>{({calculation,day_replan,submissions})=><>
      {day_replan&&<div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
        Есть перерасчёт на весь день. <Button type="button" size="sm" variant="outline" onClick={showDay}>Открыть перерасчёт дня</Button>
      </div>}
      <RoutingReconciliation submissions={submissions} csrf={csrf} refresh={state.refresh}/>
      {calculation&&!submissions?.pending.some(item=>item.id===calculation.id)&&<>
        <p className="text-sm text-muted-foreground" role="status">{calculationLabels[calculation.state]}</p>
        <RouteUsage usage={calculation.usage}/>
        {calculation.state==='provider_waiting'&&calculation.usage?.limit&&calculation.usage.requests>=calculation.usage.limit&&
          <Problem>Лимит запросов исчерпан. Действующий маршрут сохранён, доступно ручное планирование.</Problem>}
      </>}
      {!!calculation?.held_count&&calculation.state!=='stale'&&<p className="text-sm">
        Частичный расчёт · вне расчёта {calculation.held_count}
      </p>}
      {partial&&!outdated&&!busy&&<PartialRoute scope={partial} count={inputs.pending.length}
        disabled={disabled} onConfirm={calculate}/>}
      {partial&&!outdated&&busy&&!calculation?.result&&<ul className="divide-y text-sm">
        {partial.excluded.map(stop=><li key={stop.visit_ids[0]} className="break-words py-2">
          <CalculationVisit stop={stop}/> · {excludedBecause(stop)}
        </li>)}
      </ul>}
      {calculation?.replan_reasons?.length>0&&<p className="text-sm text-muted-foreground">
        {'Причины перерасчёта — '+calculation.replan_reasons.map(reason=>replanLabels[reason]??reason).join(', ')+'.'}
      </p>}
      {calculation?.result&&<>
        {calculation.result.local&&<p className="text-sm">{calculation.result.pace.samples>=3?
          'Оценка по недавним поездкам ваших курьеров.':'Примерное время по расстоянию. Недостаточно поездок для оценки загруженности дорог.'}</p>}
        <p className="text-sm text-muted-foreground">Время местное. Курьер увидит только опубликованный маршрут.</p>
        <RouteComparison rows={calculation.result.comparison??[]} />
        {calculation.result.routes.map(route=><div key={route.courier_id}>
          <h4 className="text-sm font-medium">{route.courier}</h4>
          <LoadSummary profile={route.load}/>
          <ol className="list-decimal space-y-1 pl-6 text-sm">
            {route.stops.map(stop=><li key={stop.visit_ids[0]}>
              <span className="mr-2 proportional-nums">Прибытие {routeEta(stop.arrival_seconds)}</span>
              <CalculationVisit stop={stop} />
              <StopLoad row={route.load?.stops.find(row=>row.id===stop.visit_ids[0])} capacity={route.load?.capacity}/>
              {stop.service_start_seconds!=null&&<p className="text-muted-foreground proportional-nums">
                Обслуживание {routeEta(stop.service_start_seconds)}–{routeEta(stop.service_start_seconds+
                  60*stop.visits.reduce((sum,v)=>sum+v.service_minutes,0))}
              </p>}
            </li>)}
          </ol>
        </div>)}
        {calculation.result.excluded.length>0&&<div>
          <h4 className="text-sm font-medium">Точки вне предложения</h4>
          <ul className="space-y-1 text-sm">
            {calculation.result.excluded.map(stop=><li key={stop.visit_ids[0]}>
              <CalculationVisit stop={stop} /> · {excludedBecause(stop)}
            </li>)}
          </ul>
        </div>}
        {calculation.result.published_exclusions.length>0&&<Problem>
          Вне предложения есть уже опубликованные визиты. Уточните их в действующем маршруте и пересчитайте план.
        </Problem>}
        <Problem>{calculation.result.publication_issue}</Problem>
        {!outdated&&!calculation.result.publication_issue&&calculation.result.published_exclusions.length===0&&calculation.result.routes.some(route=>route.stops.length>0)&&
          <Dialog open={confirm} onOpenChange={open=>{if (!publish.pending) setConfirm(open)}}>
            <DialogTrigger asChild><Button type="button" size="sm">Опубликовать предложение</Button></DialogTrigger>
            <DialogContent>
              <DialogHeader>
                <DialogTitle>Опубликовать маршруты?</DialogTitle>
                <DialogDescription>Курьеры получат новые версии. Начатые и завершённые визиты сохранятся.
                  {calculation.result.excluded.length>0&&' Исключённые визиты останутся в очереди.'}</DialogDescription>
              </DialogHeader>
              <Problem>{publish.error}</Problem>
              <DialogFooter>
                <DialogClose asChild><Button variant="outline" type="button" disabled={publish.pending}>Отмена</Button></DialogClose>
                <Button type="button" disabled={publish.pending} onClick={()=>publish.send('routing-publish',{id:calculation.id},()=>{
                  setConfirm(false)
                  state.refresh()
                  onPublished?.()
                })}>Опубликовать</Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>}
      </>}
      <div className="flex flex-wrap gap-2">
        {!partial&&<Button type="button" size="sm" onClick={calculate}
          disabled={!ready||disabled}>
          Рассчитать маршрут
        </Button>}
        <Button type="button" variant="outline" size="sm" onClick={state.refresh}>Обновить статус</Button>
        <Button type="button" variant="outline" size="sm" onClick={refreshInputs}>Обновить данные</Button>
      </div>
    </>}</Result>
  </section>
}

function CalculationVisit({ stop }) {
  const combined=stop.visits.length>1
  return <>
    {combined&&<span className="font-medium">Совмещённый визит · </span>}
    <span>{stop.address}</span>
    <span className="ml-2 inline-flex flex-wrap gap-x-2">
      {stop.visits.map(visit=><a key={visit.id} className="table-link" href={'#/logistics/'+visit.id}>
        {visitKinds[visit.kind]}{visit.order_number?' · заказ № '+visit.order_number:''}
        {visit.window&&' · '+visit.window.map(t=>t.slice(0,5)).join('–')}
      </a>)}
    </span>
  </>
}

export function RouteCoordinates({ point, prefix='', label='', required=false }) {
  const qualifier=label?' · '+label:''
  return <div className="form-grid">
    <Field label={'Широта'+qualifier} name={prefix+'latitude'} inputMode="decimal" maxLength={16}
      required={required} defaultValue={point?.lat??''} />
    <Field label={'Долгота'+qualifier} name={prefix+'longitude'} inputMode="decimal" maxLength={16}
      required={required} defaultValue={point?.lon??''} />
  </div>
}

function DispatchQueue({ data,staff,onRefresh }) {
  const [issuesOnly,setIssuesOnly]=useState(false)
  const [query,setQuery]=useState('')
  const term=query.trim().toLocaleLowerCase('ru')
  const drivers=new Map(staff.map(driver=>[driver.id,driver.name]))
  const onShift=new Set(data.vehicles.map(vehicle=>vehicle.id))
  const pendingIds=new Set(data.pending.map(visit=>visit.id))
  const problems=new Map()
  for (const row of data.issues) if (row.visit_id) {
    if (!problems.has(row.visit_id)) problems.set(row.visit_id,[])
    problems.get(row.visit_id).push(reasons[row.code])
  }
  const visits=[...data.pending,...data.fixed].filter(visit=>data.labels?.[visit.id]).map(visit=>{
    const meta=data.labels[visit.id]
    const issues=problems.get(visit.id)??[]
    const pending=pendingIds.has(visit.id)
    if (pending&&visit.courier_id&&drivers.has(visit.courier_id)&&!onShift.has(visit.courier_id)) issues.push('Не задана смена')
    if (visit.status==='failed') issues.push('Визит не выполнен')
    if (visit.status==='on_way'&&meta.delay_until) issues.push('Задержка до '+new Date(meta.delay_until).toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit',timeZone:labTimeZone()}))
    if (pending&&!visit.courier_id) issues.push('Без курьера')
    return {...visit,issues,code:visit.id.slice(0,8).toUpperCase(),name:[meta.clinic,meta.branch].filter(Boolean).join(' · ')}
  }).sort((a,b)=>Number(!!b.issues.length)-Number(!!a.issues.length)||Number(b.urgent)-Number(a.urgent)||
    a.window[0].localeCompare(b.window[0]))
  const count=visits.filter(row=>row.issues.length).length
  const filtered=visits.filter(row=>(!issuesOnly||row.issues.length)&&(!term||
    [row.name,row.address,row.order_number,row.code,drivers.get(row.courier_id)].join(' ').toLocaleLowerCase('ru').includes(term)))
  const states={new:'Новая',scheduled:'Назначена',on_way:'В пути',picked_up:'Забрано',completed:'Выполнена'}
  return <section className="overflow-hidden rounded-lg border" aria-label="Заявки на рейс">
    <div className="flex flex-wrap items-center gap-2 p-3">
      <h3 className="mr-auto text-sm font-semibold">Заявки на рейс · {visits.length}</h3>
      <Input type="search" aria-label="Поиск заявок" placeholder="Клиника, адрес или код" value={query} onChange={event=>setQuery(event.target.value)}
        className="h-8 w-full sm:w-56"/>
      <Button size="sm" type="button" variant={issuesOnly?'default':'outline'} aria-pressed={issuesOnly}
        onClick={()=>setIssuesOnly(!issuesOnly)}>Требуют внимания · {count}</Button>
      <Button size="sm" type="button" variant="outline" onClick={onRefresh}>Обновить</Button>
    </div>
    {!filtered.length?<p className="px-3 pb-3 text-sm text-muted-foreground">
      {term?'По запросу ничего не найдено':issuesOnly?'Все заявки разобраны':'На эту дату заявок нет'}</p>:
      <ul className="divide-y border-t">
        {filtered.map(row=><li key={row.id}>
          <a className="grid gap-1 px-3 py-3 text-sm hover:bg-muted/50 sm:grid-cols-[7rem_1fr_1fr] sm:items-center"
            href={'#/logistics/'+row.id}>
            <span className="proportional-nums">{row.window.map(t=>t.slice(0,5)).join('–')}
              <span className="ml-2 text-xs text-muted-foreground sm:ml-0 sm:block">{row.code}</span></span>
            <span className="min-w-0 break-words"><span className="table-link font-medium">{visitKinds[row.kind]} · {row.name}</span>
              {row.urgent&&<span className="ml-2 text-amber-900">Срочно</span>}
              <span className="block text-muted-foreground">{row.address}{row.order_number?' · Наряд № '+row.order_number:''}</span></span>
            <span className="min-w-0 break-words">{drivers.get(row.courier_id)}
              <span className={'block '+(row.issues.length?'text-amber-900':'text-muted-foreground')}>
                {row.issues.length?row.issues.join(' · '):states[row.status]}</span></span>
          </a>
        </li>)}
      </ul>}
  </section>
}

export function RoutingInputs({ day,courier,csrf,onPublished,showDay,dispatcher=false,staff=[] }) {
  const result=useQuery('routing-inputs',{date:day,...(courier&&{courier})})
  const mutation=useMutation(csrf)
  function save(action,event,extra={}) {
    event.preventDefault()
    mutation.send(action,{...fields(event.currentTarget),...extra},()=>{result.refresh();onPublished?.()})
  }
  return <section className="panel mb-4 space-y-4 p-4" aria-label="Данные для расчёта">
    <h2 className="font-semibold">Данные для расчёта</h2>
    <Problem>{mutation.error}</Problem>
    <Result state={result}>{data=>{
      const shift=data.vehicles.find(row=>row.id===courier)
      const byId=new Map(data.pending.map(visit=>[visit.id,visit]))
      const combined=(data.partial?.stops??data.stops).filter(stop=>stop.visit_ids.length>1)
      return <>
        {dispatcher?<DispatchQueue data={data} staff={staff} onRefresh={()=>{result.refresh();onPublished()}}/>:
          !courier&&<RoutingDay schedule={data.morning} day={day} csrf={csrf} refresh={result.refresh}/>}
        <p className="text-sm text-muted-foreground" role="status">{data.ready?'Данные заполнены':'Нужно уточнить данные'}
          {' · заявок '+data.pending.length+' · зафиксировано '+data.fixed.length}</p>
        {!data.partial&&Boolean(data.issues.length)&&<ul className="space-y-1 text-sm">
          {data.issues.map((issue,index)=><li key={index}>
            {reasons[issue.code]}{issue.courier&&' · '+issue.courier}
            {issue.visit_id&&<> · <a className="table-link" href={'#/logistics/'+issue.visit_id}>{issue.address}</a></>}
          </li>)}
        </ul>}
        {combined.length>0&&<section className="space-y-2 rounded-lg border p-4" aria-label="Совмещения для расчёта">
          <h3 className="text-sm font-semibold">Совмещения для расчёта</h3>
          <ul className="space-y-1 text-sm">
            {combined.map(stop=><li key={stop.id}>
              <span className="mr-2 proportional-nums">{stop.window.map(time=>time.slice(0,5)).join('–')}</span>
              <CalculationVisit stop={{address:byId.get(stop.visit_ids[0]).address,visits:stop.visit_ids.map(id=>byId.get(id))}} />
            </li>)}
          </ul>
        </section>}
        <RouteCalculation key={day+'/'+(courier??'all')+'/'+data.fingerprint} day={day} courier={courier}
          csrf={csrf} inputs={data} refreshInputs={result.refresh} onPublished={()=>{result.refresh();onPublished?.()}} showDay={showDay} />
        <div className="grid gap-4 lg:grid-cols-2">
          {!dispatcher&&<form className="space-y-3 rounded-lg border p-4" onSubmit={event=>save('routing-depot',event)}>
            <h3 className="text-sm font-semibold">Лаборатория</h3>
            <RouteCoordinates point={data.depot} required />
            <Field label="Обслуживание заявки по умолчанию, мин." name="minutes" type="number" min={1} max={120}
              defaultValue={data.service_minutes} required />
            <Button type="submit" variant="outline" disabled={mutation.pending}>Сохранить лабораторию</Button>
          </form>}
          {courier&&<form key={data.fingerprint} className="space-y-3 rounded-lg border p-4"
            onSubmit={event=>save('routing-shift',event,{courier,date:day,fingerprint:data.fingerprint})}>
            <h3 className="text-sm font-semibold">Смена курьера</h3>
            <div className="form-grid">
              <Field label="Начало смены" name="from" type="time" defaultValue={shift?.window[0].slice(0,5)} required />
              <Field label="Конец смены" name="to" type="time" defaultValue={shift?.window[1].slice(0,5)} required />
            </div>
            <Field label="Вместимость, мест" name="capacity" type="number" min={1} max={999999}
              placeholder="Без ограничения" defaultValue={shift?.capacity??''}/>
            <p className="text-sm text-muted-foreground">В совмещённом визите сначала передайте изделия, затем заберите слепки.
              Пустые координаты означают старт и финиш в лаборатории.</p>
            <RouteCoordinates point={shift?.shift_start} prefix="start_" label="старт" />
            <RouteCoordinates point={shift?.shift_finish} prefix="finish_" label="финиш" />
            {shift?.last_confirmed&&<p className="text-sm text-muted-foreground">
              Последняя подтверждённая точка · <a className="table-link" href={'#/logistics/'+shift.last_confirmed.visit_id}>Открыть визит</a>
            </p>}
            <Button type="submit" variant="outline" disabled={mutation.pending}>Сохранить смену</Button>
          </form>}
        </div>
      </>
    }}</Result>
  </section>
}

export function VisitRoutingInputs({ row,csrf,refresh }) {
  const mutation=useMutation(csrf)
  return <details className="border-t pt-4">
    <summary className="cursor-pointer text-sm font-medium">Параметры маршрутизации</summary>
    <form className="mt-3 max-w-xl space-y-3" onSubmit={event=>{
      event.preventDefault()
      const values=fields(event.currentTarget)
      mutation.send('routing-visit',{id:row.id,dispatch_version:row.dispatch_version,...values,urgent:values.urgent==='on'},refresh)
    }}>
      <RouteCoordinates point={{lat:row.route_latitude,lon:row.route_longitude}} />
      {row.branch&&<p className="text-sm text-muted-foreground">Без отдельной точки используются координаты филиала.</p>}
      <Field label="Обслуживание на точке, мин." name="minutes" type="number" min={1} max={120}
        defaultValue={row.route_service_minutes??''} />
      <Label className="gap-2"><Checkbox name="urgent" defaultChecked={row.route_urgent} />Срочная заявка</Label>
      <Problem>{mutation.error}</Problem>
      <Button size="sm" type="submit" disabled={mutation.pending}>Сохранить параметры</Button>
    </form>
  </details>
}
