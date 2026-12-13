import { workFields, neededFields } from './work-fields'
import { explicitQuantity, contentLabel, quantityLabel } from './work-kinds'
import { useEffect, useRef, useState } from 'react'
import { CollectionFields } from './auto-intake'
import { ArrowDownUp, ArrowRight, CalendarClock, ChartNoAxesColumn, ChevronLeft, ChevronRight, ClipboardList, Eye, PackageCheck, Plus, SlidersHorizontal, Trash2, Wrench } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useMutation, useQuery } from './api'
import { BranchChoice } from './branches'
import { DoctorChoice } from './doctors'
import { clinicPath, isClinicActivityPath } from './clinic-sections'
import { CatalogPicker } from './catalog'
import { BasketTotal, PortalLine, portalFields, portalRow, usePortalBasket } from './portal-basket'
import { Actions, Choice, Empty, Field, FilterGroup, Heading, Problem, Result, SearchBox, Status, date, fields, managesClinics, rub, sourceName, sourceLabels, statusLabels } from './ui'

const route = (id, from = '') => '#/orders/' + id + (from ? '?from=' + encodeURIComponent(from) : '')
const newOrder = '#/orders/new'

export function Dashboard({office=false,owner=false,journal=false}) {
  const counts = useQuery('dashboard')
  const orders = useQuery('orders')
  const cards = [
    { key: 'active', label: 'Активные заказы', icon: ClipboardList, filter: 'active' },
    { key: 'overdue', label: 'Просрочено', icon: CalendarClock, filter: 'overdue' },
    { key: 'production', label: 'В работе', icon: Wrench, filter: 'work' },
    { key: 'ready', label: 'Готовы к передаче', icon: PackageCheck, filter: 'ready' },
  ]
  return <>
    <Heading title={office?'Сводка':'Главная'} description="Заказы и сроки вашей лаборатории" back={office?'#/':undefined}>
      {office?<>{owner&&<><Button asChild variant="outline"><a href="#/finance/profitability">Выручка и затраты</a></Button>
        <Button asChild variant="outline"><a href="#/production">Загрузка производства</a></Button></>}
        <Button asChild><a href={journal?'#/journal/new?fresh=1':newOrder}><Plus/>Новый наряд</a></Button></>:
        <Button asChild size="lg"><a href={newOrder}><Plus />Создать заказ</a></Button>}
    </Heading>
    <Result state={counts}>{data => <div className="mb-6 grid grid-cols-2 gap-3 xl:grid-cols-4">
      {cards.map(({ key, label, icon: Icon, filter }) => <Card key={key} className="gap-1 py-0 shadow-none">
        <a className="block rounded-xl p-4 hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring" href={'#/orders?status=' + filter}>
          <div className="mb-2 flex items-center gap-2 text-sm text-muted-foreground"><Icon size={16} />{label}</div>
          <span className="text-2xl font-[680] tabular-nums">{data[key]}</span>
        </a>
      </Card>)}
    </div>}</Result>
    <section className="panel" aria-labelledby="latest-orders">
      <div className="flex items-center justify-between gap-3 px-5 py-3">
        <h2 id="latest-orders" className="font-[650]">Последние заказы</h2>
        <Button size="sm" variant="ghost" asChild><a href="#/orders">Все заказы<ArrowRight /></a></Button>
      </div>
      <Result state={orders}>{data => <OrdersTable rows={data.rows.slice(0, 5)} from={office?'#/dashboard':'#/'} />}</Result>
    </section>
  </>
}

function OrdersTable({ rows, from, sort, onSort }) {
  if (!rows.length) return <Empty icon={ClipboardList} title="Заказов пока нет" message="Создайте заказ или измените параметры поиска." />
  return <Table aria-label="Заказы" className="min-w-[670px]">
    <TableHeader><TableRow>
      <TableHead>Заказ</TableHead><TableHead>Клиника</TableHead><TableHead>Статус</TableHead>
      <TableHead aria-sort={sort === 'due' ? 'ascending' : undefined}>
        {onSort ? <Button variant="ghost" size="sm" className="-ml-2 text-xs" onClick={onSort}>Срок<ArrowDownUp /></Button> : 'Срок'}
      </TableHead>
      <TableHead className="text-right">Сумма</TableHead><TableHead className="w-16 text-right"><span className="sr-only">Действия</span></TableHead>
    </TableRow></TableHeader>
    <TableBody>{rows.map(row => <TableRow key={row.id}>
      <TableCell>
        <a className="table-link" href={route(row.id, from)}>№ {row.number} · {row.title}</a>
        <div className="mt-1 text-xs text-muted-foreground">{sourceName(row.source)}{row.priority === 'urgent' && ' · Срочный'}</div>
      </TableCell>
      <TableCell>{row.clinic}{row.doctor&&<small className="block text-muted-foreground">{row.doctor}</small>}</TableCell>
      <TableCell><Status value={row.status} />{row.production_paused_at&&<small className="block text-muted-foreground">На паузе</small>}</TableCell>
      <TableCell className="text-xs text-muted-foreground">{date(row.due_on)}</TableCell>
      <TableCell className="fin-value text-right">{row.unpriced?'Нужна оценка':row.no_charge?'Без оплаты':rub(row.total)}</TableCell>
      <TableCell className="text-right"><Actions label={'Действия заказа № ' + row.number} items={[{ text: 'Открыть заказ', icon: Eye, href: route(row.id, from) }]} /></TableCell>
    </TableRow>)}</TableBody>
  </Table>
}

const filters = [['all','Все'],['new','Новые'],['work','В работе'],['ready','Готовые'],['closed','Завершённые']]
const extraFilters = [['active','Активные'],['overdue','Просроченные'], ...Object.entries(statusLabels).filter(([key]) => !filters.some(([value]) => value === key))]

export function Orders({ params, production=false,clinic,office=false }) {
  const section = clinic ? clinicPath(clinic) : production ? '#/production' : '#/orders'
  const here=section+(params.size?'?'+params:'')
  const initialQuery = params.get('q') ?? ''
  const status = params.get('status') ?? (production?'work':'all')
  const sort = params.get('sort') ?? 'number'
  const page = Math.max(1, Number(params.get('page')) || 1)
  const doctorId = params.get('doctor_id')??''
  const [query, setQuery] = useState(initialQuery)
  const [filterOpen, setFilterOpen] = useState(false)
  const [filterStatus, setFilterStatus] = useState(status)
  const [filterSort, setFilterSort] = useState(sort)
  const result = useQuery('orders', { q: initialQuery, status, sort, page, doctor_id:doctorId,clinic })
  const change = (updates, replace=false) => {
    const next = new URLSearchParams(params)
    for (const [k,v] of Object.entries(updates)) {
      if (v === '' || (k === 'page' && v === 1) || (k === 'status' && v === (production?'work':'all'))) next.delete(k)
      else next.set(k,v)
    }
    const hash = section + (next.size ? '?' + next : '')
    if (replace) {
      window.history.replaceState(null,'',hash)
      window.dispatchEvent(new HashChangeEvent('hashchange'))
    } else window.location.hash = hash
  }
  useEffect(()=>setQuery(initialQuery),[initialQuery])
  useEffect(()=>{
    if (query.trim()===initialQuery) return
    const debounce = setTimeout(()=>change({q:query.trim(),page:1},true),250)
    return ()=>clearTimeout(debounce)
  },[query,initialQuery,params])
  const tabs = filters.some(([key]) => key === status) ? filters : [...filters, [status, extraFilters.find(([v]) => v === status)?.[1] ?? status]]
  return <>
    {!clinic&&<Heading title={office?'Наряды':production?'Производство':'Заказы'} description={production?'Заказы и производственные операции':'Заказ-наряды, сроки и статусы производства'}>
      {office&&<Button asChild variant="outline"><a href="#/dashboard"><ChartNoAxesColumn/>Сводка</a></Button>}
      {!production&&<Button asChild size="lg"><a href={newOrder}><Plus />{office?'Новый наряд':'Создать заказ'}</a></Button>}
    </Heading>}
    <section className="panel" aria-label="Реестр заказов">
      <form className="toolbar" role="search" onSubmit={event => { event.preventDefault(); change({ q: query.trim(), page: 1 },true) }}>
        <SearchBox value={query} onChange={event => setQuery(event.target.value)} placeholder="Номер, клиника, врач или код случая" />
        <Sheet open={filterOpen} onOpenChange={open => { setFilterOpen(open); if (open) { setFilterStatus(status); setFilterSort(sort) } }}>
          <SheetTrigger asChild><Button type="button" variant="outline"><SlidersHorizontal />Фильтры</Button></SheetTrigger>
          <SheetContent side="right" className="w-full sm:max-w-sm">
            <SheetHeader><SheetTitle>Фильтры</SheetTitle><SheetDescription>Настройте список заказов.</SheetDescription></SheetHeader>
            <div className="filters-body">
              <FilterGroup label="Статус" values={[...filters, ...extraFilters]} value={filterStatus} onChange={setFilterStatus} />
              <FilterGroup label="Сортировка" values={[[ 'number', 'Новые сверху' ],[ 'due', 'По сроку' ]]} value={filterSort} onChange={setFilterSort} />
            </div>
            <SheetFooter>
              <Button variant="outline" onClick={() => { setFilterSort('number'); setFilterStatus(production?'work':'all') }}>Сбросить</Button>
              <Button onClick={() => { change({ status: filterStatus, sort: filterSort, page: 1 }); setFilterOpen(false) }}>Применить</Button>
            </SheetFooter>
          </SheetContent>
        </Sheet>
      </form>
      <Tabs value={status} onValueChange={value => change({ status: value, page: 1 })} className="gap-0">
        <TabsList className="line-tabs" aria-label="Статус заказа">{tabs.map(([key,label]) => <TabsTrigger key={key} value={key}>{label}</TabsTrigger>)}</TabsList>
        <TabsContent value={status}>
      <Result state={result}>{data => <>
        {data.doctor&&<div className="flex items-center gap-3 border-b px-5 py-2 text-sm">
          <span>{data.doctor}</span><Button variant="ghost" size="sm" onClick={()=>change({doctor_id:'',page:1})}>Сбросить фильтр по врачу</Button>
        </div>}
        <OrdersTable rows={data.rows} from={here} sort={sort} onSort={() => change({sort: sort === 'due' ? 'number' : 'due',page:1})} />
        {data.count > 0 && <div className="flex flex-wrap items-center justify-between gap-2 border-t px-5 py-3">
          <span className="text-sm text-muted-foreground">{(page-1)*20+1}–{Math.min(page*20,data.count)} из {data.count}</span>
          <div className="flex gap-2">
            <Button size="icon-sm" variant="outline" aria-label="Предыдущая страница" disabled={page<=1} onClick={() => change({page:page-1})}><ChevronLeft /></Button>
            <Button size="icon-sm" variant="outline" aria-label="Следующая страница" disabled={page*20>=data.count} onClick={() => change({page:page+1})}><ChevronRight /></Button>
          </div>
        </div>}
      </>}</Result>
        </TabsContent>
      </Tabs>
    </section>
  </>
}

export function NewOrder({ user, csrf, params }) {
  const isLabStaff=managesClinics(user.role)
  const pickupId=params.get('pickup')
  const from=params.get('from')
  const back=pickupId?'#/logistics/'+pickupId:isClinicActivityPath(from)?from:'#/orders'
  const pickup=useQuery(pickupId?'logistics-item':'session',pickupId?{id:pickupId}:{})
  const clinics = useQuery(isLabStaff ? 'clinics' : 'session')
  const mutation = useMutation(csrf)
  const formElement=useRef(null)
  const [selectedClinic,setSelectedClinic]=useState(user.clinic_id??params.get('clinic')??'')
  const [nextClinic,setNextClinic]=useState('')
  const [formVersion,resetForm]=useState(0)
  const [sourceKind,chooseSource]=useState('digital')
  const [branch,setBranch]=useState(null)
  const [rows, setRows] = useState(() => [{key:crypto.randomUUID()}])
  const [pickedDoctor,setDoctor]=useState(null)
  const portal=!!(user.journal||user.portal_pricing)
  const doctorId=user.clinic_doctor_id||pickedDoctor||(pickedDoctor===null&&pickupId&&pickup.data?.requested_doctor_id)||''
  const quote=usePortalBasket(rows,portal,pickupId?pickup.data?.clinic_id:selectedClinic,doctorId)
  function initialRowIsBlank() {
    if (rows.length!==1 || rows[0].catalog || !formElement.current) return false
    const data=fields(formElement.current)
    return ['name','teeth','material','shade'].every(key=>!data[key+'0']) && data.quantity0==='1' && (!isLabStaff || data.price0==='0')
  }
  function addCatalog(items) {
    const base=initialRowIsBlank()?[]:rows
    if (base.length+items.length>20) return false
    setRows([...base,...items.map(portalRow)])
    return true
  }
  function submit(event) {
    event.preventDefault()
    const form = fields(event.currentTarget)
    if (quote.blocked) return
    const items = rows.map(({catalog}, index) => portal&&catalog?portalFields(rows[index],index,form,quote):({
      ...Object.fromEntries(['name','teeth','material','shade','quantity','price','implant_system','work_content']
        .filter(field => field !== 'price' || isLabStaff).map(field => [field,form[field+index]])),
      ...(catalog ? {catalog_id:catalog.id,catalog_price:catalog.price} : {}),
    }))
    const { title, source, priority, due_on, doctor, doctor_id, case_code } = form
    mutation.send('new-order', { clinic:selectedClinic, branch:branch?.id, pickup:pickupId??'', title,
      source:pickupId?'physical':source, priority, due_on, doctor, doctor_id, case_code, items,
      ...(source==='physical'&&form.collect?{collection:{visit_date:form.visit_date,window_from:form.window_from,
        window_to:form.window_to,contact:form.collection_contact,shipment_count:form.shipment_count}}:{}),
      ...(quote.data?{basket_version:quote.data.version}:{}) }, result => {
      window.location.hash = route(result.id,isClinicActivityPath(from)?from:'')
    })
  }
  return <>
    <Heading title={isLabStaff&&!user.journal?'Новый наряд':'Новый заказ'} description="Данные заказа и позиции для изготовления" back={back} />
    <Result state={pickup}>{visit=><Result state={clinics}>{data => isLabStaff && !data.length
      ? <Card className="shadow-none"><Empty icon={ClipboardList} title="Добавьте клинику" message="Клиника нужна, чтобы создать заказ.">
        <Button asChild><a href="#/clinics">Перейти к клиникам</a></Button></Empty></Card>
      : <form key={formVersion} ref={formElement} onSubmit={submit} className="order-entry space-y-4">
        <Card className="gap-4 shadow-none">
          <CardHeader><CardTitle>Основное</CardTitle></CardHeader>
          <CardContent className="form-grid">
            {pickupId?<p className="text-sm">{[visit.clinic,visit.branch?.name,visit.address].filter(Boolean).join(' · ')}</p>:<>
              {isLabStaff&&<Choice required label="Клиника" name="clinic" value={selectedClinic} disabled={mutation.pending} onValueChange={value=>{
                if (!selectedClinic) setSelectedClinic(value)
                else if (selectedClinic!==value) setNextClinic(value)
              }} options={data.map(clinic => [clinic.id,clinic.name])} />}
              <BranchChoice key={selectedClinic} clinic={selectedClinic} value={branch} onChange={setBranch} autoSingle={portal}/>
            </>}
            <Field label="Название заказа" name="title" placeholder="Например, циркониевые коронки" required maxLength={160} />
            <Field label="Срок" name="due_on" type="date" required />
            {pickupId?<p className="text-sm">Исходные данные · {sourceLabels.physical}</p>:
              <Choice label="Исходные данные" name="source" value={sourceKind} onValueChange={chooseSource} options={Object.entries(sourceLabels)} />}
            <Choice label="Приоритет" name="priority" defaultValue="normal" options={[[ 'normal','Обычный' ],[ 'urgent','Срочный' ]]} />
            {!user.clinic_doctor_id&&<DoctorChoice key={pickupId?visit.clinic_id:selectedClinic} clinic={pickupId?visit.clinic_id:selectedClinic}
              initial={pickupId?visit.requested_doctor_id:null} onChange={setDoctor} />}
            <Field label="Код случая" name="case_code" placeholder="Без имени пациента" maxLength={48} />
            {user.role==='clinic'&&portal&&sourceKind==='physical'&&!pickupId&&
              (branch?<CollectionFields key={branch.id} branch={branch}/>:<p className="text-sm text-muted-foreground">Для забора слепков выберите филиал.</p>)}
          </CardContent>
        </Card>
        <Card className="gap-4 shadow-none">
          <CardHeader className="flex flex-wrap items-center justify-between gap-3">
            <CardTitle>Позиции заказа</CardTitle>
            <CatalogPicker owner={user.role==='owner'} csrf={csrf} clinic={pickupId?visit.clinic_id:selectedClinic} doctor={portal?doctorId:null}
              remaining={()=>20-rows.length+(initialRowIsBlank()?1:0)} onAdd={addCatalog}
              disabled={rows.length>=20||(isLabStaff&&!pickupId&&!selectedClinic)} />
          </CardHeader>
          <CardContent className="space-y-4">{rows.map(({key,catalog},index) => portal&&catalog?
            <div key={key} className="border-t pt-4 first:border-t-0 first:pt-0">
              <PortalLine row={rows[index]} index={index} quote={quote}
                update={patch=>setRows(values=>values.map(v=>v.key===key?{...v,...patch}:v))}
                remove={()=>setRows(rows.length===1?[{key:crypto.randomUUID()}]:rows.filter(v=>v.key!==key))}/>
            </div>:<div className="border-t pt-4 first:border-t-0 first:pt-0" key={key}>
            {catalog&&<p className="mb-2 text-xs text-muted-foreground">{catalog.sku} · {catalog.unit}</p>}
            <div className="item-fields">
            <Field label="Конструкция" name={'name'+index} required maxLength={120} defaultValue={catalog?.name} readOnly={Boolean(catalog)} />
            <Field label="Зубы FDI" name={'teeth'+index} placeholder="11, 12" maxLength={100} />
            {workFields(catalog).material!=='hidden'&&<Field label="Материал" name={'material'+index} maxLength={80} defaultValue={catalog?.material} readOnly={Boolean(catalog?.material)} />}
            {workFields(catalog).shade!=='hidden'&&<Field label="Оттенок" name={'shade'+index} maxLength={40} />}
            <Field label={explicitQuantity(catalog?.journal_kind)?quantityLabel(catalog.unit):'Количество'} name={'quantity'+index} type="number" defaultValue="1" min="1" max="100" required />
            {(isLabStaff || catalog) && <Field label="Цена за ед., ₽" name={'price'+index} defaultValue={catalog?(catalog.price/100).toFixed(2):'0'} inputMode="decimal" required readOnly={Boolean(catalog)} />}
            <Button type="button" variant="outline" size="icon" aria-label={'Удалить позицию ' + (index+1)} onClick={() => setRows(rows.length===1 ? [{key:crypto.randomUUID()}] : rows.filter(row => row.key!==key))}><Trash2 /></Button>
            </div>
            {explicitQuantity(catalog?.journal_kind)&&<Field className="mt-3" label={contentLabel(catalog.journal_kind)}
              name={'work_content'+index} maxLength={300}/>}
            {catalog&&workFields(catalog).implant_system!=='hidden'&&<Field className="mt-3 max-w-md" label="Система импланта" name={'implant_system'+index} maxLength={100}/>}
            {!!neededFields(catalog).length&&
              <p className="mt-2 text-sm text-muted-foreground">Для приёмки укажите {neededFields(catalog).join(', ')}.</p>}
          </div>)}
          <BasketTotal quote={quote} onRefresh={()=>mutation.setError('')}/>
          <Button type="button" variant="ghost" disabled={rows.length>=20} onClick={()=>setRows([...rows,{key:crypto.randomUUID()}])}><Plus />Добавить вручную</Button></CardContent>
        </Card>
        <Problem>{mutation.error}</Problem>
        <div className="flex justify-end gap-2">
          <Button variant="outline" asChild><a href={back}>Отмена</a></Button>
          <Button type="submit" disabled={mutation.pending||quote.blocked}>{mutation.pending ? 'Сохраняю…' : 'Создать заказ'}</Button>
        </div>
      </form>}
    </Result>}</Result>
    <Dialog open={!!nextClinic} onOpenChange={open=>{if(!open)setNextClinic('')}}>
      <DialogContent>
        <DialogHeader><DialogTitle>Сменить клинику?</DialogTitle>
          <DialogDescription>Данные заказа, врач, филиал, позиции и цены прежней клиники будут очищены.</DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="outline" onClick={()=>setNextClinic('')}>Отмена</Button>
          <Button onClick={()=>{
            setSelectedClinic(nextClinic);setNextClinic('');setBranch(null);setRows([{key:crypto.randomUUID()}])
            setDoctor(null)
            resetForm(v=>v+1);mutation.setError('')
          }}>Очистить форму</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </>
}
