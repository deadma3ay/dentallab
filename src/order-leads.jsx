import { useState } from 'react'
import { ChevronDown, Pencil, UserRound } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { HistorySummary, Choice, Field, Problem, Result, date } from './ui'
import { useMutation, useRegisterQuery, useQuery } from './api'
import { LeadSuggestions } from './dispatch'
import { ReserveReviewList } from './reserve-review'

export function LeadChoice({value,onChange}) {
  const members=useQuery('journal-leads')
  return <Result state={members}>{rows=>{
    const absent=value&&!rows.some(r=>r.id===value)
    return <div className="min-w-0 space-y-2">
      <Choice label="Главный техник" value={value||'none'} onValueChange={v=>onChange(v==='none'?null:v)}
        options={[['none','Без назначения'],...rows.map(r=>[r.id,rows.some(v=>v.name===r.name&&v.id!==r.id)?
          r.name+' · '+r.id.slice(0,6):r.name]),...(absent?[[value,'Недоступный сотрудник']]:[])]}/>
      {absent&&<Problem>Сотрудник недоступен. Выберите другого техника или снимите назначение.</Problem>}
      {!rows.length&&!absent&&<p className="text-sm text-muted-foreground">Нет активных техников</p>}
    </div>
  }}</Result>
}

export function LeadAssignment({order,csrf,refresh}) {
  const [editing,edit]=useState(false)
  const [lead,select]=useState(order.lead_id)
  const change=useMutation(csrf)
  const enabled=['new','waiting','accepted','modeling','production','quality','ready'].includes(order.status)
  if (!enabled&&!order.lead_history.length) return null
  return <section aria-label="Главный техник" className="space-y-2 rounded-lg border bg-muted/30 p-3 text-sm">
    {!editing?<div className="flex flex-wrap items-center justify-between gap-2">
      <span className="min-w-0 break-words"><span className="text-muted-foreground">Главный техник · </span>
        <strong>{order.lead_name||'Не назначен'}</strong></span>
      {enabled&&<Button type="button" size="sm" variant="outline" aria-label="Назначить главного техника"
        onClick={()=>{select(order.lead_id);edit(true);change.setError('')}}>
        <Pencil/>{order.lead_id?'Изменить':'Назначить'}</Button>}
    </div>:<form className="space-y-3" onSubmit={event=>{
      event.preventDefault()
      change.send('journal-lead',{id:order.id,revision:order.lead_revision,lead_id:lead,
        reason:new FormData(event.currentTarget).get('reason')},refresh)
    }}>
      <LeadChoice value={lead} onChange={select}/>
      <p className="text-muted-foreground">Главный техник видит этапы и сроки всего наряда. Исполнители операций и их выработка сохраняются.</p>
      <Field label="Комментарий к назначению" name="reason" maxLength={240} placeholder="Необязательно"/>
      <Problem>{change.error}</Problem>
      <div className="flex flex-wrap justify-end gap-2">
        <Button type="button" variant="outline" disabled={change.pending} onClick={()=>edit(false)}>Отмена</Button>
        {change.error&&<Button type="button" variant="outline" onClick={refresh}>Обновить карточку</Button>}
        <Button type="submit" disabled={change.pending||lead===order.lead_id}>{lead?'Сохранить назначение':'Снять назначение'}</Button>
      </div>
    </form>}
    {order.lead_history.length>0&&<details>
      <HistorySummary count={order.lead_history.length}>История назначений</HistorySummary>
      <ol className="mt-2 divide-y">{order.lead_history.map(h=><li key={h.revision} className="break-words py-2">
        <strong>{h.lead_name||'Назначение снято'}</strong>
        <p className="text-muted-foreground">{date(h.changed_at,true)} · {h.author}</p>
        {h.reason&&<p>{h.reason}</p>}
      </li>)}</ol>
    </details>}
  </section>
}

function taskProgress(t,paused) {
  if (t.finished) return 'Выполнено'
  const waits=[paused&&'пауза наряда',t.paused&&'пауза',t.fitting&&'примерка',t.sample&&'слепок',
    t.scan&&'скан',t.shortage&&'материал'].filter(Boolean)
  if (waits.length) return 'Ожидание · '+waits.join(', ')
  return t.started?'В работе':'В плане'
}

function itemState(item) {
  if (item.handed) return 'Передано'
  if (item.checked) return 'ОТК пройден'
  if (!item.operations?.length) return 'Нет плана'
  const task=item.operations.find(t=>!t.finished)
  return task?task.name:'Ожидает ОТК'
}

function CoordinationRow({row}) {
  const items=row.items||[]
  return <article className="space-y-3 p-4">
    <div className="flex flex-wrap items-baseline justify-between gap-1">
      <strong>Наряд № {row.number}{row.priority==='urgent'&&' · Срочный'}</strong>
      <span className="text-muted-foreground">Срок {date(row.due_on)}{row.fitting_date&&' · Примерка '+date(row.fitting_date)}</span>
    </div>
    {['new','waiting'].includes(row.status)&&<p>Ожидает приёмки</p>}
    {row.status==='ready'&&<p>Готов к выдаче</p>}
    {['accepted','production','quality'].includes(row.status)&&items.some(i=>i.operations?.some(t=>!t.started&&!t.finished&&!t.assignee))&&
      <LeadSuggestions number={row.number}/>}
    {items.map((item,index)=><div key={index} className="space-y-1 break-words">
      <div className="flex flex-wrap justify-between gap-1"><span className="font-medium">{item.name}{item.teeth&&' · '+item.teeth}</span>
        <span className="text-muted-foreground">{itemState(item)}</span></div>
      {item.operations?.map((t,i)=><div className="grid gap-1 rounded-md bg-muted/50 px-3 py-2 sm:grid-cols-3" key={i}>
        <span>{t.name}{t.due_on&&' · до '+date(t.due_on)}</span>
        <span>{t.assignee||'Исполнитель не назначен'}</span>
        <span className="text-muted-foreground sm:text-right">{taskProgress(t,row.paused)}</span>
      </div>)}
    </div>)}
  </article>
}

export function Coordination({orderId,version,csrf}) {
  const [page,setPage]=useState(1)
  const [reservePage,setReservePage]=useState(1)
  const [decision,showDecision]=useState('')
  const [open,expand]=useState(!!orderId)
  const state=useRegisterQuery('production-coordination',{...(orderId&&{order:orderId}),page,version,reserve_page:reservePage},30000)
  const message=decision&&<p role="status" className="panel mb-4 px-4 py-3 text-sm">{decision}</p>
  if (state.loading||(!state.error&&!state.data?.count&&!state.data?.reserve_inbox)) return message||null
  return <>{message}<Result state={state}>{data=><>
    {data.reserve_inbox&&<ReserveReviewList inbox={data.reserve_inbox} csrf={csrf} setPage={setReservePage}
      reload={result=>{showDecision(result);state.refresh()}}/>}
    {data.count>0&&<section aria-label="Координация нарядов" className="panel mb-4 text-sm">
    <button className="flex w-full items-center gap-2 px-4 py-3 text-left font-semibold" type="button"
      onClick={()=>expand(!open)} aria-expanded={open}>
      <UserRound className="size-4"/>Я главный техник · {data.count}
      <ChevronDown className={'ml-auto size-4 '+(open?'rotate-180':'')}/>
    </button>
    {open&&<div className="divide-y border-t">
      {data.rows.map(row=><CoordinationRow row={row} key={row.number}/>)}
      {data.count>20&&<div className="flex flex-wrap items-center justify-between gap-2 p-3">
        <Button variant="outline" size="sm" disabled={data.page===1} onClick={()=>setPage(data.page-1)}>Назад</Button>
        <span>{data.page} из {Math.ceil(data.count/20)}</span>
        <Button variant="outline" size="sm" disabled={data.page*20>=data.count} onClick={()=>setPage(data.page+1)}>Далее</Button>
      </div>}
    </div>}
  </section>}
  </>}</Result></>
}
