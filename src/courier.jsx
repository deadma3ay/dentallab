import { useEffect, useRef, useState } from 'react'
import { ArrowDown, ArrowUp, Download, ExternalLink, Phone, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { api, useMutation, useQuery } from './api'
import { clearOfflineCourierRoute, readOfflineCourierRoute, saveOfflineCourierRoute } from './courier-offline'
import { Choice, Empty, Field, Heading, Problem, Result, date, fields } from './ui'
import { ShipmentChoices, ShipmentList } from './logistics-shipments'
import { routeEta, RoutingInputs } from './routing-inputs'

const today=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Yekaterinburg'}).format(new Date())
const kinds={pickup:'Забор',delivery:'Доставка',return:'Возврат'}
const visitTitle=point=>point.fitting_id?(point.kind==='pickup'?'Возврат с примерки':'На примерку'):kinds[point.kind]
const states={scheduled:'Запланирован',on_way:'В пути',picked_up:'Забрано · ожидает приёмки',
  completed:'Выполнен',failed:'Проблема на точке'}
const steps={depart:'В путь',arrive:'На месте',collect:'Забрал',deliver:'Передал',delay:'Сообщить о задержке',problem:'Сообщить о проблеме'}
const visitTime=point=>point.window_from.slice(0,5)+'–'+point.window_to.slice(0,5)
const pointStatus=point=>point.status==='on_way'&&point.arrived_at?'На месте':states[point.status]
const routeSheet=(plan,extra={})=>'/api.php?'+new URLSearchParams({action:'courier-route-pdf',date:plan.date,...extra})

function courierStops(points, plannedGroups) {
  const keys=new Map(plannedGroups?.flatMap(group=>group.map(id=>[id,group[0]])))
  const stops=new Map()
  for (const point of points) {
    const key=keys.get(point.id)??(plannedGroups?point.id:point.route_stop_id??point.id)
    if (!stops.has(key)) stops.set(key,[])
    stops.get(key).push(point)
  }
  return [...stops.values()]
}

export function CourierStaff({ csrf }) {
  const people=useQuery('couriers')
  const mutation=useMutation(csrf)
  const [invite,setInvite]=useState('')
  return <><Heading title="Курьеры" back="#/logistics">
    <Button disabled={mutation.pending} onClick={()=>mutation.send('invite-courier',{},response=>{
      setInvite(location.origin+'/#/activate/'+response.token)
    })}>Пригласить курьера</Button>
  </Heading>
    <Problem>{mutation.error}</Problem>
    {invite&&<section className="panel mb-4 p-4"><Field label="Одноразовая ссылка на 24 часа" readOnly value={invite}
      onFocus={event=>event.target.select()} /></section>}
    <Result state={people}>{staff=><section className="panel">{staff.length?
      <ul className="divide-y">{staff.map(person=><li key={person.id} className="px-5 py-3">{person.name}</li>)}</ul>:
      <Empty title="Курьеры ещё не активировали приглашения" />}</section>}</Result>
  </>
}

export function CourierPlanner({ csrf }) {
  const people=useQuery('couriers')
  const [courier,setCourier]=useState('')
  const [day,setDay]=useState(today)
  const [inputs,setInputs]=useState(false)
  const [publication,setPublication]=useState(0)
  return <><Heading title="Маршруты курьеров" back="#/logistics">
    <Button variant="outline" onClick={()=>setInputs(value=>!value)} aria-expanded={inputs}>Данные для расчёта</Button>
    <Button variant="outline" asChild><a href="#/logistics/couriers">Курьеры</a></Button>
  </Heading>
    <Result state={people}>{staff=>staff.length?<>
      <div className="mb-4 grid max-w-xl gap-3 sm:grid-cols-2 no-print">
        <Choice label="Курьер" value={courier||'all'} onValueChange={value=>setCourier(value==='all'?'':value)}
          options={ [['all','Все курьеры'],...staff.map(person=>[person.id,person.name])] } />
        <Field label="Дата маршрута" type="date" value={day} onChange={event=>setDay(event.target.value)} />
      </div>
      {inputs&&day&&<RoutingInputs key={day+courier} day={day} courier={courier} csrf={csrf}
        onPublished={()=>setPublication(value=>value+1)} showDay={()=>setCourier('')} />}
      {courier&&day&&<PlanningDay key={courier+day+publication} courier={courier} day={day} csrf={csrf} />}
    </>:<section className="panel"><Empty title="Сначала пригласите курьера" /></section>}</Result>
  </>
}

function PlanningDay({ courier,day,csrf }) {
  const result=useQuery('courier-route',{courier,date:day})
  return <Result state={result}>{plan=><PlannerRows key={plan.validator} plan={plan} csrf={csrf} refresh={result.refresh} />}</Result>
}

function PlannerRows({ plan,csrf,refresh }) {
  const mutation=useMutation(csrf)
  const [points,setPoints]=useState(plan.points)
  const persisted=courierStops(plan.points).filter(group=>group.length>1)
  const frozen=persisted.filter(group=>group.some(point=>point.status!=='scheduled')).map(group=>group.map(point=>point.id))
  const planned=persisted.filter(group=>group.every(point=>point.status==='scheduled')).map(group=>group.map(point=>point.id))
  const [groups,setGroups]=useState(planned)
  const routeStops=courierStops(points,[...frozen,...groups])
  function canMove(index,offset) {
    return routeStops[index]?.every(point=>point.status==='scheduled')&&
      routeStops[index+offset]?.every(point=>point.status==='scheduled')
  }
  function move(index,offset) {
    if (!canMove(index,offset)) return
    const neighbor=index+offset
    setPoints(routeStops.map((stop,i)=>i===index?routeStops[neighbor]:i===neighbor?routeStops[index]:stop).flat())
  }
  function applySuggestions() {
    const next=plan.stop_suggestions.map(suggestion=>suggestion.ids)
    setPoints(list=>courierStops(list,next).flat())
    setGroups(next)
  }
  const unpublished=points.some(point=>!point.route_position)
  const edited=points.some((point,i)=>point.id!==plan.points[i].id)||JSON.stringify(groups)!==JSON.stringify(planned)
  return <section className="panel">
    <div className="flex flex-wrap items-center justify-between gap-3 border-b p-4">
      <div><h2 className="font-semibold">{plan.courier.name} · {date(plan.date)}</h2>
        <p className="text-sm text-muted-foreground">{plan.published?'Опубликована версия '+plan.published.revision:'Маршрут ожидает публикации'}</p></div>
      <div className="flex flex-wrap gap-2 no-print">
        <Button type="button" variant="outline" onClick={refresh}><RefreshCw />Обновить</Button>
        {plan.published&&plan.points.some(point=>point.route_position)&&<Button asChild variant="outline">
          <a href={routeSheet(plan,{courier:plan.courier.id})}><Download />PDF маршрута</a></Button>}
        <Button type="button" disabled={!points.length||points.length>100||mutation.pending||(!unpublished&&!edited)} onClick={()=>{
          mutation.send('courier-publish',{courier:plan.courier.id,date:plan.date,validator:plan.validator,
            points:points.map(point=>point.id),groups},refresh)
        }}>Опубликовать маршрут</Button>
      </div>
    </div>
    <Problem>{mutation.error}</Problem>
    {(plan.stop_suggestions?.length>0||groups.length>0)&&<div className="space-y-2 border-b px-4 py-3 text-sm">
      {plan.stop_suggestions?.length>0&&<ul className="space-y-1">
        {plan.stop_suggestions.map(suggestion=><li key={suggestion.ids[0]}>
          {suggestion.address} · {suggestion.window.map(value=>value.slice(0,5)).join('–')} · заявок {suggestion.ids.length}
        </li>)}
      </ul>}
      <div className="flex flex-wrap gap-2">
        {plan.stop_suggestions?.length>0&&<Button size="sm" variant="outline" onClick={applySuggestions}>Совместить предложенные визиты</Button>}
        {groups.length>0&&<Button size="sm" variant="ghost" onClick={()=>setGroups([])}>Разъединить запланированные визиты</Button>}
      </div>
    </div>}
    {plan.versions?.length>0&&<details className="border-b px-4 py-3 text-sm">
      <summary className="cursor-pointer font-medium">Опубликованные версии</summary>
      <ul className="mt-2 flex flex-wrap gap-2">{plan.versions.map(version=><li key={version.revision}>
        <Button size="sm" variant="outline" asChild><a href={routeSheet(plan,{courier:plan.courier.id,version:version.revision})}>
          <Download />Версия {version.revision} · {date(version.created_at,true)}</a></Button>
      </li>)}</ul>
    </details>}
    {points.length?<ol className="divide-y">{routeStops.map((stop,index)=>
      <li className="flex flex-wrap items-start justify-between gap-3 p-4" key={stop[0].id}>
        <div className="space-y-2">
          {stop.length>1&&<div><h3 className="font-medium">{index+1}. Совмещённый визит</h3><p className="text-sm">{stop[0].address}</p></div>}
          {stop.map(point=><div key={point.id} className="space-y-1">
            <a className="table-link font-medium" href={'#/logistics/'+point.id}>
              {stop.length===1&&(index+1)+'. '}{point.clinic} · {visitTitle(point)}</a>
            {stop.length===1&&<p className="text-sm">{point.address}</p>}
            <p className="text-sm text-muted-foreground">{visitTime(point)} · {point.contact} · {pointStatus(point)}</p>
            {point.last_event_at&&<p className="text-xs text-muted-foreground">Последняя отметка {date(point.last_event_at,true)}</p>}
          </div>)}
        </div>
        <div className="flex gap-2 no-print">
          {[-1,1].map(offset=><Button type="button" variant="outline" size="icon-sm" key={offset}
            aria-label={(offset===-1?'Выше':'Ниже')+' · '+stop[0].clinic}
            disabled={!canMove(index,offset)} onClick={()=>move(index,offset)}>
            {offset===-1?<ArrowUp />:<ArrowDown />}
          </Button>)}
        </div>
      </li>)}</ol>:<Empty title="На эту дату нет назначенных визитов" />}
  </section>
}

const storagePrefix=user=>'dental-courier:'+user.id+':'
function readLocal(key, storage='sessionStorage') {
  try {
    const saved=JSON.parse(window[storage].getItem(key))
    if (saved&&Date.now()-saved.savedAt<12*60*60*1000) return saved.data
    if (saved) window[storage].removeItem(key)
  } catch { /* The route still works when storage is disabled. */ }
  return null
}
function writeLocal(key,data,storage='sessionStorage') {
  try {
    if (data) window[storage].setItem(key,JSON.stringify({data,savedAt:Date.now()}))
    else window[storage].removeItem(key)
  } catch { /* The route still works when storage is disabled. */ }
}
function storeCourierAction(scope,request) {
  const key=scope+'action'
  writeLocal(key,request)
  writeLocal(key,['collect','deliver'].includes(request?.data.step)?request:null,'localStorage')
}
export function clearCourierStorage(user) {
  const prefix=storagePrefix(user)
  writeLocal(prefix+'route',null)
  storeCourierAction(prefix,null)
  clearOfflineCourierRoute()
}

export function OfflineCourierWorkspace({ entry, reconnect }) {
  const [expired,setExpired]=useState(false)
  useEffect(()=>{
    const timer=setTimeout(()=>{clearOfflineCourierRoute();setExpired(true)},Math.max(0,entry.expiresAt-Date.now()))
    return ()=>clearTimeout(timer)
  },[entry.expiresAt])
  return <main className="workspace-content mx-auto">
    <Heading title="Мой маршрут"><Button variant="outline" onClick={reconnect}><RefreshCw />Подключиться</Button></Heading>
    {expired?<p role="status">Срок хранения маршрута истёк. Подключитесь к сети.</p>:<>
      <p role="status" className="mb-4 text-sm text-muted-foreground">
        Сохранённый маршрут на {date(entry.plan.date)}. Для отметок по визитам подключитесь к сети.
      </p>
      <CourierStopList points={entry.plan.points} readOnly />
    </>}
  </main>
}

export function CourierWorkspace({ user,csrf,initialDay }) {
  const [day,setDay]=useState(()=>initialDay||today())
  const scope=storagePrefix(user)
  const [cached,setCached]=useState(()=>readLocal(scope+'route'))
  const [retry,setRetry]=useState(()=>readLocal(scope+'action','localStorage')??readLocal(scope+'action'))
  const [busy,setBusy]=useState(false)
  const [problem,setProblem]=useState('')
  const [offlineEntry,setOfflineEntry]=useState(readOfflineCourierRoute)
  const [savingOffline,setSavingOffline]=useState(false)
  const [offlineMessage,setOfflineMessage]=useState('')
  const offlineSave=useRef(null)
  useEffect(()=>()=>offlineSave.current?.abort(),[])
  const result=useQuery('courier-route',{date:day||today()})
  useEffect(()=>{
    if (result.expired||result.status===403) {
      offlineSave.current?.abort()
      writeLocal(scope+'route',null)
      clearOfflineCourierRoute()
      if (result.status===403) {
        storeCourierAction(scope,null)
        setRetry(null)
      }
      setCached(null);setOfflineEntry(null)
    } else if (result.data) {
      writeLocal(scope+'route',result.data)
      setCached(result.data)
    }
  },[result.data,result.expired,result.status,scope])
  useEffect(()=>{
    if (result.data?.date===offlineEntry?.plan.date && result.data &&
      (!result.data.published || result.data.points.length===0)) {
      clearOfflineCourierRoute()
      setOfflineEntry(null)
      setOfflineMessage('')
    }
  },[result.data,offlineEntry])
  const plan=!(result.expired||result.status===403)&&[result.data,cached].find(item=>item?.date===day)
  async function saveOffline() {
    const controller=new AbortController()
    offlineSave.current=controller
    setSavingOffline(true);setOfflineMessage('')
    try {
      setOfflineEntry(await saveOfflineCourierRoute(user,result.data,controller.signal))
      setOfflineMessage('Маршрут сохранён на этом устройстве на 12 часов.')
    } catch (failure) { if (!controller.signal.aborted) setOfflineMessage(failure.message) }
    finally { setSavingOffline(false) }
  }
  async function submit(data,requestId=crypto.randomUUID()) {
    const request={data,requestId}
    storeCourierAction(scope,request)
    setRetry(request)
    setBusy(true);setProblem('')
    try {
      await api('courier-action',{}, {data,csrf,requestId})
      storeCourierAction(scope,null);setRetry(null);result.refresh()
    } catch (failure) {
      if (!failure.status||failure.status===401||failure.status===429||failure.status>=500) {
        setProblem('Отметка не подтверждена сервером. Повторите отправку после восстановления связи.')
      } else {
        storeCourierAction(scope,null);setRetry(null);setProblem(failure.message)
      }
    } finally { setBusy(false) }
  }
  return <><Heading title="Мой маршрут">
    <Button variant="outline" onClick={result.refresh}><RefreshCw />Обновить</Button>
    {result.data?.date===day&&result.data.published&&result.data.points.length>0&&<Button asChild variant="outline">
      <a href={routeSheet(result.data)}><Download />PDF маршрута</a></Button>}
    {result.data?.date===day&&result.data.published&&result.data.points.length>0&&
      <Button variant="outline" disabled={savingOffline} onClick={saveOffline}>Сохранить для работы без сети</Button>}
    {offlineEntry&&<Button variant="ghost" disabled={savingOffline} onClick={()=>{
      clearOfflineCourierRoute();setOfflineEntry(null);setOfflineMessage('Сохранённый маршрут удалён.')
    }}>Удалить сохранённый маршрут</Button>}
  </Heading>
    {offlineMessage&&<p role="status" className="mb-3 text-sm text-muted-foreground">{offlineMessage}</p>}
    <div className="mb-4 max-w-xs no-print"><Field label="Дата маршрута" type="date" value={day} onChange={event=>setDay(event.target.value)} /></div>
    {result.error&&plan&&<p role="status" className="mb-3 text-sm text-muted-foreground">Показан последний сохранённый маршрут.</p>}
    <Problem>{problem}</Problem>
    {retry&&!busy&&<div className="mb-3 space-y-2">
      {!problem&&<p role="status" className="text-sm text-muted-foreground">Осталась неподтверждённая отметка по визиту.</p>}
      <Button onClick={()=>submit(retry.data,retry.requestId)}>Повторить отправку отметки</Button>
    </div>}
    {plan?<CourierStopList points={plan.points} disabled={busy||Boolean(retry)} submit={submit} />:
      <Result state={result}>{()=>null}</Result>}
  </>
}

function CourierStopList({ points,disabled,submit,readOnly=false }) {
  const stops=courierStops(points)
  return <div className="grid gap-3 sm:grid-cols-2">
    {stops.length?stops.map((stop,index)=><CourierStop key={stop[0].id} stop={stop} index={index}
      disabled={disabled} submit={submit} readOnly={readOnly} />):
      <section className="panel sm:col-span-2"><Empty title="На эту дату нет опубликованных визитов" /></section>}
  </div>
}

function CourierStop({ stop,index,disabled,submit,readOnly }) {
  const first=stop[0]
  if (stop.length===1) return <Card className="shadow-none">
    <CardHeader><CardTitle>{index+1}. {visitTitle(first)} · {first.clinic}</CardTitle></CardHeader>
    <CardContent><CourierPoint point={first} disabled={disabled} submit={submit} readOnly={readOnly} /></CardContent>
  </Card>
  const mark=!readOnly&&['arrive','depart'].map(step=>[step,stop.find(point=>point.actions.includes(step))]).find(([,point])=>point)
  return <Card className="shadow-none">
    <CardHeader>
      <CardTitle>{index+1}. Совмещённый визит · {first.clinic}</CardTitle>
      <p className="text-sm">{first.address}</p>
      <p className="text-sm text-muted-foreground">{first.route_stop_from.slice(0,5)}–{first.route_stop_to.slice(0,5)}</p>
      {first.eta_seconds!=null&&<p className="text-sm text-muted-foreground">Ожидаемое прибытие {routeEta(first.eta_seconds)}</p>}
    </CardHeader>
    <CardContent className="space-y-3">
      <div className="flex flex-wrap gap-2">
        <Button asChild size="sm" variant="outline"><a href={'https://yandex.ru/maps/?text='+encodeURIComponent(first.address)}
          target="_blank" rel="noreferrer"><ExternalLink />На карте</a></Button>
        {mark&&<Button size="sm" disabled={disabled} onClick={()=>submit({
          id:mark[1].id,step:mark[0],route_stop_id:first.route_stop_id,
        })}>{steps[mark[0]]}</Button>}
      </div>
      {stop.map(point=><section key={point.id} className="space-y-2 rounded-lg border p-3" aria-label={visitTitle(point)}>
        <h3 className="font-medium">{visitTitle(point)}{point.order_number?' · заказ № '+point.order_number:''}</h3>
        <CourierPoint point={point} disabled={disabled} submit={submit} readOnly={readOnly} grouped />
      </section>)}
    </CardContent>
  </Card>
}

function CourierPoint({ point,disabled,submit,readOnly,grouped=false }) {
  const [explaining,setExplaining]=useState(false)
  const [delaying,setDelaying]=useState(false)
  const [handoff,setHandoff]=useState('')
  const phone=point.contact.match(/\+?\d[\d ()-]{7,}\d/)?.[0].replace(/[^+\d]/g,'')
  const map='https://yandex.ru/maps/?text='+encodeURIComponent(point.address)
  const actions=(point.actions??[]).filter(step=>!grouped||!['depart','arrive'].includes(step))
  const payload={id:point.id,route_stop_id:point.route_stop_id??null}
  const candidates=(point.shipments??[]).filter(item=>point.kind==='pickup'
    ?['origin','unknown'].includes(item.state):item.state==='courier')
  function perform(step) {
    if (step==='problem') setExplaining(true)
    else if (step==='delay') setDelaying(true)
    else if (['collect','deliver'].includes(step)&&(point.receipt_required||(point.shipments?.length??0)>1)) setHandoff(step)
    else submit({...payload,step})
  }
  return <div className="space-y-3">
      <p className="text-sm text-muted-foreground">{visitTime(point)} · {pointStatus(point)}</p>
      {!grouped&&point.eta_seconds!=null&&<p className="text-sm text-muted-foreground">Ожидаемое прибытие {routeEta(point.eta_seconds)}</p>}
      {!grouped&&<p>{point.address}</p>}<p className="text-sm">{point.contact}</p>
      <ShipmentList items={point.shipments} kind={point.kind} />
      {point.strict_handoff&&point.kind!=='pickup'&&point.status==='scheduled'&&
        point.shipments?.some(s=>['origin','unknown'].includes(s.state))&&
        <p className="text-sm font-medium">Ожидаем подтверждения погрузки в лаборатории</p>}
      {point.comment&&<p className="whitespace-pre-line text-sm text-muted-foreground">{point.comment}</p>}
      <div className="flex flex-wrap gap-2">
        {!grouped&&<Button asChild size="sm" variant="outline"><a href={map} target="_blank" rel="noreferrer"><ExternalLink />На карте</a></Button>}
        {phone&&<Button asChild size="sm" variant="outline"><a href={'tel:'+phone}><Phone />Позвонить</a></Button>}
      </div>
      {!readOnly&&<div className="flex flex-wrap gap-2">
        {actions.map(step=><Button size="sm" key={step} disabled={disabled} variant={['problem','delay'].includes(step)?'outline':'default'}
          onClick={()=>perform(step)}>{steps[step]}</Button>)}
      </div>}
      {handoff&&actions.includes(handoff)&&<form className="space-y-2" onSubmit={event=>{
        event.preventDefault()
        const form=new FormData(event.currentTarget)
        submit({...payload,step:handoff,shipment_ids:form.getAll('shipment_id'),
          ...(point.receipt_required&&{recipient:form.get('recipient')})})
        setHandoff('')
      }}>
        <ShipmentChoices items={candidates} />
        {point.receipt_required&&<Field name="recipient" label="Получатель" maxLength={140} required />}
        <Button size="sm" type="submit" disabled={disabled}>Подтвердить передачу</Button>
      </form>}
      {explaining&&actions.includes('problem')&&<form className="space-y-2" onSubmit={event=>{
        event.preventDefault()
        submit({...payload,step:'problem',...fields(event.currentTarget)})
        setExplaining(false)
      }}>
        <Field label="Причина проблемы" name="note" maxLength={500} required />
        <Button size="sm" type="submit" disabled={disabled}>Отправить</Button>
      </form>}
      {delaying&&actions.includes('delay')&&<form className="space-y-2" onSubmit={event=>{
        event.preventDefault()
        submit({...payload,step:'delay',...fields(event.currentTarget)})
        setDelaying(false)
      }}>
        <Field label="Ожидаемая задержка, мин." name="minutes" type="number" min={1} max={240} required />
        <Button size="sm" type="submit" disabled={disabled}>Отправить задержку</Button>
      </form>}
  </div>
}
