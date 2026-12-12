import { useEffect, useRef, useState } from 'react'
import { ArrowDown, ArrowUp, Download, ExternalLink, Phone, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { api, useMutation, useQuery } from './api'
import { clearOfflineCourierRoute, readOfflineCourierRoute, saveOfflineCourierRoute } from './courier-offline'
import { Choice, Empty, Field, Heading, Problem, Result, date, fields } from './ui'

const today=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Yekaterinburg'}).format(new Date())
const kinds={pickup:'Забор',delivery:'Доставка',return:'Возврат'}
const states={scheduled:'Запланирован',on_way:'В пути',picked_up:'Забрано · ожидает приёмки',
  completed:'Выполнен',failed:'Проблема на точке'}
const steps={depart:'В путь',arrive:'На месте',collect:'Забрал',deliver:'Передал',problem:'Сообщить о проблеме'}
const visitTime=point=>point.window_from.slice(0,5)+'–'+point.window_to.slice(0,5)
const pointStatus=point=>point.status==='on_way'&&point.arrived_at?'На месте':states[point.status]
const routeSheet=(plan,extra={})=>'/api.php?'+new URLSearchParams({action:'courier-route-pdf',date:plan.date,...extra})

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
  return <><Heading title="Маршруты курьеров" back="#/logistics">
    <Button variant="outline" asChild><a href="#/logistics/couriers">Курьеры</a></Button>
  </Heading>
    <Result state={people}>{staff=>staff.length?<>
      <div className="mb-4 grid max-w-xl gap-3 sm:grid-cols-2 no-print">
        <Choice label="Курьер" value={courier} onValueChange={setCourier} options={staff.map(person=>[person.id,person.name])} />
        <Field label="Дата маршрута" type="date" value={day} onChange={event=>setDay(event.target.value)} />
      </div>
      {courier&&day&&<PlanningDay key={courier+day} courier={courier} day={day} csrf={csrf} />}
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
  function move(index,offset) {
    const neighbor=index+offset
    if (points[index]?.status!=='scheduled'||points[neighbor]?.status!=='scheduled') return
    setPoints(list=>list.map((point,i)=>i===index?list[neighbor]:i===neighbor?list[index]:point))
  }
  const unpublished=points.some(point=>!point.route_position)
  const edited=points.some((point,i)=>point.id!==plan.points[i].id)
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
            points:points.map(point=>point.id)},refresh)
        }}>Опубликовать маршрут</Button>
      </div>
    </div>
    <Problem>{mutation.error}</Problem>
    {plan.versions?.length>0&&<details className="border-b px-4 py-3 text-sm">
      <summary className="cursor-pointer font-medium">Опубликованные версии</summary>
      <ul className="mt-2 flex flex-wrap gap-2">{plan.versions.map(version=><li key={version.revision}>
        <Button size="sm" variant="outline" asChild><a href={routeSheet(plan,{courier:plan.courier.id,version:version.revision})}>
          <Download />Версия {version.revision} · {date(version.created_at,true)}</a></Button>
      </li>)}</ul>
    </details>}
    {points.length?<ol className="divide-y">{points.map((point,index)=><li className="flex flex-wrap items-center justify-between gap-3 p-4" key={point.id}>
      <div className="space-y-1">
        <a className="table-link font-medium" href={'#/logistics/'+point.id}>{index+1}. {point.clinic} · {kinds[point.kind]}</a>
        <p className="text-sm">{point.address}</p>
        <p className="text-sm text-muted-foreground">{visitTime(point)} · {point.contact} · {pointStatus(point)}</p>
        {point.last_event_at&&<p className="text-xs text-muted-foreground">Последняя отметка {date(point.last_event_at,true)}</p>}
      </div>
      <div className="flex gap-2 no-print">
        {[-1,1].map(offset=><Button type="button" variant="outline" size="icon-sm" key={offset}
          aria-label={(offset===-1?'Выше':'Ниже')+' · '+point.clinic}
          disabled={point.status!=='scheduled'||points[index+offset]?.status!=='scheduled'} onClick={()=>move(index,offset)}>
          {offset===-1?<ArrowUp />:<ArrowDown />}
        </Button>)}
      </div>
    </li>)}</ol>:<Empty title="На эту дату нет назначенных визитов" />}
  </section>
}

const storagePrefix=user=>'dental-courier:'+user.id+':'
function readLocal(key) {
  try {
    const saved=JSON.parse(sessionStorage.getItem(key))
    if (saved&&Date.now()-saved.savedAt<12*60*60*1000) return saved.data
  } catch { /* The route still works when storage is disabled. */ }
  return null
}
function writeLocal(key,data) {
  try {
    if (data) sessionStorage.setItem(key,JSON.stringify({data,savedAt:Date.now()}))
    else sessionStorage.removeItem(key)
  } catch { /* The route still works when storage is disabled. */ }
}
export function clearCourierStorage(user) {
  const prefix=storagePrefix(user)
  writeLocal(prefix+'route',null)
  writeLocal(prefix+'action',null)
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
      <div className="grid gap-3 sm:grid-cols-2">{entry.plan.points.map((point,index)=>
        <CourierPoint key={point.id} point={point} index={index} readOnly />)}</div>
    </>}
  </main>
}

export function CourierWorkspace({ user,csrf,initialDay }) {
  const [day,setDay]=useState(()=>initialDay||today())
  const scope=storagePrefix(user)
  const [cached,setCached]=useState(()=>readLocal(scope+'route'))
  const [retry,setRetry]=useState(()=>readLocal(scope+'action'))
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
      clearCourierStorage(user)
      setCached(null);setRetry(null);setOfflineEntry(null)
    } else if (result.data) {
      writeLocal(scope+'route',result.data)
      setCached(result.data)
    }
  },[result.data,result.expired,result.status,scope,user])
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
    setBusy(true);setProblem('')
    try {
      await api('courier-action',{}, {data,csrf,requestId})
      writeLocal(scope+'action',null);setRetry(null);result.refresh()
    } catch (failure) {
      if (!failure.status||failure.status>=500) {
        const request={data,requestId}
        writeLocal(scope+'action',request);setRetry(request)
        setProblem('Отметка не подтверждена сервером. Повторите отправку после восстановления связи.')
      } else {
        writeLocal(scope+'action',null);setRetry(null);setProblem(failure.message)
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
    {retry&&<Button className="mb-3" disabled={busy} onClick={()=>submit(retry.data,retry.requestId)}>Повторить отправку отметки</Button>}
    {plan?<div className="grid gap-3 sm:grid-cols-2">
      {plan.points.length?plan.points.map((point,index)=><CourierPoint key={point.id} index={index} point={point}
        disabled={busy||Boolean(retry)} submit={submit} />):
        <section className="panel sm:col-span-2"><Empty title="На эту дату нет опубликованных визитов" /></section>}
    </div>:<Result state={result}>{()=>null}</Result>}
  </>
}

function CourierPoint({ point,index,disabled,submit,readOnly=false }) {
  const [explaining,setExplaining]=useState(false)
  const phone=point.contact.match(/\+?\d[\d ()-]{7,}\d/)?.[0].replace(/[^+\d]/g,'')
  const map='https://yandex.ru/maps/?text='+encodeURIComponent(point.address)
  return <Card className="shadow-none">
    <CardHeader><CardTitle>{point.route_position??index+1}. {kinds[point.kind]} · {point.clinic}</CardTitle>
      <p className="text-sm text-muted-foreground">{visitTime(point)} · {pointStatus(point)}</p></CardHeader>
    <CardContent className="space-y-3">
      <p>{point.address}</p><p className="text-sm">{point.contact}</p>
      {point.comment&&<p className="whitespace-pre-line text-sm text-muted-foreground">{point.comment}</p>}
      <div className="flex flex-wrap gap-2">
        <Button asChild size="sm" variant="outline"><a href={map} target="_blank" rel="noreferrer"><ExternalLink />На карте</a></Button>
        {phone&&<Button asChild size="sm" variant="outline"><a href={'tel:'+phone}><Phone />Позвонить</a></Button>}
      </div>
      {!readOnly&&<div className="flex flex-wrap gap-2">
        {point.actions.map(step=><Button size="sm" key={step} disabled={disabled} variant={step==='problem'?'outline':'default'}
          onClick={()=>step==='problem'?setExplaining(true):submit({id:point.id,step})}>{steps[step]}</Button>)}
      </div>}
      {explaining&&point.actions.includes('problem')&&<form className="space-y-2" onSubmit={event=>{
        event.preventDefault()
        submit({id:point.id,step:'problem',...fields(event.currentTarget)})
        setExplaining(false)
      }}>
        <Field label="Причина проблемы" name="note" maxLength={500} required />
        <Button size="sm" type="submit" disabled={disabled}>Отправить</Button>
      </form>}
    </CardContent>
  </Card>
}
