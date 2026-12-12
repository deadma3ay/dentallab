import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { Field, Problem, Result, fields } from './ui'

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
}

const calculationLabels={
  queued:'Заявка на расчёт сохранена. Ожидается подключение сервиса маршрутизации.',
  running:'Расчёт выполняется.',
  ready:'Предложение готово.',
  published:'Предложение опубликовано.',
  failed:'Расчёт завершился ошибкой. Можно запросить его повторно.',
  interrupted:'Расчёт прерван. Можно запросить его повторно.',
  provider_waiting:'Задача принята сервисом. Ожидается получение результата.',
  submission_unknown:'Сервис не подтвердил приём. Проверьте отправку перед повторным запуском.',
  stale:'Данные изменились. Запросите новый расчёт.',
  needs_input:'Перерасчёт ожидает уточнения данных.',
}

const replanLabels={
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
    <Table>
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
          <TableCell className="text-right tabular-nums">{plan?.stops??'—'}</TableCell>
          <TableCell className="text-right tabular-nums">{travelTime(plan?.travel_seconds)}</TableCell>
          <TableCell className="text-right tabular-nums">{plan?windowCount(plan):'—'}</TableCell>
        </TableRow>
      }))}</TableBody>
    </Table>
    <p className="text-xs text-muted-foreground">Оставшиеся остановки. Для опубликованной версии показан сохранённый прогноз, если он доступен.</p>
  </section>
}

function RouteCalculation({ day,courier,csrf,ready,onPublished,showDay }) {
  const params={date:day,...(courier&&{courier})}
  const state=useQuery('routing-calculation',params,15000)
  const mutation=useMutation(csrf)
  const publish=useMutation(csrf)
  const [confirm,setConfirm]=useState(false)
  return <section className="space-y-3 rounded-lg border p-4" aria-label="Предложение маршрута">
    <h3 className="text-sm font-semibold">Предложение маршрута</h3>
    <Problem>{mutation.error}</Problem>
    <Result state={state}>{({calculation,day_replan})=><>
      {day_replan&&<div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
        Есть перерасчёт на весь день. <Button type="button" size="sm" variant="outline" onClick={showDay}>Открыть перерасчёт дня</Button>
      </div>}
      {calculation&&<p className="text-sm text-muted-foreground" role="status">{calculationLabels[calculation.state]}</p>}
      {calculation?.replan_reasons?.length>0&&<p className="text-sm text-muted-foreground">
        {'Причины перерасчёта — '+calculation.replan_reasons.map(reason=>replanLabels[reason]??reason).join(', ')+'.'}
      </p>}
      {calculation?.result&&<>
        <p className="text-sm text-muted-foreground">Время местное. Курьер увидит только опубликованный маршрут.</p>
        <RouteComparison rows={calculation.result.comparison??[]} />
        {calculation.result.routes.map(route=><div key={route.courier_id}>
          <h4 className="text-sm font-medium">{route.courier}</h4>
          <ol className="list-decimal space-y-1 pl-6 text-sm">
            {route.stops.map(stop=><li key={stop.visit_ids[0]}>
              <span className="mr-2 tabular-nums">{routeEta(stop.arrival_seconds)}</span>
              <CalculationVisit stop={stop} />
            </li>)}
          </ol>
        </div>)}
        {calculation.result.excluded.length>0&&<div>
          <h4 className="text-sm font-medium">Точки вне предложения</h4>
          <ul className="space-y-1 text-sm">
            {calculation.result.excluded.map(stop=><li key={stop.visit_ids[0]}>
              <CalculationVisit stop={stop} /> · {exclusionReasons[stop.reason]}
            </li>)}
          </ul>
        </div>}
        {calculation.result.published_exclusions.length>0&&<Problem>
          Вне предложения есть уже опубликованные визиты. Уточните их в действующем маршруте и пересчитайте план.
        </Problem>}
        {calculation.result.published_exclusions.length===0&&calculation.result.routes.some(route=>route.stops.length>0)&&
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
        <Button type="button" size="sm" onClick={()=>mutation.send('routing-calculate',params,state.refresh)}
          disabled={!ready||mutation.pending||['queued','running','ready','needs_input','provider_waiting','submission_unknown'].includes(calculation?.state)}>
          Запросить расчёт
        </Button>
        <Button type="button" variant="outline" size="sm" onClick={state.refresh}>Обновить статус</Button>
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

export function RoutingInputs({ day,courier,csrf,onPublished,showDay }) {
  const result=useQuery('routing-inputs',{date:day,...(courier&&{courier})})
  const mutation=useMutation(csrf)
  function save(action,event,extra={}) {
    event.preventDefault()
    mutation.send(action,{...fields(event.currentTarget),...extra},result.refresh)
  }
  return <section className="panel mb-4 space-y-4 p-4" aria-label="Данные для расчёта">
    <h2 className="font-semibold">Данные для расчёта</h2>
    <Problem>{mutation.error}</Problem>
    <Result state={result}>{data=>{
      const shift=data.vehicles.find(row=>row.id===courier)
      const byId=new Map(data.pending.map(visit=>[visit.id,visit]))
      const combined=data.stops.filter(stop=>stop.visit_ids.length>1)
      return <>
        <p className="text-sm text-muted-foreground" role="status">{data.ready?'Данные заполнены':'Нужно уточнить данные'}
          {' · заявок '+data.pending.length+' · зафиксировано '+data.fixed.length}</p>
        {Boolean(data.issues.length)&&<ul className="space-y-1 text-sm">
          {data.issues.map((issue,index)=><li key={index}>
            {reasons[issue.code]}{issue.courier&&' · '+issue.courier}
            {issue.visit_id&&<> · <a className="table-link" href={'#/logistics/'+issue.visit_id}>{issue.address}</a></>}
          </li>)}
        </ul>}
        {combined.length>0&&<section className="space-y-2 rounded-lg border p-4" aria-label="Совмещения для расчёта">
          <h3 className="text-sm font-semibold">Совмещения для расчёта</h3>
          <ul className="space-y-1 text-sm">
            {combined.map(stop=><li key={stop.id}>
              <span className="mr-2 tabular-nums">{stop.window.map(time=>time.slice(0,5)).join('–')}</span>
              <CalculationVisit stop={{address:byId.get(stop.visit_ids[0]).address,visits:stop.visit_ids.map(id=>byId.get(id))}} />
            </li>)}
          </ul>
        </section>}
        <RouteCalculation key={day+'/'+(courier??'all')+'/'+data.fingerprint} day={day} courier={courier}
          csrf={csrf} ready={data.ready} onPublished={()=>{result.refresh();onPublished?.()}} showDay={showDay} />
        <div className="grid gap-4 lg:grid-cols-2">
          <form className="space-y-3 rounded-lg border p-4" onSubmit={event=>save('routing-depot',event)}>
            <h3 className="text-sm font-semibold">Лаборатория</h3>
            <RouteCoordinates point={data.depot} required />
            <Field label="Обслуживание заявки по умолчанию, мин." name="minutes" type="number" min={1} max={120}
              defaultValue={data.service_minutes} required />
            <Button type="submit" variant="outline" disabled={mutation.pending}>Сохранить лабораторию</Button>
          </form>
          {courier&&<form className="space-y-3 rounded-lg border p-4"
            onSubmit={event=>save('routing-shift',event,{courier,date:day})}>
            <h3 className="text-sm font-semibold">Смена курьера</h3>
            <div className="form-grid">
              <Field label="Начало смены" name="from" type="time" defaultValue={shift?.window[0].slice(0,5)} required />
              <Field label="Конец смены" name="to" type="time" defaultValue={shift?.window[1].slice(0,5)} required />
            </div>
            <p className="text-sm text-muted-foreground">Пустые координаты означают старт и финиш в лаборатории.</p>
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
      mutation.send('routing-visit',{id:row.id,...values,urgent:values.urgent==='on'},refresh)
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
