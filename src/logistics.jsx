import { Truck, Plus, Eye, MapPin, Clock3, Package, MessageSquarePlus } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { HeadingStatus } from './heading-status'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { TableToolbar, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Textarea } from '@/components/ui/textarea'
import { useEffect, useState } from 'react'
import { LogisticsSwitch, VisitToolbar, useVisitSearch, visitKinds as kinds, visitStates } from './visit-tools'
import { useMutation, useRegisterQuery, useQuery } from './api'
import { BranchChoice } from './branches'
import { LinkPickup } from './sample-distribution'
import { PickupReceipts } from './pickup-receipts'
import { PickupReview } from './pickup-review'
import { PrintLabels, placeTag } from './labels'
import { ShipmentChoices, ShipmentFields, ShipmentHistory, ShipmentList } from './logistics-shipments'
import { ShipmentIncidents } from './shipment-incidents'
import { VisitRoutingInputs } from './routing-inputs'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, date, fields, managesClinics } from './ui'

const visitTitle=row=>row.fitting_id?(row.kind==='pickup'?'Возврат с примерки':'На примерку'):kinds[row.kind]
const states={...visitStates,rescheduled:'Перенесена',arrived:'Прибыл на точку',
  routing_delay:'Сообщил о задержке',branch_updated:'Обновлены данные визита',branch_confirmed:'Согласован прежний адрес'}
const statusNames={scheduled:'Назначить курьера',on_way:'Отправить в путь',picked_up:'Подтвердить забор',
  completed:'Подтвердить передачу',failed:'Отметить проблему',canceled:'Отменить'}
const showWindow = row => row.local_intake?'Принято без курьера':row.window_from.slice(0,5)+'–'+row.window_to.slice(0,5)
const visitStatus = row => <HeadingStatus tone={row.status==='completed'?'done':row.status==='failed'||row.status==='canceled'?'cancel':'active'}>
  {states[row.status]}
</HeadingStatus>
const pickupChannels={telegram:'Telegram',max:'MAX'}

function PickupBotSettings({ csrf }) {
  const settings=useQuery('pickup-bot-settings',{},10000)
  const mutation=useMutation(csrf)
  const [link,setLink]=useState(null)
  return <div className="space-y-3">
    <Problem>{mutation.error}</Problem>
    <Result state={settings}>{channels=><ul className="divide-y">
      {channels.map(({channel,enabled,linked})=><li key={channel} className="flex items-center justify-between gap-3 py-3">
        <div>
          <div className="font-medium">{pickupChannels[channel]}</div>
          <div className="text-sm text-muted-foreground">{linked?(enabled?'Привязан':'Привязан · недоступен'):enabled?'Доступен для подключения':'Бот пока недоступен'}</div>
        </div>
        {linked?<Button type="button" size="sm" variant="outline" disabled={mutation.pending}
          onClick={()=>mutation.send('pickup-bot-disconnect',{channel},()=>{setLink(null);settings.refresh()})}>
          Отключить
        </Button>:enabled&&<Button type="button" size="sm" disabled={mutation.pending}
          onClick={()=>mutation.send('pickup-bot-connect',{channel},response=>setLink({...response,channel}))}>
          Привязать
        </Button>}
      </li>)}
    </ul>}</Result>
    {link&&!settings.data?.some(item=>item.channel===link.channel&&item.linked)&&
      <div className="flex flex-wrap items-center gap-2 rounded-lg border p-3 text-sm">
      <Button asChild size="sm"><a href={link.url} target="_blank" rel="noreferrer">Открыть {pickupChannels[link.channel]}</a></Button>
      <p className="text-muted-foreground">Одноразовая ссылка действует {link.expires_minutes} минут.</p>
    </div>}
  </div>
}

function PickupBots({ csrf }) {
  return <Dialog>
    <DialogTrigger asChild><Button size="lg" variant="outline">Мессенджеры</Button></DialogTrigger>
    <DialogContent className="max-h-[92dvh] overflow-y-auto p-4 sm:p-6 max-lg:[&_button]:min-h-11 max-lg:[&_a]:min-h-11 [&>[data-slot=dialog-close]]:right-1 [&>[data-slot=dialog-close]]:top-1 [&>[data-slot=dialog-close]]:size-11">
      <DialogHeader className="pr-7 text-left">
        <DialogTitle>Вызов курьера из мессенджера</DialogTitle>
        <DialogDescription>После привязки отправьте боту /pickup. Перед подтверждением сверьте кабинет и филиал. Если ответ задержался, проверьте заявку в логистике Dental.</DialogDescription>
      </DialogHeader>
      <PickupBotSettings csrf={csrf} />
    </DialogContent>
  </Dialog>
}

export function Logistics({ user, params, csrf, inline=false }) {
  const order = params.get('order')
  const checkBranch=params.get('check_branch')
  const create = '#/logistics/new'+(order?'?order='+encodeURIComponent(order):'')
  const canCreate=inline||!user.clinic_doctor_id||user.standalone_pickup||order
  return <>
    {!inline && <Heading title="Логистика" description="Заборы и доставки по временным окнам">
      {user.role==='owner'&&<LogisticsSwitch active="logistics"/>}
      {user.role==='clinic'&&<PickupBots csrf={csrf} />}
    </Heading>}
    {checkBranch&&!order&&<div className="mb-3 flex flex-wrap items-center gap-3 text-sm">Визиты филиала на сверке
      <a className="table-link" href="#/logistics">Все заявки</a></div>}
    <VisitRegister key={order||checkBranch||'all'} order={order} checkBranch={checkBranch} inline={inline}
      receipts={['owner','administrator'].includes(user.role)&&!order&&!checkBranch&&<PickupReceipts csrf={csrf}/>}>
      {canCreate&&<Button asChild className="register-create" variant={inline?'outline':'default'}>
        <a href={create}><Plus />{user.clinic_id?'Вызвать курьера':'Создать заявку'}</a>
      </Button>}
    </VisitRegister>
  </>
}

export function VisitRegister({order,checkBranch,inline,day,couriers,onChoose,receipts,children}) {
  const search=useVisitSearch()
  const {query,filters,page,setPage}=search
  const [term,setTerm]=useState('')
  useEffect(()=>{
    const timer=setTimeout(()=>setTerm(query.trim()),220)
    return ()=>clearTimeout(timer)
  },[query])
  const scope=order?{order}:checkBranch?{check_branch:checkBranch}:day?{route_day:day}:{}
  const result=useRegisterQuery('logistics',{...scope,...filters,...(term&&{q:term}),page},30000)
  return <section data-register="" className={inline?'':'panel'} aria-label={day?'Визиты на дату':'Логистические заявки'}>
      <VisitToolbar search={search} mode={day?'day':'requests'}>
        {receipts}
        <span data-register-columns="" className="empty:hidden"/>
        {children}
      </VisitToolbar>
      <Result state={result}>{rows=><>
        {rows.length?<Table aria-label={day?"Визиты курьеров":"Заявки"} className="register-table supply-lines visit-list">
        <TableHeader><TableRow><TableHead>Заявка</TableHead><TableHead>Адрес</TableHead><TableHead>Визит</TableHead><TableHead>Курьер</TableHead><TableHead>Статус</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
        <TableBody>{rows.slice(0,50).map(row=>{
          const href = '#/logistics/'+row.id+(day?'?route_day='+day:'')
          return <TableRow key={row.id}><TableCell>
            <a className="table-link" href={href}>{[row.local_intake?'Приём в лаборатории':visitTitle(row),row.clinic,row.branch_name].filter(Boolean).join(' · ')}</a>
            {row.order_number&&<div className="mt-1 text-xs text-muted-foreground">Заказ № {row.order_number}</div>}
            <div className="mt-1 text-xs text-muted-foreground">Отправлений: {row.shipment_count}
              {row.pickup_channel&&' · '+pickupChannels[row.pickup_channel]}</div>
          </TableCell><TableCell data-label="Адрес">{row.address}</TableCell><TableCell data-label="Визит"><span className="whitespace-nowrap">{date(row.visit_date)}</span><div className="text-xs text-muted-foreground">{showWindow(row)}</div></TableCell>
            <TableCell data-label="Курьер">{day&&row.courier_id&&couriers.some(person=>person.id===row.courier_id)?
              <button type="button" className="table-link text-primary" onClick={()=>onChoose(row.courier_id)}>{row.courier}</button>:
              row.courier||'—'}</TableCell><TableCell data-label="Статус"><Badge variant="outline">{states[row.status]}</Badge>
              {row.branch_check&&<a href={href} className="block text-xs font-medium text-amber-800">Сверить филиал</a>}
              {Number(row.open_incidents)>0&&<a href={href} className="block text-xs font-medium text-amber-800">На разборе · {row.open_incidents}</a>}</TableCell>
            <TableCell className="visit-actions text-right"><Actions label={'Действия: '+kinds[row.kind]} items={[{text:'Открыть заявку',icon:Eye,href}]} /></TableCell></TableRow>
        })}</TableBody>
      </Table>:page>1||search.active?<Empty icon={Truck} title="Заявки не найдены" message="Измените запрос или фильтры." />:
        day?<Empty icon={Truck} title="На эту дату нет визитов" />:
        checkBranch?<Empty icon={Truck} title="Все изменения филиала сверены" />:
        <Empty icon={Truck} title="Заявок пока нет" message="Создайте забор или назначьте доставку." />}
        {(page>1||rows.length>50)&&<div className="flex items-center justify-end gap-3 border-t px-4 py-3 text-sm">
          <Button size="sm" variant="outline" disabled={page===1} onClick={()=>setPage(page-1)}>Назад</Button>
          <span>Страница {page}</span>
          <Button size="sm" variant="outline" disabled={rows.length<=50} onClick={()=>setPage(page+1)}>Далее</Button>
        </div>}
      </>}</Result>
    </section>
}

function CourierNote({note}) {
  const [open,setOpen]=useState(Boolean(note))
  if (!open) return <>
    <input type="hidden" name="comment" value="" />
    <Button type="button" variant="ghost" className="text-primary" onClick={()=>setOpen(true)}>
      <MessageSquarePlus />Добавить комментарий
    </Button>
  </>
  return <div className="field">
    <Label htmlFor="courier-comment">Комментарий для курьера</Label>
    <Textarea id="courier-comment" name="comment" maxLength={500} defaultValue={note}
      autoFocus={!note} placeholder="Например, вход со двора" />
  </div>
}

export function NewLogistics({ user, csrf, params }) {
  const order = params.get('order')
  const from=params.get('from')
  const back=/^#\/orders(?:\?|$)/.test(from||'')?from:order?'#/orders/'+order:'#/logistics'
  const requestedKind=params.get('kind')
  const initialKind=!user.clinic_id&&order&&['delivery','return'].includes(requestedKind)?requestedKind:'pickup'
  const sourceOrder = useQuery(order?'order':null,order?{id:order}:{})
  const availableClinics = useQuery(user.clinic_id ? null : 'clinics')
  const mutation = useMutation(csrf)
  const [clinic,setClinic]=useState(user.clinic_id??'')
  const [branch,setBranch]=useState(null)
  const [kind,setKind]=useState(initialKind)
  const [review,setReview]=useState(null)
  function submit(request,onFailure) {
    mutation.send('logistics-new',request,r=>{
      window.location.hash='/logistics/'+r.id
    },onFailure)
  }
  const title = user.clinic_id?'Вызов курьера':'Новая логистическая заявка'
  return <>
    <Heading title={title} description={kind==='pickup'?'Перед отправкой вы сможете проверить заявку.':undefined} back={back} />
    <Result state={sourceOrder}>{source=>{
      const alreadyLinked=kind==='pickup'&&source.office_samples?.samples.length>0
      const target=kind==='delivery'&&source.result_point
      const point=target||source.branch||branch
      const prefilled=kind==='return'?source.return_draft:kind==='delivery'?source.delivery_draft:null
      const positionDelivery=kind==='delivery'&&source.planned_production
      const byItem=positionDelivery&&source.handover_mode==='delivery'
      const sampleReturns=kind==='return'&&source.return_draft?.sample_ids
      const positions=source.delivery_positions??[]
      const pointKey=point?.id??'manual'
      return <Result state={availableClinics}>{clinics=>!user.clinic_id&&!order&&!clinics.length?<Empty icon={Truck} title="Добавьте клинику">
      <Button asChild><a href="#/clinics">Перейти к клиникам</a></Button></Empty>:
      <Card className="max-w-3xl py-5 shadow-none sm:py-6">
        <CardContent className="px-4 sm:px-6"><form className="space-y-5" onSubmit={event=>{
          event.preventDefault()
          const form=new FormData(event.currentTarget)
          const values=Object.fromEntries(form.entries())
          delete values.delivery_item
          delete values.shipment_contents
          const request={kind,...values,branch:point?.id,order_id:order??'',
            ...(!byItem&&{shipment_contents:form.getAll('shipment_contents')}),
            ...(positionDelivery&&{item_ids:form.getAll('delivery_item')})}
          if (kind!=='pickup') return submit(request)
          mutation.setError('')
          const client=user.clinic_id?clinics.workspaces?.find(w=>w.id===user.id)?.clinic_name:
            clinics.find(c=>c.id===clinic)?.name
          setReview({request,clinic:source.clinic||client,lab:user.lab_name,branch:point,orderNumber:source.number})
        }}>
          <h2 className="flex items-center gap-2 font-semibold"><MapPin aria-hidden className="size-5 text-primary" />
            {kind==='pickup'?'Откуда забрать':'Куда доставить'}</h2>
          <div className="form-grid empty:hidden">
            {!user.clinic_id && <Choice label="Тип визита" name="kind" options={Object.entries(kinds)} value={kind} onValueChange={setKind} />}
            {!user.clinic_id&&!order&&<Choice required label="Клиника" name="clinic" value={clinic} onValueChange={value=>{
              setClinic(value);setBranch(null);mutation.setError('')
            }} options={clinics.map(c=>[c.id,c.name])} />}
            {target?<p className="text-sm">Выдача · {target.name}</p>:source.branch?<p className="text-sm">Филиал · {source.branch.name}</p>:
              <BranchChoice key={source.clinic_id??clinic} clinic={source.clinic_id??clinic} value={branch} onChange={setBranch} autoSingle={kind==='pickup'} />}
          </div>
          {alreadyLinked?<p className="text-sm">Слепки уже указаны. <a className="table-link" href={'#/orders/'+order}>Открыть наряд</a></p>:<>
          {positionDelivery&&<fieldset className="space-y-2 rounded-lg border p-3">
            <legend className="px-1 text-sm font-medium">Позиции к доставке</legend>
            {positions.length?positions.map(item=><Label key={item.id} className="flex items-start gap-2 whitespace-normal">
              {byItem&&!source.allow_partial_handoff?<input type="hidden" name="delivery_item" value={String(item.id)} />:
                <Checkbox name="delivery_item" value={String(item.id)} defaultChecked />}
              <span>{item.name}{item.teeth?' · '+item.teeth:''} · {item.quantity} {item.unit}</span>
            </Label>):<p className="text-sm text-muted-foreground">Нет проверенных позиций без назначенной доставки.</p>}
          </fieldset>}
          <div className="space-y-5" key={[source.clinic_id??clinic,order,kind].join(':')}>
          <div className="form-grid" key={pointKey}>
            <Field label="Адрес" name="address" required readOnly={Boolean(point?.address)} maxLength={240}
              placeholder="Город, улица, дом" defaultValue={point?.address??prefilled?.address} />
            <Field label={kind==='pickup'?'Кому позвонить':'Контакт на точке'} name="contact" required
              readOnly={!!target&&!target.id} maxLength={200} placeholder="Имя и телефон"
              defaultValue={point?[point.contact,point.phone].filter(Boolean).join(' · ')||prefilled?.contact:prefilled?.contact} />
          </div>
          <section className="space-y-4 border-t pt-5">
            <h2 className="flex items-center gap-2 font-semibold"><Clock3 aria-hidden className="size-5 text-primary" />Когда приехать</h2>
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
              <Field className="col-span-2 sm:col-span-1" label="Дата визита" name="visit_date" type="date" required />
              <Field key={'from-'+pointKey} label="Время с" name="window_from" type="time" required defaultValue={point?.opens_at?.slice(0,5)} />
              <Field key={'to-'+pointKey} label="Время до" name="window_to" type="time" required defaultValue={point?.closes_at?.slice(0,5)} />
            </div>
          </section>
          <div className="space-y-3 border-t pt-5">
          <h2 className="flex items-center gap-2 font-semibold"><Package aria-hidden className="size-5 text-primary" />
            {kind==='pickup'?'Что забрать':'Что доставить'}</h2>
          {sampleReturns?<p className="text-sm">К возврату · {sampleReturns.map(id=>id.slice(0,8).toUpperCase()).join(', ')}</p>:
            byItem?<p className="text-sm text-muted-foreground">Для каждого выбранного изделия будет создано отдельное место.
            {source.allow_partial_handoff?'':' Клиника принимает только полный комплект.'}</p>:<ShipmentFields />}
          <CourierNote key={'note-'+pointKey} note={point?.courier_note}/>
          </div>
          </div>
          {!review&&<Problem>{mutation.error}</Problem>}
          <Button type="submit" size="lg" className="w-full sm:w-auto" disabled={mutation.pending||!!review||(positionDelivery&&!positions.length)}>
            {kind==='pickup'?'Проверить заявку':'Создать заявку'}
          </Button>
          </>}
        </form></CardContent>
      </Card>}
    </Result>}}</Result>
    {review&&<PickupReview draft={review} mutation={mutation} onSubmit={submit}
      onBack={()=>{setReview(null);mutation.setError('')}}/>}
  </>
}

export function LogisticsItem({ id, csrf, user, routeDay }) {
  const back=user.role==='owner'&&/^\d{4}-\d{2}-\d{2}$/.test(routeDay)?'#/logistics/routes?date='+routeDay:'#/logistics'
  const result=useQuery('logistics-item',{id})
  const mutation=useMutation(csrf)
  const [next,setNext]=useState(null)
  return <Result state={result}>{row=>{
    const action=row.next.includes(next)?next:row.next[0]
    const held=row.shipments.filter(item=>item.state==='courier'&&!item.incident)
    const collecting=row.shipments.filter(item=>['origin','unknown'].includes(item.state))
    const available=row.kind==='pickup'&&!row.order_id&&!row.local_intake&&!row.already_linked&&!['failed','canceled'].includes(row.status)&&
      row.shipments.length>(row.linked_samples?.length||0)
    const loading=user.role==='owner'&&!row.branch_check&&(!row.fitting_id||row.fitting_status==='packed')&&row.strict_handoff&&row.kind!=='pickup'&&row.status==='scheduled'&&
      (row.order_status!=='canceled'||row.kind==='return')&&collecting.length>0
    const choices=action==='completed'?held:action==='picked_up'?collecting:[]
    const select=choices.length>0&&(row.shipments.length>1||row.receipt_required)
    const accept=user.role==='owner'&&row.kind==='pickup'&&row.status!=='picked_up'&&
      ['on_way','failed','scheduled'].includes(row.status)&&held.length>0
    const returned=user.role==='owner'&&row.kind!=='pickup'&&held.length>0&&
      (['failed','canceled','scheduled'].includes(row.status)||(row.status==='on_way'&&row.order_status==='canceled'))
    return <>
    <Heading title={row.local_intake?'Приём в лаборатории':visitTitle(row)} description={[row.clinic,row.branch?.name,date(row.visit_date)].filter(Boolean).join(' · ')} back={back} besideTitle={visitStatus(row)}>
      {row.fitting_id&&<Button asChild variant="outline"><a href={'#/orders/'+row.order_id}>К примерке</a></Button>}
      {row.status!=='canceled'&&(managesClinics(user.role)||user.clinic_id)&&<PrintLabels labels={row.shipments.map(s=>({
        code:placeTag(s.id), title:visitTitle(row)+' · место '+s.number,
        subtitle:'Заявка '+row.id.slice(0,8).toUpperCase()+' · '+s.id.slice(0,8).toUpperCase()
      }))} />}
      {available&&user.journal&&!row.branch_check&&<LinkPickup row={row} csrf={csrf} refresh={result.refresh} />}
      {available&&!user.journal&&!!row.linked_samples?.length?<div className="max-w-72 text-sm">
        В <a className="table-link" href={'#/orders/new?clinic='+row.clinic_id}>новом наряде</a> выберите «Слепок или модель» и «Забор создан».
      </div>:available&&<Button asChild>
        {user.journal?<a href={'#/journal/new?'+new URLSearchParams({pickup:row.id,clinic:row.clinic_id,
          branch:row.branch?.id||'',doctor:row.requested_doctor_id||''})}>
          Создать по заявке</a>:<a href={'#/orders/new?pickup='+row.id}>Создать заказ</a>}</Button>}
    </Heading>
    {row.branch_check&&<BranchVisitReview key={row.branch_change?.version} row={row} owner={user.role==='owner'}
      csrf={csrf} refresh={()=>{setNext(null);result.refresh()}} />}
    <Card className="mb-4 shadow-none">
      <CardHeader><CardTitle>{row.local_intake?'Приём без курьера':'Визит'} · {row.id.slice(0,8).toUpperCase()}</CardTitle></CardHeader>
      <CardContent className="space-y-4">
        <dl className="grid gap-4 text-sm sm:grid-cols-3">
          {(row.local_intake?[['Кто передал',row.contact],['Дата',date(row.visit_date)]]:
            [['Адрес',row.address],['Контакт',row.contact],['Окно',showWindow(row)],['Курьер',row.courier||'—'],['Комментарий',row.comment||'—']]).map(([label,value])=>
            <div key={label}><dt className="text-xs text-muted-foreground">{label}</dt><dd className="mt-1">{value}</dd></div>)}
          {row.order_id&&<div><dt className="text-xs text-muted-foreground">Заказ</dt><dd className="mt-1"><a className="text-primary underline" href={'#/orders/'+row.order_id}>Открыть заказ</a></dd></div>}
        </dl>
        <ShipmentList items={row.shipments} kind={row.kind} />
        <ShipmentIncidents row={row} user={user} csrf={csrf} refresh={result.refresh} />
        {row.linked_samples?.map(s=><a key={s.shipment_id} className="table-link block text-sm [overflow-wrap:anywhere]"
          href={(user.journal?'#/journal/':'#/orders/')+s.id}>Место {s.place} · {s.shipment_id.slice(0,8).toUpperCase()} · Наряд № {s.number}
          {s.units&&<span className="block text-muted-foreground">{s.units}</span>}</a>)}
        {Boolean(row.positions?.length)&&<div className="space-y-2 border-t pt-4">
          <h2 className="text-sm font-semibold">Позиции в доставке</h2>
          <ul className="space-y-1 text-sm">{row.positions.map((item,index)=><li key={index}>
            {item.shipment_id&&<strong>Место {row.shipments.find(s=>s.id===item.shipment_id)?.number} · </strong>}
            {item.name}{item.teeth?' · '+item.teeth:''} · {item.quantity} {item.unit}
          </li>)}</ul>
        </div>}
        {loading&&<form className="grid max-w-lg gap-3 border-t pt-4" onSubmit={event=>{
          event.preventDefault()
          mutation.send('logistics-shipment-dispatch',{id,courier:row.courier,courier_id:row.courier_id,
            shipment_ids:new FormData(event.currentTarget).getAll('shipment_id')},result.refresh)
        }}>
          <strong>Погрузка · {row.courier}</strong>
          <ShipmentChoices items={collecting} />
          <Button className="w-fit" type="submit" disabled={mutation.pending}>Передать курьеру</Button>
        </form>}
        {row.fitting_status==='planned'&&<p className="text-sm text-muted-foreground">Перед погрузкой подтвердите промежуточный контроль в карточке примерки.</p>}
        {row.next.length>0&&<form className="grid max-w-lg gap-3 border-t pt-4" onSubmit={event=>{
          event.preventDefault()
          const form=new FormData(event.currentTarget)
          const values=Object.fromEntries(form)
          delete values.shipment_id
          mutation.send('logistics-status',{id,status:action,...values,
            ...(select&&{shipment_ids:form.getAll('shipment_id')}),
            courier_id:values.assignment==='manual'?undefined:values.assignment},()=>{
            setNext(null);result.refresh()
          })
        }}>
          <Choice label="Действие" value={action} onValueChange={setNext} options={row.next.map(value=>[value,statusNames[value]])} />
          {action==='scheduled'&&<CourierAssignee row={row} />}
          {action==='failed'&&<Field label="Причина" name="note" required maxLength={500} />}
          {select&&<ShipmentChoices key={action} items={choices} />}
          {row.receipt_required&&action==='completed'&&<Field key={held.length} label="Получатель" name="recipient" maxLength={140} required />}
          <Problem>{mutation.error}</Problem>
          <Button className="w-fit" type="submit" disabled={mutation.pending||(loading&&action==='on_way')||
            (action==='completed'&&row.shipments.some(s=>s.incident)&&(!held.length||!!row.fitting_id))}>{statusNames[action]}</Button>
        </form>}
        {(accept||returned)&&<form className="grid max-w-lg gap-3 border-t pt-4" onSubmit={event=>{
          event.preventDefault()
          mutation.send(accept?'logistics-shipment-accept':'logistics-shipment-return',
            {id,shipment_ids:new FormData(event.currentTarget).getAll('shipment_id')},result.refresh)
        }}>
          <ShipmentChoices items={held} />
          <Button className="w-fit" type="submit" variant="outline" disabled={mutation.pending}>
            {accept?'Принять отправления в лаборатории':'Подтвердить возврат в лабораторию'}
          </Button>
          {!row.next.length&&<Problem>{mutation.error}</Problem>}
        </form>}
        {user.role==='owner'&&(!row.fitting_id||row.kind==='pickup')&&['new','scheduled','failed'].includes(row.status)&&(row.order_status!=='canceled'||row.kind==='return')&&
          <RescheduleForm row={row} csrf={csrf} refresh={result.refresh} />}
        {user.role==='owner'&&['new','scheduled','failed'].includes(row.status)&&
          <VisitRoutingInputs row={row} csrf={csrf} refresh={result.refresh} />}
      </CardContent>
    </Card>
    <ShipmentHistory rows={row.shipment_events} />
    {row.courier_handoffs?.length>0&&<section className="panel" aria-label="Сверка передач курьера">
      <TableToolbar><h2 className="font-semibold">Сверка передач курьера</h2></TableToolbar>
      <Table>
        <TableHeader><TableRow><TableHead>Отметка</TableHead><TableHead>Курьер</TableHead>
          <TableHead>На устройстве</TableHead><TableHead>Получено сервером</TableHead><TableHead>Результат</TableHead>
        </TableRow></TableHeader>
        <TableBody>{row.courier_handoffs.map((mark,index)=><TableRow key={index}>
          <TableCell className="max-w-72 whitespace-normal break-words">{mark.step==='collect'?'Забор':'Вручение'}
            {mark.recipient&&' · '+mark.recipient}
            <div className="text-xs text-muted-foreground">{mark.packages.map(pid=>pid.slice(0,8).toUpperCase()).join(', ')}</div>
          </TableCell>
          <TableCell>{mark.courier}<div className="text-xs text-muted-foreground">Версия рейса {mark.revision}</div></TableCell>
          <TableCell>{date(mark.marked_at,true)}</TableCell><TableCell>{date(mark.received_at,true)}</TableCell>
          <TableCell>{!mark.disputed?'Подтверждено':mark.closed_at?'Разбор закрыт':user.role==='owner'?
            <a className="table-link" href="#/logistics/routes">На разборе</a>:'На разборе'}</TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </section>}
    <section className="panel" aria-label="История заявки"><Table aria-label="История заявки">
      <TableHeader><TableRow><TableHead>Статус</TableHead><TableHead>Автор</TableHead><TableHead>Дата и время</TableHead></TableRow></TableHeader>
      <TableBody>{row.events.map((event,index)=><TableRow key={index}><TableCell>{states[event.status]}{event.note&&<div className="mt-1 text-xs text-muted-foreground">{event.note}</div>}</TableCell><TableCell>{event.author}</TableCell><TableCell>{date(event.created_at,true)}</TableCell></TableRow>)}</TableBody>
    </Table></section>
  </>}}</Result>
}

export function DispatchVisit({ id,csrf }) {
  const result=useQuery('dispatch-visit',{id})
  const staff=useQuery('couriers')
  const assignment=useMutation(csrf)
  return <Result state={result}>{row=>{
    const back='#/logistics/routes?date='+row.visit_date
    const route=row.courier_id?back+'&courier='+row.courier_id:null
    return <div key={row.dispatch_version}>
      <Heading title={visitTitle(row)+' · '+row.clinic} description={date(row.visit_date)+' · '+showWindow(row)+' · '+row.id.slice(0,8).toUpperCase()} back={back} besideTitle={visitStatus(row)}>
        <Button type="button" variant="outline" onClick={result.refresh}>Обновить визит</Button>
        {route&&<Button asChild><a href={route}>Маршрут курьера</a></Button>}
      </Heading>
      {row.branch_check&&<BranchVisitReview key={row.branch_change.version} row={row} owner csrf={csrf} refresh={result.refresh}/>}
      <section className="panel space-y-4 p-5" aria-label="Данные визита">
        <div className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
          {[['Адрес',row.address],['Контакт',row.contact],['Комментарий для курьера',row.comment],
            ['Мест',String(row.places)],['Курьер',row.courier||'Не назначен']]
            .map(([label,value])=><div key={label} className="min-w-0 break-words">
              <p className="mb-1 text-muted-foreground">{label}</p><p>{value||'—'}</p></div>)}
        </div>
        {row.can_assign&&<Result state={staff}>{people=>{
          const available=people.filter(person=>row.status!=='scheduled'||person.id!==row.courier_id)
          return available.length?<form className="flex flex-wrap items-end gap-3 border-t pt-4" onSubmit={event=>{
            event.preventDefault()
            assignment.send('dispatch-assign',{id,dispatch_version:row.dispatch_version,...fields(event.currentTarget)},result.refresh)
          }}>
            <Choice label={row.status==='scheduled'?'Другой курьер':'Курьер на выезд'} className="w-full sm:max-w-xs" name="courier_id"
              options={available.map(person=>[person.id,person.name])} required/>
            <Button type="submit" disabled={assignment.pending}>{row.status==='scheduled'?'Сменить курьера':'Назначить курьера'}</Button>
          </form>:!people.length?<Problem>Нет активных курьеров</Problem>:null
        }}</Result>}
        <Problem>{assignment.error}</Problem>
        {row.can_move&&<RescheduleForm row={row} csrf={csrf} refresh={result.refresh}/>}
        {row.can_edit&&<VisitRoutingInputs row={row} csrf={csrf} refresh={result.refresh}/>}
      </section>
    </div>
  }}</Result>
}

function BranchVisitReview({row,owner,csrf,refresh}) {
  const action=useMutation(csrf)
  const change=row.branch_change
  const [decision,decide]=useState('')
  const current=change?.current
  const update=decision==='update'
  return <Card className="mb-4 border-amber-300 shadow-none" aria-label="Сверка филиала">
    <CardHeader><CardTitle>Изменились данные филиала</CardTitle></CardHeader>
    <CardContent className="space-y-4 text-sm">
      <p>До сверки приостановлены выезд и передача на точке. {owner?'Уточните место и контакт у клиники.':'Решение принимает владелец лаборатории.'}</p>
      {change&&<>
        <div className="form-grid">
          <div className="space-y-1 break-words"><h3 className="font-semibold">В заявке</h3>
            <p>{row.address}</p><p>{row.contact}</p>
            <p>{showWindow(row)}</p><p className="text-muted-foreground">{row.comment}</p>
          </div>
          <div className="space-y-1 break-words"><h3 className="font-semibold">В карточке филиала{!current.active&&' · В архиве'}</h3>
            <p>{current.address}</p><p>{change.contact||'Контакт не указан'}</p>
            <p>{current.opens_at?current.opens_at.slice(0,5)+'–'+current.closes_at.slice(0,5):'Часы работы не указаны'}</p>
            <p className="text-muted-foreground">{current.courier_note}</p>
          </div>
        </div>
        {owner&&<form className="space-y-4" onSubmit={event=>{
          event.preventDefault()
          if (!decision) return
          action.send('logistics-branch-review',{id:row.id,dispatch_version:row.dispatch_version,version:change.version,decision,...fields(event.currentTarget)},refresh)
        }}>
          {change.blocked&&<p className="text-amber-900">{change.blocked}</p>}
          <Choice label="Решение по этому визиту" value={decision} onValueChange={value=>{decide(value);action.setError('')}}
            options={[...(!change.blocked?[['update','Обновить по филиалу']]:[]),['keep','Оставить данные заявки']]} />
          {update&&<div className="form-grid">
            {row.fitting_id&&row.kind==='delivery'&&<p className="col-span-full text-muted-foreground">
              Новые адрес и контакт попадут в карточку примерки и будущий обратный забор.</p>}
            <Field label="Согласованный контакт" name="contact" defaultValue={change.contact} required maxLength={200} />
            <Field label="Комментарий для курьера" name="comment" defaultValue={current.courier_note} maxLength={500} />
          </div>}
          {decision&&<>
            <Field label="Основание решения" name="reason" placeholder="Кто подтвердил место и время визита" required maxLength={350} />
            {change.published&&<p className="text-muted-foreground">Курьер получит версию № {change.published+1}. Порядок точек сохранится.
              {update&&row.route_stop_id&&row.address!==current.address&&' Совмещённый визит будет разделён.'} Проверьте время в пути.</p>}
            <Button disabled={action.pending} type="submit">{change.published?'Подтвердить и обновить маршрут':'Подтвердить сверку'}</Button>
          </>}
          <Problem>{action.error}</Problem>
          {action.error&&<Button type="button" variant="outline" onClick={refresh}>Обновить заявку</Button>}
        </form>}
      </>}
    </CardContent>
  </Card>
}

function CourierAssignee({ row }) {
  const people=useQuery('couriers')
  const [selected,setSelected]=useState(row.courier_id??'manual')
  return <Result state={people}>{staff=><>
    <Choice label="Назначение" name="assignment" value={selected} onValueChange={setSelected}
      options={[[ 'manual','Указать имя без кабинета' ],...staff.map(person=>[person.id,person.name])]} />
    {selected==='manual'&&<Field label="Курьер" name="courier" required maxLength={100} defaultValue={row.courier} />}
  </>}</Result>
}

function RescheduleForm({ row,csrf,refresh }) {
  const mutation=useMutation(csrf)
  return <details className="border-t pt-4">
    <summary className="cursor-pointer text-sm font-medium">Перенести визит</summary>
    <form className="mt-3 max-w-xl space-y-3" onSubmit={event=>{
      event.preventDefault()
      mutation.send('logistics-reschedule',{id:row.id,dispatch_version:row.dispatch_version,...fields(event.currentTarget)},refresh)
    }}>
      <div className="grid gap-3 sm:grid-cols-3">
        <Field label="Новая дата" type="date" name="visit_date" required defaultValue={row.visit_date} />
        <Field label="Время с" type="time" name="window_from" required defaultValue={row.window_from.slice(0,5)} />
        <Field label="Время до" type="time" name="window_to" required defaultValue={row.window_to.slice(0,5)} />
      </div>
      <Field label="Причина переноса" name="note" maxLength={350} required />
      <Problem>{mutation.error}</Problem>
      <Button size="sm" type="submit" disabled={mutation.pending}>Сохранить перенос</Button>
    </form>
  </details>
}
