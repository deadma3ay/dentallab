import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { useMutation, useQuery } from './api'
import { Field, Problem, Result, fields } from './ui'

const reasons={
  depot_missing:'Укажите координаты лаборатории.',
  no_active_shift:'Нет курьера с заданной сменой.',
  no_pending_visits:'Нет новых или запланированных заявок.',
  shift_missing:'Не задана смена',
  coordinates_missing:'Нужны координаты точки',
  courier_unavailable:'Назначенный курьер недоступен',
  stop_coordinates_disagree:'Координаты заявок совмещённого визита различаются',
  outside_shift:'Окно и время обслуживания не помещаются в смену',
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

export function RoutingInputs({ day,courier,csrf }) {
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
      return <>
        <p className="text-sm text-muted-foreground" role="status">{data.ready?'Данные заполнены':'Нужно уточнить данные'}
          {' · заявок '+data.pending.length+' · зафиксировано '+data.fixed.length}</p>
        {Boolean(data.issues.length)&&<ul className="space-y-1 text-sm">
          {data.issues.map((issue,index)=><li key={index}>
            {reasons[issue.code]}{issue.courier&&' · '+issue.courier}
            {issue.visit_id&&<> · <a className="table-link" href={'#/logistics/'+issue.visit_id}>{issue.address}</a></>}
          </li>)}
        </ul>}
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
