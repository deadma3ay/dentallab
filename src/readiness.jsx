import { labCity } from './lab-time'
import { quantity } from './work-kinds'
import { useEffect, useState } from 'react'
import { CalendarClock, Plus, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Choice, Field, Heading, Problem, Result, date } from './ui'
import { useMutation, useQuery } from './api'

const weekdays=['Пн','Вт','Ср','Чт','Пт','Сб','Вс']
const muted='text-sm text-muted-foreground'
const panel='panel min-w-0 space-y-3 p-4 sm:p-5'
const controls='grid items-end gap-3 sm:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)_auto]'
const time=value=>value.slice(8,10)+'.'+value.slice(5,7)+'.'+value.slice(0,4)+' · '+value.slice(11,16)

export function ProductionCalendar({csrf}) {
  const result=useQuery('journal-calendar')
  return <>
    <Heading title="Календарь производства" back="#/settings" description={labCity()+' · время лаборатории'}/>
    <Result state={result}>{data=><CalendarEditor data={data} csrf={csrf} reload={result.refresh}/>}</Result>
  </>
}

function CalendarEditor({data,csrf,reload}) {
  const [form,set]=useState(data.calendar)
  const [saved,confirm]=useState(false)
  const mutation=useMutation(csrf)
  const staff=[['lab','Вся лаборатория'],...data.staff.map(t=>[t.id,t.name])]
  const routes=data.branches.map(b=>[b.id,b.clinic+' · '+b.name])
  const codes=data.codes||[]
  const rules=form.rules||[]
  const patch=values=>{set({...form,...values});confirm(false);mutation.setError('')}
  const add=(name,row)=>patch({[name]:[...form[name],row]})
  function actions(name,index) {
    const row=form[name][index]
    const update=values=>patch({[name]:form[name].map((r,i)=>i===index?{...row,...values}:r)})
    const remove=<Button type="button" className="max-lg:size-11" size="icon" variant="outline"
      aria-label={'Удалить '+({weekly:'смену',closures:'выходной',roads:'маршрут',rules:'правило'})[name]+' '+(index+1)}
      onClick={()=>patch({[name]:form[name].filter((_,i)=>i!==index)})}><Trash2/></Button>
    const assignee=<Choice label="График" value={row.tech||'lab'} options={staff}
      placeholder="Выберите сотрудника" onValueChange={v=>update({tech:v==='lab'?'':v})}/>
    return {remove,assignee,update}
  }
  return <fieldset disabled={mutation.pending}
    className="min-w-0 max-w-4xl space-y-4 [&_.field]:min-w-0 [&_input]:min-w-0 max-lg:[&_input]:min-h-11 max-lg:[&_[data-slot=select-trigger]]:min-h-11">
    <section className={panel}>
      <Label className="min-h-11 cursor-pointer text-base font-semibold">
        <Checkbox checked={form.enabled} onCheckedChange={v=>patch({enabled:v===true})}/> Прогноз срока в новом наряде
      </Label>
      <p className={muted}>Расчёт учитывает смены на 60 дней вперёд. Дату согласует сотрудник при оформлении наряда. Правила назначения действуют независимо от показа прогноза.</p>
      <Field label="Контроль одного изделия, мин" className="sm:max-w-72" type="number" min={1} max={480} value={form.qc??''}
        onChange={e=>patch({qc:e.target.value})}/>
    </section>
    <section className={panel}>
      <h2 className="font-semibold">Рабочие смены</h2>
      <p className={muted}>Начните с графика лаборатории. Личные смены заменяют общий график техника в пределах часов лаборатории. Для перерыва добавьте две смены.</p>
      {form.weekly.map((row,index)=>{
        const {assignee,remove,update}=actions('weekly',index)
        return <div key={index} className="space-y-3 border-t pt-4">
          <div className={controls}>{assignee}
            <Field label="Начало" type="time" value={row.start} onChange={e=>update({start:e.target.value})}/>
            <Field label="Окончание" type="time" value={row.end} onChange={e=>update({end:e.target.value})}/>
            {remove}
          </div>
          <div className="flex flex-wrap gap-2">{weekdays.map((title,i)=>{
            const on=row.days.includes(i+1)
            return <Button key={title} type="button" className="size-11" variant={on?'default':'outline'} aria-pressed={on}
              onClick={()=>update({days:on?row.days.filter(d=>d!==i+1):[...row.days,i+1]})}>{title}</Button>
          })}</div>
        </div>
      })}
      <Button type="button" variant="outline" className="min-h-11"
        onClick={()=>add('weekly',{tech:'',days:[1,2,3,4,5],start:'09:00',end:'18:00'})}><Plus/>Добавить смену</Button>
    </section>
    <section className={panel}>
      <h2 className="font-semibold">Назначение техников и оборудование</h2>
      <p className={muted}>По умолчанию Dental предлагает исполнителя. Автоназначение действует только для новых заданий без закреплённого техника. Учитываются допуск, смена, свободное время и загрузка.</p>
      <p className={muted}>Для одного станка укажите одинаковое название во всех операциях. При старте он становится занят до освобождения или завершения задания. В себестоимость входит фактическое время занятости. Если станок не нужен, оставьте поле пустым.</p>
      {rules.map((row,index)=>{
        const {update,remove}=actions('rules',index)
        const operation=codes.find(c=>c.id===row.code)
        return <div key={index} className="space-y-2 border-t pt-3">
          <div className="grid items-end gap-3 sm:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_auto]">
            <Choice label="Операция" value={row.code} options={codes.filter(c=>c.id===row.code||!rules.some(r=>r.code===c.id))
              .map(c=>[c.id,c.code+' · '+c.title])} onValueChange={code=>update({code,automatic:false})}/>
            <Field label="Оборудование" value={row.station} maxLength={64} placeholder="Например, фрезер 1" onChange={e=>update({station:e.target.value})}/>
            {remove}
          </div>
          {operation?.dispatch==='scan'?<p className={muted}>Техник берёт задание по бирке. Здесь можно указать общий станок.</p>:
            <Label className="min-h-11 cursor-pointer leading-5">
              <Checkbox checked={row.automatic} disabled={!operation} onCheckedChange={v=>update({automatic:v===true})}/>
              Назначать техника автоматически
            </Label>}
        </div>
      })}
      <div className="flex flex-wrap items-center gap-3">
        {rules.length<codes.length&&<Button type="button" className="min-h-11" variant="outline"
          onClick={()=>patch({rules:[...rules,{code:'',station:'',automatic:false}]})}><Plus/>Добавить правило</Button>}
        <a href="#/piecework/settings" className="table-link text-sm">Операции и допуски</a>
      </div>
    </section>
    <section className={panel}>
      <h2 className="font-semibold">Выходные и отпуска</h2>
      <p className={muted}>Обе даты входят в период. Для одного дня выберите одинаковые даты.</p>
      {form.closures.map((row,index)=>{
        const {assignee,remove,update}=actions('closures',index)
        return <div key={index} className={controls}>{assignee}
          <Field label="С" type="date" value={row.from} onChange={e=>update({from:e.target.value,until:row.until||e.target.value})}/>
          <Field label="По" type="date" min={row.from} value={row.until} onChange={e=>update({until:e.target.value})}/>
          {remove}
        </div>
      })}
      <Button type="button" variant="outline" className="min-h-11"
        onClick={()=>add('closures',{tech:'',from:'',until:''})}><Plus/>Добавить выходной</Button>
    </section>
    <section className={panel}>
      <h2 className="font-semibold">Время в пути</h2>
      <p className={muted}>Укажите нормативы для прямого рейса. Для прибытия нужны часы приёма в карточке филиала. Расчёт не бронирует курьера.</p>
      {form.roads.map((row,index)=>{
        const {remove,update}=actions('roads',index)
        const branch=data.branches.find(b=>b.id===row.branch)
        return <div key={index} className="space-y-2 border-t pt-3">
          <div className={controls}>
            <Choice label="Филиал" value={branch?.id||''} options={routes}
              onValueChange={branch=>update({branch,revision:data.branches.find(b=>b.id===branch).revision})}/>
            <Field label="До клиники, мин" type="number" min={1} max={1440} value={row.outbound} onChange={e=>update({outbound:e.target.value})}/>
            <Field label="Обратно, мин" type="number" min={1} max={1440} value={row.inbound} onChange={e=>update({inbound:e.target.value})}/>
            {remove}
          </div>
          {branch&&<p className={muted}>{branch.address} · {branch.opens_at?branch.opens_at.slice(0,5)+'–'+branch.closes_at.slice(0,5):'Часы приёма не указаны'}</p>}
          {branch&&branch.revision!==row.revision&&<div className="flex flex-wrap items-center gap-2 text-sm">Филиал изменился. Проверьте адрес и время.
            <Button type="button" variant="outline" onClick={()=>update({revision:branch.revision})}>Подтвердить адрес</Button>
          </div>}
        </div>
      })}
      {routes.length?<Button type="button" variant="outline" className="min-h-11"
        onClick={()=>add('roads',{branch:'',revision:0,outbound:'',inbound:''})}><Plus/>Добавить филиал</Button>:
        <a className="table-link text-sm" href="#/clinics">Добавить филиал клиники</a>}
    </section>
    <div className="flex flex-wrap items-center justify-end gap-3">
      <Problem>{mutation.error}</Problem>
      {mutation.error&&<Button type="button" variant="outline" onClick={reload}>Отменить правки и обновить</Button>}
      {saved&&<p role="status" className={muted}>Календарь сохранён</p>}
      <Button type="button" className="min-h-11" onClick={()=>mutation.send('journal-calendar-save',form,response=>{
        set({...form,revision:response.revision});confirm(true)
      })}>Сохранить календарь</Button>
    </div>
  </fieldset>
}

export function Readiness({owner,csrf,clinic,branch,rows,plan,mode,to,due,setDue,available,setAvailable}) {
  const request={
    clinic,branch,handover_mode:mode,...(to&&{delivery_to:{kind:to.kind,id:to.id,revision:to.revision}}),
    available_at:rows.some(w=>w.input_kinds.some(k=>k!=='none'))?available:null,
    works:rows.map(w=>({catalog_id:w.catalog_id,kind:w.kind,quantity:quantity(w),input_kinds:w.input_kinds,no_input_reason:w.no_input_reason})),
    sample_mode:plan.mode,visit_date:plan.visit_date,window_to:plan.window_to,
  }
  const enabled=rows.every(w=>quantity(w)>=(w.kind==='bridge'?2:1)&&quantity(w)<=100)
  return enabled?<Forecast request={request} csrf={csrf} owner={owner} due={due} setDue={setDue} setAvailable={setAvailable}/>:null
}

export function OfficeReadiness({owner,csrf,clinic,branch,plan,source,lines,due,setDue}) {
  const [open,setOpen]=useState(false)
  const [available,setAvailable]=useState('')
  const works=lines.map(({catalog,kind,quantity})=>({catalog_id:catalog?.id,kind,quantity,source}))
  const units=works.reduce((sum,w)=>sum+(w.kind==='single'?w.quantity:1),0)
  const missing=lines.some(w=>!w.catalog)?'Для расчёта выберите работы из прайса. Срок для работы вне прайса согласуйте вручную.':
    lines.some(w=>!w.kind)?'Выберите единицу расчёта в каждой работе.':
    units>20||lines.some(w=>!w.valid||w.error||(['single','bridge'].includes(w.kind)&&!w.teeth.length))?
      'Проверьте зубы и количество изделий.':''
  const request={clinic,branch,works,available_at:available,handover_mode:'self',
    sample_mode:plan.mode,visit_date:plan.visit_date,window_to:plan.window_to}
  return <div className="space-y-2">
    <Button type="button" variant="outline" aria-expanded={open} onClick={()=>setOpen(!open)}>
      <CalendarClock/>Рассчитать срок изготовления
    </Button>
    {open&&(missing?<p role="status" className={muted}>{missing}</p>:
      <Forecast request={request} csrf={csrf} owner={owner} due={due} setDue={setDue} setAvailable={setAvailable}/>)}
  </div>
}

function Forecast({request,csrf,owner,due,setDue,setAvailable}) {
  const state=useQuery('journal-forecast',request,60000,csrf)
  const [active,setActive]=useState(false)
  const result=state.dataKey===JSON.stringify(request)?state.data:null
  useEffect(()=>{if (result) setActive(result.enabled)},[result])
  const latest=result?.delivery_at||result?.ready_at
  const proposed=latest&&!result.reason?latest.slice(0,10):''
  return <section aria-label="Прогноз срока" className="min-w-0 space-y-3 rounded-lg border bg-background p-4 text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h3 className="flex items-center gap-2 font-semibold"><CalendarClock size={17}/>
        {result?.reason||result?.enabled===false||state.error?'Срок уточняется':'Расчёт готовности'}
      </h3>
      {owner&&<a href="#/settings/calendar" className="table-link max-lg:inline-flex max-lg:min-h-11 max-lg:items-center">Календарь производства</a>}
    </div>
    {result?.enabled===false&&<p className={muted}>Владелец может включить прогноз в настройках календаря. Согласуйте срок вручную.</p>}
    {request.available_at!==null&&(result?.enabled??active)&&<Field type="datetime-local" label="Исходники будут готовы в лаборатории" className="min-w-0 sm:max-w-sm [&_input]:min-w-0"
      value={request.available_at} onChange={event=>setAvailable(event.target.value)} />}
    {!result&&!state.error&&<p className={muted}>Проверяем смены и очередь…</p>}
    {state.error&&<div className="space-y-2"><Problem>{state.error}</Problem>
      <Button type="button" variant="outline" onClick={state.refresh}>Обновить прогноз</Button></div>}
    {result?.enabled&&<>
      {result.reason&&<p role="status">{result.reason}</p>}
      {Object.hasOwn(result,'material_expected_on')&&<p className={muted}>
        {result.material_expected_on?'По подтверждённым поставкам материала должно хватить к '+date(result.material_expected_on)+'. Пересчитайте срок после приёмки.':
          'По подтверждённым поставкам материала пока не хватает. Уточните дату у ответственного за закупки.'}
      </p>}
      {result.ready_at&&<>
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div className="flex flex-wrap gap-x-8 gap-y-2">
            <div><p className={muted}>Готовность в лаборатории</p><strong className="text-base">{time(result.ready_at)}</strong></div>
            {result.delivery_at&&<div><p className={muted}>Возможное прибытие</p><strong className="text-base">{time(result.delivery_at)}</strong></div>}
          </div>
          {proposed&&proposed!==due&&<Button type="button" variant="outline" className="max-lg:min-h-11"
            onClick={()=>setDue(proposed)}>Выбрать срок {time(latest).slice(0,10)}</Button>}
        </div>
        {due&&proposed&&due<proposed&&<p role="status" className="font-medium">Согласованный срок раньше расчётной даты. Проверьте очередь и условия передачи.</p>}
        <p className={muted}>{request.available_at===null?'Исходники не требуются. ':'При доступности всех исходников к '+time(result.inputs_at)+'. '}{result.assume_scan&&'Для скана принят расчёт от текущего времени. '}
          {result.delivery_at&&'Прямой рейс при свободном курьере, в пути '+result.road_minutes+' мин. '}
          Местное время лаборатории ({labCity()}). Бронирования нет.</p>
        <details>
          <summary className="cursor-pointer font-medium text-primary max-lg:min-h-11">Этапы · {result.minutes} мин с контролем</summary>
          <p className={muted}>В очереди операций — {result.queue}, проверок — {result.checks}. Для незавершённых работ использованы оставшиеся нормативы без ожидания внешних ответов.</p>
          <ol className="mt-2 divide-y">{result.stages.map((s,i)=><li className="flex flex-wrap items-center justify-between gap-1 py-2 [overflow-wrap:anywhere]" key={i}>
            <span>{s.unit?'Изделие '+s.unit:'Весь наряд'} · {s.name} · {s.days?s.days+' дн.':s.minutes+' мин'}</span>
            <span className={muted}>{time(s.start)}–{s.end.slice(11,16)}</span>
          </li>)}</ol>
        </details>
      </>}
      <div className="flex flex-wrap items-center justify-between gap-1 border-t pt-2">
        <p className={muted}>Расчёт на {time(result.as_of)}</p>
        <Button type="button" variant="link" className="p-0 max-lg:min-h-11" onClick={state.refresh}>Обновить прогноз</Button>
      </div>
    </>}
  </section>
}
