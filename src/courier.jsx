import { labDay } from './lab-time'
import { lazy, useEffect, useRef, useState } from 'react'
import { ArrowDown, ArrowUp, Download, Phone, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { api, useMutation, useQuery } from './api'
import { enqueueMark, localPoints, observeMarks, pendingMarks, removeMark, sendPending, writeMark } from './courier-queue'
import { CourierReviews } from './courier-reviews'
import { clearOfflineCourierRoute, readOfflineCourierRoute, saveOfflineCourierRoute, refreshOfflineRoute } from './courier-offline'
import { DeleteButton, Choice, Empty, Field, Heading, Problem, Result, date, fields } from './ui'
import { ShipmentChoices, ShipmentList } from './logistics-shipments'
import { ReportIncident } from './shipment-incidents'
import { routeEta, RoutingInputs } from './routing-inputs'
import { LoadSummary, StopLoad, manualLoad } from './route-load'
import { NavigationLink, RouteOverview } from './route-overview'
import { RoutePickup } from './route-pickup'
import { LogisticsSwitch, VisitToolbar, useVisitSearch } from './visit-tools'
import { supplyMatch } from './supply-search'

const VisitRegister=lazy(()=>import('./logistics').then(page=>({default:page.VisitRegister})))
const today=()=>labDay(new Date())
const kinds={pickup:'Забор',delivery:'Доставка',return:'Возврат'}
const visitTitle=point=>point.fitting_id?(point.kind==='pickup'?'Возврат с примерки':'На примерку'):kinds[point.kind]
const states={scheduled:'Запланирован',on_way:'В пути',picked_up:'Забрано · ожидает приёмки',
  completed:'Выполнен',failed:'Проблема на точке'}
const steps={depart:'В путь',arrive:'На месте',collect:'Забрал',deliver:'Передал',delay:'Сообщить о задержке',problem:'Сообщить о проблеме',incident:'Инцидент с местом'}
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

export function CourierPlanner({ csrf,initialDay,showInputs=false,dispatcher=false,initialCourier }) {
  const people=useQuery('couriers')
  const [courier,setCourier]=useState(()=>/^[a-f0-9-]{36}$/.test(initialCourier)?initialCourier:'')
  const [day,setDay]=useState(()=>/^\d{4}-\d{2}-\d{2}$/.test(initialDay)?initialDay:today())
  const [inputs,setInputs]=useState(showInputs)
  const [publication,setPublication]=useState(0)
  return <><Heading title={dispatcher?'Рейсы':'Маршруты курьеров'}>
    {!dispatcher&&<LogisticsSwitch active="routes"/>}
  </Heading>
    {!dispatcher&&<CourierReviews csrf={csrf} />}
    <Result state={people}>{staff=><>
      {!staff.length&&<p className="mb-4 text-sm">{dispatcher?'Нет активных курьеров. Попросите владельца пригласить сотрудника.':'Сначала пригласите курьера'}</p>}
      <div className="mb-4 flex flex-wrap items-end gap-3 no-print">
        <div className="grid w-full max-w-xl gap-3 sm:grid-cols-2">
          <Choice label="Курьер" value={courier||'all'} onValueChange={value=>setCourier(value==='all'?'':value)}
            options={ [['all','Все курьеры'],...staff.map(person=>[person.id,person.name])] } />
          <Field label="Дата маршрута" type="date" value={day} onChange={event=>setDay(event.target.value)} />
        </div>
        <div className="ml-auto flex flex-wrap items-center justify-end gap-2">
          <Button variant="outline" onClick={()=>setInputs(value=>!value)} aria-expanded={inputs}>Данные для расчёта</Button>
          {!dispatcher&&<Button variant="outline" asChild><a href="#/logistics/couriers">Курьеры</a></Button>}
        </div>
      </div>
      {!dispatcher&&!courier&&day&&!inputs&&<VisitRegister day={day} key={day}
        couriers={staff} onChoose={setCourier}/>}
      {courier&&day&&<PlanningDay key={courier+day+publication} courier={courier} day={day} csrf={csrf}
        changed={()=>setPublication(value=>value+1)} showInputs={()=>{
          setInputs(true)
          requestAnimationFrame(()=>document.getElementById('route-settings')?.scrollIntoView({block:'start'}))
        }}/>}
      {inputs&&day&&<div id="route-settings" className="mt-4"><RoutingInputs key={day+courier+publication} day={day} courier={courier} csrf={csrf} dispatcher={dispatcher} staff={staff}
        onPublished={()=>setPublication(value=>value+1)} showDay={()=>setCourier('')} /></div>}
    </>}</Result>
  </>
}

function PlanningDay({ courier,day,csrf,changed,showInputs }) {
  const result=useQuery('courier-route',{courier,date:day,suggest:'1'})
  return <Result state={result}>{plan=><PlannerRows key={plan.validator} plan={plan} csrf={csrf} refresh={result.refresh}
    changed={changed} showInputs={showInputs}/>}</Result>
}

function PlannerRows({ plan,csrf,refresh,changed,showInputs }) {
  const mutation=useMutation(csrf)
  const draft=plan.suggestion
  const staged=plan.points.some(point=>!point.route_position)
  const byId=new Map(plan.points.map(p=>[p.id,p]))
  const suggested=draft?.points?.map(id=>byId.get(id))
  const auto=!!(staged&&plan.published&&suggested)
  const [preview,setPreview]=useState(auto)
  const [points,setPoints]=useState(auto?suggested:plan.points)
  const persisted=courierStops(plan.points).filter(group=>group.length>1)
  const frozen=persisted.filter(group=>group.some(point=>point.status!=='scheduled')).map(group=>group.map(point=>point.id))
  const planned=persisted.filter(group=>group.every(point=>point.status==='scheduled')).map(group=>group.map(point=>point.id))
  const [groups,setGroups]=useState(auto?draft.groups:planned)
  const routeStops=courierStops(points,[...frozen,...groups])
  const load=plan.load?manualLoad(plan.load,routeStops):null
  const search=useVisitSearch()
  const matches=supplyMatch(search.query)
  const {kind,status}=search.filters
  // Keep the entire stop together, with its published sequence number.
  const visibleStops=routeStops.map((stop,index)=>({stop,index})).filter(({stop})=>
    stop.some(point=>(!kind||kind===point.kind)&&(!status||status===point.status)&&
      matches(point.clinic,point.address,point.contact,point.id.slice(0,8),point.order_number,visitTitle(point))))
  function canMove(index,offset) {
    return routeStops[index]?.every(point=>point.status==='scheduled')&&
      routeStops[index+offset]?.every(point=>point.status==='scheduled')
  }
  function move(index,offset) {
    if (!canMove(index,offset)) return
    setPreview(false)
    const neighbor=index+offset
    setPoints(routeStops.map((stop,i)=>i===index?routeStops[neighbor]:i===neighbor?routeStops[index]:stop).flat())
  }
  function applySuggestions() {
    setPreview(false)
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
        <RoutePickup plan={plan} csrf={csrf} disabled={mutation.pending||(edited&&!preview)} done={changed}/>
        <Button type="button" variant="outline" onClick={refresh}><RefreshCw />Обновить</Button>
        {plan.published&&plan.points.some(point=>point.route_position)&&<Button asChild variant="outline">
          <a href={routeSheet(plan,{courier:plan.courier.id})}><Download />PDF маршрута</a></Button>}
        <Button type="button" disabled={!points.length||points.length>100||mutation.pending||!!load?.issue||(!unpublished&&!edited)} onClick={()=>{
          mutation.send('courier-publish',{courier:plan.courier.id,date:plan.date,validator:plan.validator,
            points:points.map(point=>point.id),groups,...(preview&&{suggestion:draft.fingerprint})},changed)
        }}>Опубликовать маршрут</Button>
      </div>
    </div>
    <Problem>{mutation.error}</Problem>
    {draft&&plan.points.some(p=>p.status==='scheduled')&&<div className="flex flex-wrap items-center justify-between gap-3 border-b p-4 text-sm">
      {draft.issue?<><div className="max-w-2xl" role="status">
        <strong>{staged?'Новые точки ещё не опубликованы. ':''}</strong>{draft.issue}</div>
        <Button type="button" variant="outline" onClick={showInputs}>Уточнить данные</Button></>:
        preview?<><div role="status" className="space-y-1">
          <strong>Предложенный маршрут · финиш около {routeEta(draft.finish)}</strong>
          <p>{draft.start.in_transit?'Продолжение от текущей остановки. ':''}
            {draft.pace.samples>=3?'Время по недавним поездкам курьеров.':'Время примерное, по расстоянию без данных о пробках.'}</p>
          <p className="text-muted-foreground">Курьер увидит новый порядок после публикации.</p>
        </div><Button type="button" variant="outline" onClick={()=>{setPreview(false);setPoints(plan.points);setGroups(planned)}}>Вернуть порядок</Button></>:
        <><span>{staged?'Есть неопубликованные точки. ':''}Можно пересчитать оставшиеся остановки.</span>
          <Button type="button" variant="outline" onClick={()=>{setPreview(true);setPoints(suggested);setGroups(draft.groups)}}>Предложить порядок</Button></>}
    </div>}
    <RouteOverview stops={routeStops}/>
    {!!points.length&&load&&<div className="px-4 pt-3"><LoadSummary profile={load} showIssue/></div>}
    {(plan.stop_suggestions?.length>0||groups.length>0)&&<div className="space-y-2 border-b px-4 py-3 text-sm">
      {plan.stop_suggestions?.length>0&&<ul className="space-y-1">
        {plan.stop_suggestions.map(suggestion=><li key={suggestion.ids[0]}>
          {suggestion.address} · {suggestion.window.map(value=>value.slice(0,5)).join('–')} · заявок {suggestion.ids.length}
        </li>)}
      </ul>}
      <div className="flex flex-wrap gap-2">
        {plan.stop_suggestions?.length>0&&<Button size="sm" variant="outline" onClick={applySuggestions}>Совместить предложенные визиты</Button>}
        {groups.length>0&&<Button size="sm" variant="ghost" onClick={()=>{setPreview(false);setGroups([])}}>Разъединить запланированные визиты</Button>}
      </div>
    </div>}
    {plan.versions?.length>0&&<details className="border-b px-4 py-3 text-sm">
      <summary className="cursor-pointer font-medium">Опубликованные версии</summary>
      <ul className="mt-2 flex flex-wrap gap-2">{plan.versions.map(version=><li key={version.revision}>
        <Button size="sm" variant="outline" asChild><a href={routeSheet(plan,{courier:plan.courier.id,version:version.revision})}>
          <Download />Версия {version.revision} · {date(version.created_at,true)}</a></Button>
      </li>)}</ul>
    </details>}
    {!!points.length&&<VisitToolbar search={search} mode="stops"/>}
    {search.active&&<div className="border-y px-5 py-2 text-sm text-muted-foreground" role="status">
      Остановок показано {visibleStops.length} из {routeStops.length}. Карта и публикация включают весь маршрут.
    </div>}
    {visibleStops.length?<ol className="divide-y">{visibleStops.map(({stop,index})=>
      <li id={'route-stop-'+(index+1)} className="flex flex-wrap items-start justify-between gap-3 p-4" key={stop[0].id}>
        <div className="space-y-2">
          {stop.length>1&&<div><h3 className="font-medium">{index+1}. Совмещённый визит</h3><p className="text-sm">{stop[0].address}</p></div>}
          {stop.map(point=><div key={point.id} className="space-y-1">
            <a className="table-link font-medium" href={'#/logistics/'+point.id}>
              {stop.length===1&&(index+1)+'. '}{point.clinic} · {visitTitle(point)}</a>
            {!point.route_position&&<span className="ml-2 text-sm text-primary">Новая точка</span>}
            {preview&&draft.times[point.id]!=null&&<p className="text-sm font-medium">Ориентировочно {routeEta(draft.times[point.id])}</p>}
            {stop.length===1&&<p className="text-sm">{point.address}</p>}
            {point.branch_check&&<p className="text-sm font-medium text-amber-800">Сверьте филиал в заявке до выезда</p>}
            <p className="text-sm text-muted-foreground">{visitTime(point)} · {point.contact} · {pointStatus(point)}</p>
            {point.last_event_at&&<p className="text-xs text-muted-foreground">Последняя отметка {date(point.last_event_at,true)}</p>}
          </div>)}
          <StopLoad row={load?.stops[index]} capacity={load?.capacity}/>
        </div>
        <div className="flex gap-2 no-print">
          {[-1,1].map(offset=><Button type="button" variant="outline" size="icon-sm" key={offset}
            aria-label={(offset===-1?'Выше':'Ниже')+' · '+stop[0].clinic}
            disabled={search.active||!canMove(index,offset)} title={search.active?'Для перемещения сбросьте поиск и фильтры':undefined} onClick={()=>move(index,offset)}>
            {offset===-1?<ArrowUp />:<ArrowDown />}
          </Button>)}
        </div>
      </li>)}</ol>:<Empty title={search.active?"Остановки не найдены":"На эту дату нет назначенных визитов"} />}
  </section>
}

const storagePrefix=user=>'dental-courier:'+user.id+':'
function migratePreviousMark(id) {
  const key=storagePrefix({id})+'action'
  try {
    for (const storage of [localStorage,sessionStorage]) {
      const row=JSON.parse(storage.getItem(key))
      if (row?.data?.requestId&&row.data.data?.id) {
        writeMark(id,{...row.data,sequence:row.savedAt})
        storage.removeItem(key)
      }
    }
  } catch { /* Leave an unreadable or unsaved entry intact. */ }
}

export function clearCourierStorage(user) {
  // Clear the visible plan. Unconfirmed records remain isolated by courier
  // account and cannot be submitted from the next login's workspace.
  migratePreviousMark(user.id)
  try { sessionStorage.removeItem(storagePrefix(user)+'route') } catch { /* storage disabled */ }
  clearOfflineCourierRoute()
}

function useCourierQueue(id,csrf,refresh) {
  const [rows,setRows]=useState(()=>pendingMarks(id))
  const [busy,setBusy]=useState(false)
  const [message,setMessage]=useState('')
  const [problem,setProblem]=useState('')
  const lock=useRef(false)
  const refreshRef=useRef(refresh)
  refreshRef.current=refresh
  async function send(freshKey) {
    if (lock.current||!csrf||!navigator.onLine||!pendingMarks(id).some(r=>!r.blocked)) return
    lock.current=true
    setBusy(true);setProblem('')
    try {
      const {received,reviews,problem}=await sendPending(id,csrf,api,freshKey)
      if (received||reviews) {
        setMessage([received?'Подтверждено сервером · '+received:'',reviews?'Передано владельцу на разбор · '+reviews:''].filter(Boolean).join('. '))
        refreshRef.current()
      }
      setProblem(problem)
    } catch (e) {setProblem(e.message)}
    finally {lock.current=false;setBusy(false)}
  }
  useEffect(()=>{
    migratePreviousMark(id)
    const stop=observeMarks(id,setRows)
    const online=()=>{if (csrf) send();refreshRef.current()}
    window.addEventListener('online',online)
    if (csrf) send()
    return ()=>{stop();window.removeEventListener('online',online)}
  },[id,csrf])
  function submit(plan,data) {
    if (lock.current) return
    setMessage('');setProblem('')
    try {
      const row=enqueueMark(id,plan,data)
      send(row.requestId)
      return true
    } catch(e) {setProblem(e.message)}
  }
  const blocked=rows.filter(r=>r.blocked)
  const banner=<div className="mb-3 space-y-2 text-sm" aria-live="polite">
    {message&&<p role="status">{message}</p>}
    <Problem>{problem}</Problem>
    {rows.length>blocked.length&&<div className="flex flex-wrap items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-950">
      <span>{busy?'Сверка с сервером':'Ожидает отправки'} · {rows.length-blocked.length}</span>
      {csrf&&!busy&&<Button variant="outline" size="sm" onClick={()=>send()}>Повторить отправку отметки</Button>}
    </div>}
    {blocked.map(row=><div key={row.requestId} className="space-y-2 rounded-lg border p-3">
      <strong>Нужна сверка · {steps[row.data.step]} · {row.data.id.slice(0,8)}</strong>
      <p>{row.blocked}</p>
      {csrf&&<Button variant="outline" size="sm" onClick={()=>{
        if (window.confirm('Фактическая передача уже сверена с лабораторией? Удалится только местная запись.'))
          removeMark(id,row.requestId)
      }}>Сверено с лабораторией</Button>}
    </div>)}
  </div>
  return {rows,busy,banner,submit}
}

function SavedAt({entry}) {
  return <p className="mb-3 text-sm text-muted-foreground">Сохранённый маршрут на {date(entry.plan.date)}
    {entry.plan.published&&<> · версия {entry.plan.published.revision} · обновлён {date(new Date(entry.plan.synced_at).toISOString(),true)}</>}</p>
}

export function OfflineCourierWorkspace({ entry, reconnect }) {
  const [expired,setExpired]=useState(false)
  const queue=useCourierQueue(entry.userId,null,reconnect)
  useEffect(()=>{
    const timer=setTimeout(()=>{clearOfflineCourierRoute();setExpired(true)},Math.max(0,entry.expiresAt-Date.now()))
    return ()=>clearTimeout(timer)
  },[entry.expiresAt])
  return <main className="workspace-content mx-auto">
    <Heading title="Мой маршрут"><Button variant="outline" onClick={reconnect}><RefreshCw />Подключиться</Button></Heading>
    {queue.banner}
    {expired?<p role="status">Срок хранения маршрута истёк. Подключитесь к сети.</p>:<>
      <SavedAt entry={entry} />
      <p className="mb-4 text-sm">Без сети. Очередь останется на устройстве до сверки с лабораторией.</p>
      <CourierStopList points={localPoints(entry.plan,queue.rows)} readOnly={!entry.plan.synced_at}
        submit={data=>queue.submit(entry.plan,data)} />
    </>}
  </main>
}

export function CourierWorkspace({ user,csrf,initialDay }) {
  const [offlineEntry,setOfflineEntry]=useState(readOfflineCourierRoute)
  const [day,setDay]=useState(()=>initialDay||offlineEntry?.plan.date||today())
  const [cached,setCached]=useState(()=>offlineEntry?.plan)
  const [savingOffline,setSavingOffline]=useState(false)
  const [offlineMessage,setOfflineMessage]=useState('')
  const offlineSave=useRef(null)
  const result=useQuery('courier-route',{date:day||today()},60000)
  const queue=useCourierQueue(user.id,csrf,result.refresh)
  useEffect(()=>()=>offlineSave.current?.abort(),[])
  useEffect(()=>{
    if (result.expired||result.status===403) {
      offlineSave.current?.abort()
      clearOfflineCourierRoute()
      setCached(null);setOfflineEntry(null)
    } else if (result.data) {
      const plan=result.data
      setCached(plan)
      const saved=readOfflineCourierRoute()
      if (saved?.userId===user.id&&plan.date===saved.plan.date) {
        if (!plan.published||!plan.points.length) {
          clearOfflineCourierRoute();setOfflineEntry(null);setOfflineMessage('')
        } else {
          try {setOfflineEntry(refreshOfflineRoute(user,plan,saved.expiresAt))}
          catch {setOfflineMessage('Не удалось обновить сохранённую копию маршрута.')}
        }
      }
    }
  },[result.data,result.expired,result.status,user.id])
  useEffect(()=>{
    if (!offlineEntry) return
    const timeout=setTimeout(()=>{
      if (!readOfflineCourierRoute()) {
        setOfflineEntry(null);setOfflineMessage('Срок хранения копии истёк. Сохраните маршрут заново.')
      }
    },Math.max(0,offlineEntry.expiresAt-Date.now()))
    return ()=>clearTimeout(timeout)
  },[offlineEntry])
  const plan=!(result.expired||result.status===403)&&[result.data,cached,offlineEntry?.plan].find(item=>item?.date===day)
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
  const available=result.data?.date===day&&result.data.published&&result.data.points.length>0
  return <><Heading title="Мой маршрут">
    <Button variant="outline" onClick={result.refresh}><RefreshCw />Обновить</Button>
    {available&&<Button asChild variant="outline"><a href={routeSheet(result.data)}><Download />PDF маршрута</a></Button>}
    {available&&<Button variant="outline" disabled={savingOffline} onClick={saveOffline}>Сохранить для работы без сети</Button>}
    {offlineEntry&&<DeleteButton disabled={savingOffline} onClick={()=>{
      clearOfflineCourierRoute();setOfflineEntry(null);setOfflineMessage('Сохранённый маршрут удалён.')
    }}>Удалить сохранённый маршрут</DeleteButton>}
  </Heading>
    {offlineMessage&&<p role="status" className="mb-3 text-sm text-muted-foreground">{offlineMessage}</p>}
    <div className="mb-4 max-w-xs no-print"><Field label="Дата маршрута" type="date" value={day} onChange={event=>setDay(event.target.value)} /></div>
    {offlineEntry?.plan.date===day&&<SavedAt entry={offlineEntry}/>}
    {result.error&&plan&&<p role="status" className="mb-3 text-sm text-muted-foreground">Показан последний сохранённый маршрут.</p>}
    {queue.banner}
    {plan?.load?.capacity&&<p className="mb-3 text-sm font-medium">Мест у вас · {plan.load.carrying} из {plan.load.capacity}</p>}
    {plan?<CourierStopList points={localPoints(plan,queue.rows)} disabled={queue.busy||result.loading}
      submit={data=>queue.submit(plan,data)} />:<Result state={result}>{()=>null}</Result>}
  </>
}

function CourierStopList({ points,disabled,submit,readOnly=false }) {
  const stops=courierStops(points)
  return <><RouteOverview stops={stops} driver/><div className="grid gap-3 sm:grid-cols-2">
    {stops.length?stops.map((stop,index)=><CourierStop key={stop[0].id} stop={stop} index={index}
      disabled={disabled} submit={submit} readOnly={readOnly} />):
      <section className="panel sm:col-span-2"><Empty title="На эту дату нет опубликованных визитов" /></section>}
  </div></>
}

function CourierStop({ stop,index,disabled,submit,readOnly }) {
  const first=stop[0]
  if (stop.length===1) return <Card id={'route-stop-'+(index+1)} className="shadow-none">
    <CardHeader><CardTitle>{index+1}. {visitTitle(first)} · {first.clinic}</CardTitle></CardHeader>
    <CardContent><CourierPoint point={first} disabled={disabled} submit={submit} readOnly={readOnly} /></CardContent>
  </Card>
  const hold=stop.some(point=>point.branch_check)
  const mark=!hold&&!readOnly&&['arrive','depart'].map(step=>[step,stop.find(point=>point.actions?.includes(step))]).find(([,point])=>point)
  return <Card id={'route-stop-'+(index+1)} className="shadow-none">
    <CardHeader>
      <CardTitle>{index+1}. Совмещённый визит · {first.clinic}</CardTitle>
      <p className="text-sm">{first.address}</p>
      <p className="text-sm text-muted-foreground">{first.route_stop_from.slice(0,5)}–{first.route_stop_to.slice(0,5)}</p>
      {first.eta_seconds!=null&&<p className="text-sm text-muted-foreground">Ожидаемое прибытие {routeEta(first.eta_seconds)}</p>}
    </CardHeader>
    <CardContent className="space-y-3">
      <div className="flex flex-wrap gap-2">
        {!hold&&<NavigationLink point={stop.find(p=>p.status==='on_way')??stop.find(p=>p.status==='scheduled')??first}/>}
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
  const actions=(point.actions??[]).filter(step=>!grouped||!['depart','arrive'].includes(step))
  const payload={id:point.id,route_stop_id:point.route_stop_id??null}
  const candidates=(point.shipments??[]).filter(item=>!item.waiting&&!item.incident&&(point.kind==='pickup'
    ?['origin','unknown'].includes(item.state):item.state==='courier'||item.localDispatch))
  function perform(step) {
    if (step==='problem') setExplaining(true)
    else if (step==='delay') setDelaying(true)
    else if (['collect','deliver'].includes(step)&&(point.receipt_required||(point.shipments?.length??0)>1)) setHandoff(step)
    else if (['collect','deliver'].includes(step)) submit({...payload,step,shipment_ids:candidates.map(item=>item.id)})
    else submit({...payload,step})
  }
  return <div className="space-y-3">
      <p className="text-sm text-muted-foreground">{visitTime(point)} · {point.pending?.length?'На сервере · ':''}{pointStatus(point)}</p>
      {point.pending?.length>0&&<p className="text-sm font-medium text-amber-800">Ожидает отправки · {point.pending.map(step=>steps[step]).join(' → ')}</p>}
      {!grouped&&point.eta_seconds!=null&&<p className="text-sm text-muted-foreground">Ожидаемое прибытие {routeEta(point.eta_seconds)}</p>}
      {point.branch_check&&<p role="status" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
        Филиал изменился. До выезда или передачи свяжитесь с лабораторией и обновите маршрут.
      </p>}
      {!grouped&&<p>{point.address}</p>}<p className="text-sm">{point.contact}</p>
      <ShipmentList items={point.shipments} kind={point.kind} />
      {!readOnly&&<ReportIncident items={(point.shipments??[]).filter(item=>item.in_custody)} disabled={disabled}
        send={(body,clear)=>{if(submit({...payload,step:'incident',...body}))clear()}} />}
      {point.strict_handoff&&point.kind!=='pickup'&&point.status==='scheduled'&&
        point.shipments?.some(s=>['origin','unknown'].includes(s.state))&&
        <p className="text-sm font-medium">Ожидаем подтверждения погрузки в лаборатории</p>}
      {point.comment&&<p className="whitespace-pre-line text-sm text-muted-foreground">{point.comment}</p>}
      <div className="flex flex-wrap gap-2">
        {!grouped&&<NavigationLink point={point}/>}
        {phone&&!point.branch_check&&<Button asChild size="sm" variant="outline"><a href={'tel:'+phone}><Phone />Позвонить</a></Button>}
      </div>
      {!readOnly&&<div className="flex flex-wrap gap-2">
        {actions.map(step=><Button size="sm" key={step} disabled={disabled||(step==='deliver'&&(!candidates.length||
          (point.fitting_id&&point.shipments.some(s=>s.incident))))} variant={['problem','delay'].includes(step)?'outline':'default'}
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
        <Button size="sm" type="submit" disabled={disabled||candidates.length===0}>Подтвердить передачу</Button>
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
