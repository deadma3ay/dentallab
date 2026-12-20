import { Fragment, lazy, Suspense } from 'react'
import { Checkbox } from '@/components/ui/checkbox'
import { Textarea } from '@/components/ui/textarea'
import { FilterPopover } from './ui'
import { Paperclip } from 'lucide-react'
import { OrderProgress } from './order-progress'
import { AssignmentFilter, assignmentSummary, clearedFilters, scanLabels, sampleLabels } from './assignment-filter'
import { useIsMobile } from '@/hooks/use-mobile'
import { canPrint, SinglePrint } from './work-order'
import { RegisterTeam } from './order-team'
import { InspectItem } from './quality-review'
import { OrderDoctor, OrderLookup, OrderWork, PreviousOrder, useOrderReturn, useRegisterWidth } from './order-lookup'
import { WorkerSuggestions } from './team-load'
import { PresetField } from './dental-presets'
import { ReferenceField, useClinicReference } from './clinic-reference'
import { EntryScans, OfficeAdjustment, OfficeSubmit, entryLine, officePriceWork, officeReview, ToothReview, useToothReview } from './office-intake'
import { useClinicScans } from './clinic-scans'
import { OneTimePrice } from './one-time-price'
import { OrderRemoval, orderRemovalItems } from './order-removal'
import { canPayOrder, OrderPaymentDialog, RecordedPayment } from './invoice-payment'
import { OfficeClinic } from './office-input'
import { stripScanLinks, linkWait, SavedScanLink } from './office-scan-link'
import { RequestText } from './scan-request'
import { OfficeDraftBar, OfficeDraftList, OfficeResume, PriceReview, officeRevision, useOfficeDraft, useOfficeRates } from './office-draft'
import { ruleText } from './journal-amounts'
import { SamplePlan, officePayload, mappedSamples } from './samples'
import { useCadTransfer } from './cad-transfer'
import { FdiField, QuantityMismatch, ToothGrid, readFdi } from './fdi'
import { workFields, neededFields } from './work-fields'
import { explicitQuantity, contentLabel, quantityLabel } from './work-kinds'
import { useEffect, useId, useRef, useState } from 'react'
import { CollectionFields } from './auto-intake'
import { ArrowDownUp, ArrowRight, CalendarClock, ChevronLeft, ChevronRight, ClipboardList, CreditCard, Eraser, Eye, Files, MousePointer2, PackageCheck, Pencil, Plus, Printer, SquareDashedMousePointer } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useMutation, useRegisterQuery, useQuery } from './api'
import { BranchChoice } from './branches'
import { DoctorChoice } from './doctors'
import { clinicPath, isClinicActivityPath } from './clinic-sections'
import { CatalogPicker, PlanHint, QuickWork } from './catalog'
import { BasketTotal, PortalLine, portalFields, portalRow, usePortalBasket } from './portal-basket'
import { DeleteButton, Actions, Choice, Empty, Field, FilterGroup, Heading, Problem, Result, SearchBox, date, fields, managesClinics, rub, sourceName, statusLabels } from './ui'

const route = (id, from = '') => '#/orders/' + id + (from ? '?from=' + encodeURIComponent(from) : '')
const newOrder = '#/orders/new'
const OrderPackageDialog=lazy(()=>import('./billing').then(module=>({default:module.OrderPackageDialog})))

export function OrdersHome() {
  const orders = useQuery('orders')
  return <>
    <Heading title="Главная" description="Наряды и сроки вашей лаборатории" />
    <section className="panel" aria-labelledby="latest-orders">
      <div className="flex flex-wrap items-center gap-2 px-5 py-3">
        <h2 id="latest-orders" className="font-[650]">Последние наряды</h2>
        <Button className="ml-auto" variant="ghost" asChild><a href="#/orders">Все наряды<ArrowRight /></a></Button>
        <span data-order-columns="" className="empty:hidden"/>
        <Button asChild className="register-create"><a href={newOrder}><Plus />Создать наряд</a></Button>
      </div>
      <Result state={orders}>{data => <OrdersTable rows={data.rows.slice(0, 5)} from="#/" />}</Result>
    </section>
  </>
}

function sampleStep(row,from,filter) {
  const states=row.sample_states
  if (!states?.length) return null
  const state=states.includes(filter)?filter:Object.keys(sampleLabels).find(k=>states.includes(k))
  if (!state) return null
  const title={link:'Указать, где слепок',receive:'Принять у курьера',review:'Проверить слепок',
    replace:['new','waiting'].includes(row.status)?'Забор отменён':'Заменить слепок',received:'Слепок получен'}
  const visit=['legacy_received','legacy_pickup','incident','reschedule','pickup'].includes(state)
  if (state==='checked') return {hint:sampleLabels[state]}
  return {text:title[state]||sampleLabels[state],icon:PackageCheck,
    href:route(row.id,from)+(from?'&':'?')+(visit?'tab=logistics':'sample='+state)}
}

const todayLabels={due:'Срок сегодня',visit:'Визит сегодня',handed:'Выдан сегодня',fitting:'Примерка сегодня',task:'Срок задания сегодня'}

function officeAction({row,from,owner,filter,csrf}) {
  const action=row.office_action
  const card=route(row.id,from)
  // A chosen filter takes the user to that part of the order, even when
  // the usual next step would be different. The card enforces permissions.
  const sampleFilter=filter?.sample_state
  const needPlan={text:'Нужен план',href:card,icon:ClipboardList}
  if (filter?.status==='unplanned'&&row.needs_plan) return needPlan
  const scan={icon:Files,href:card+'&tab=files',text:row.scan_state==='replace'?'Заменить скан':row.scan_state==='review'?
    owner?'Проверить скан':'Ждём владельца · проверить скан':row.scan_state==='verified'?'Скан проверен':scanLabels.missing}
  if (filter?.scan_state&&filter.scan_state===row.scan_state&&!['source','scan'].includes(action)) return scan
  const sampleActions=['receive','review','replace','incident','reschedule','link']
  if (sampleActions.includes(action)&&sampleActions.includes(sampleFilter)&&action!==sampleFilter&&row.sample_states?.includes(sampleFilter)) {
    return sampleStep(row,from,sampleFilter)
  }
  if (!action) {
    if (row.waiting_since) return {hint:'Ждём ответ врача',statusHref:card}
    if (row.production_paused_at||row.unpriced) return null
    if (row.needs_plan) return needPlan
    if (row.scan_state&&row.scan_state!=='verified') return scan
    return sampleStep(row,from,sampleFilter)
  }
  if (action==='check'&&row.office_check&&owner&&csrf) {
    const teeth=row.office_check.teeth
    return {text:'Проверить '+(teeth?(/^[1-4][1-8]$/.test(teeth)?'зуб ':'')+teeth:'изделие'),icon:PackageCheck,inspect:true}
  }
  const intake=row.missing_fields?'Уточнить данные':row.answer_received?'Проверить ответ':row.needs_plan?'Нужен план':'Проверить заявку'
  const actions={
    help:['Ответить технику','#/production?order='+row.id+'&from='+encodeURIComponent(from)],
    intake:[intake,card],
    price:['Указать цену',card],
    plan:['Составить план',card+'&tab=work'],
    assign:['Назначить техника',card+'&tab=work'],
    reserve:['Рассмотреть запрос материала','#/production?order='+row.id+'&from='+encodeURIComponent(from)],
    stock:['Проверить материалы',card+'&tab=stock'],
    quality:['Проверить работу',card+'&tab=work'],
    check:['Проверить изделие',card+'&tab=work'],
    scan:['Проверить скан',card+'&tab=files'],
    source:[row.scan_state==='replace'?'Заменить скан':'Добавить скан',card+'&tab=files'],
    receive:['Принять у курьера',card+'&sample=receive'],
    review:['Проверить слепок',card+'&sample=review'],
    link:['Указать, где слепок',card+'&sample=link'],
    replace:['Заменить слепок',card+'&sample=replace'],
    incident:['Проверить передачу',card],
    reschedule:['Уточнить забор',card],
    delivery:['Открыть наряд',card],
    handoff:['Сдать','#/journal/'+row.id+'?focus=action&from='+encodeURIComponent(from)],
    act:['Оформить акт',card+'&tab=docs'],
    close:['Завершить наряд',card]
  }
  const [text,href]=actions[action]||['Открыть наряд',card]
  const ready=row.office_ready
  const hint=ready?.partial&&(action==='handoff'?'К выдаче':'К доставке')+' · '+(ready.teeth?
    (/^[1-4][1-8]$/.test(ready.teeth)?'зуб ':'')+ready.teeth:'позиций '+ready.count)
  return {text,href,icon:ArrowRight,hint}
}

function OrderAmount({row,from}) {
  const bill=row.settlement
  if (!bill) return row.unpriced?'Нужна оценка':row.no_charge?'Без оплаты':rub(row.total)
  const partial=row.work?.handed>0&&row.work.handed<=row.work.others&&bill.basis==='handoff'
  const due=bill.balance>0?'Долг '+rub(bill.balance):bill.balance<0?'Переплата '+rub(-bill.balance):
    bill.amount>0?(partial?'Сданное оплачено':'Оплачено'):'Без оплаты'
  const title=bill.grouped?'В сводном счёте':bill.invoice_id?'По счёту':'Начислено'
  const basis=bill.grouped||Number(row.total)!==bill.amount?title:undefined
  return <div title={basis}>
    {partial?<><span>{rub(row.total)}</span>
      <span className="block text-xs font-normal text-muted-foreground">Начислено {rub(bill.amount)}</span></>:<>
      {bill.invoice_id?<a className="table-link" href={'#/documents/'+bill.invoice_id+'?from='+encodeURIComponent(from)}>
        {rub(bill.amount)}</a>:<span>{rub(bill.amount)}</span>}
      {basis&&<span className="sr-only">{basis}</span>}
    </>}
    <span className="block text-xs font-medium text-muted-foreground">{due}</span>
  </div>
}

// InspectItem forwards its dialog trigger to this component. Keep the
// trigger's focus target mounted, but open it only from the inspection item.
function OrderMenu({row,from,office,showTeam,step,print,onPay,onRemoval,ref,onClick:inspect}) {
  const anchor=useRef(null)
  const card=route(row.id,from)
  const toFiles=card+(from?'&':'?')+'tab=files'
  const reply=row.reply_requested&&step?.href!==card
  const scan=!showTeam&&row.scan_state&&!['verified','review'].includes(row.scan_state)
  // The menu item is removed on selection. Give the print dialog the
  // persistent trigger so keyboard focus returns to this exact order.
  const printCopy=()=>print({id:row.id,number:row.number,office,trigger:anchor.current.querySelector('button')})
  return <div ref={anchor} className="flex justify-end">
    <Actions triggerRef={ref} label={'Действия наряда № ' + row.number} items={[
      ...(step?.text?[{...step,onSelect:step.inspect?inspect:undefined}]:[]),
      ...(reply?[{text:'Ответить лаборатории',icon:ArrowRight,href:card}]:[]),
      ...(scan?[{text:row.scan_state==='replace'?'Заменить скан':'Загрузить скан',icon:Paperclip,href:toFiles}]:[]),
      ...(!reply&&step?.href!==card?[{text:'Открыть наряд',icon:Eye,href:card}]:[]),
      ...(canPayOrder(row,onPay)?[{text:'Оплата',icon:CreditCard,onSelect:()=>onPay(row)}]:[]),
      ...(office&&canPrint(row)?[{text:'Напечатать наряд',icon:Printer,onSelect:printCopy}]:[]),
      ...(onPay&&row.settlement?.balance>0&&row.settlement.invoice_id?[{text:'Открыть счёт',icon:Files,
        href:'#/documents/'+row.settlement.invoice_id+'?from='+encodeURIComponent(from)}]:[]),
      ...(office?[{text:'Документы наряда',icon:Files,href:route(row.id,from)+'&tab=docs'}]:[]),
      ...orderRemovalItems(row,onRemoval),
    ]}/>
  </div>
}

function OrdersTable({ rows, from, sort, onSort, office=false, showTeam=office, owner=false,filter,onPay,remember,search,onRemoval,csrf,refresh,packageSelection }) {
  const [paper,print]=useState(null)
  const [panel,width]=useRegisterWidth(!!rows.length)
  if (!rows.length) return <Empty icon={ClipboardList} title="Нарядов пока нет" message="Создайте наряд или измените параметры поиска." />
  const eligible=rows.filter(row=>row.can_package)
  const targetClinic=packageSelection?.clinic??eligible[0]?.package_clinic_id
  const mixedClinics=!packageSelection?.clinic&&eligible.some(row=>row.package_clinic_id!==targetClinic)
  const pageRows=mixedClinics?[]:eligible.filter(row=>row.package_clinic_id===targetClinic)
  const pageSelected=pageRows.filter(row=>packageSelection?.selected.has(row.id)).length
  const pageChecked=pageSelected>0&&(pageSelected===pageRows.length?'all':'some')
  const pageLabel='Выбрать доступные наряды на странице'
  const pageHint=mixedClinics?'Сначала отметьте наряд нужной клиники':pageLabel
  const pageToggle=<Checkbox aria-label={pageLabel} disabled={!pageRows.length||(!pageSelected&&packageSelection?.selected.size>=50)}
    checked={pageChecked==='all'?true:pageChecked==='some'?'indeterminate':false}
    onCheckedChange={()=>packageSelection.toggle(pageRows,pageChecked!=='all')}/>
  const separateWork=office&&width>=1060&&rows.some(r=>r.work)
  const separateDoctor=width>=980
  return <><div ref={panel} className="min-w-0 order-table-layout">
    {packageSelection&&<div className="order-package-mobile-all" title={pageHint}>
      {pageToggle}<span className="text-sm text-muted-foreground">{pageHint}</span>
    </div>}
    <Table aria-label="Наряды" className="office-orders">
    <TableHeader><TableRow>
      {packageSelection&&<TableHead className="package-check-cell w-12" data-required="" data-fixed-width="48" title={pageHint}>
        <span className="sr-only">Включить в счёт</span>{pageToggle}
      </TableHead>}
      <TableHead className={separateWork?'w-[8%]':'w-[22%]'}>Наряд</TableHead>
      {separateWork&&<TableHead className="w-[18%]">Работа</TableHead>}
      <TableHead>Клиника</TableHead>
      {separateDoctor&&<TableHead>Врач</TableHead>}
      {showTeam&&<TableHead>Исполнитель</TableHead>}
      <TableHead>Статус</TableHead>
      <TableHead className="w-24">Создан</TableHead>
      <TableHead className="w-24" aria-sort={sort === 'due' ? 'ascending' : undefined}>
        {onSort ? <Button variant="ghost" size="sm" className="-ml-2 text-xs" onClick={onSort}>Срок<ArrowDownUp /></Button> : 'Срок'}
      </TableHead>
      <TableHead className="w-32 text-right">Сумма</TableHead>
      <TableHead className="w-16"><span className="sr-only">Действия</span></TableHead>
    </TableRow></TableHeader>
    <TableBody>{rows.map(row => {
      const label=['№ '+row.number,row.title,office&&sourceName(row.source)].filter(Boolean).join(' · ')
      const step=showTeam?officeAction({row,from,owner,filter,csrf}):null
      const menu=<OrderMenu {...{row,from,office,showTeam,step,print,onPay,onRemoval}}/>
      const outsideClinic=Boolean(packageSelection?.clinic&&packageSelection.clinic!==row.package_clinic_id)
      const checked=packageSelection?.selected.has(row.id)
      const blocked=!checked&&(!row.can_package||outsideClinic||packageSelection?.selected.size>=50)
      const hint=outsideClinic?'Выбрана другая клиника':!row.can_package?
        'Наряд уже оформлен или пока недоступен для выставления счёта':undefined
      return <TableRow key={row.id} data-other-clinic={outsideClinic?'':undefined}
        onClickCapture={event=>remember?.(event,row)}>
      {packageSelection&&<TableCell className="package-check-cell" data-no-row-click="" title={hint}
        onClick={event=>{if(!blocked&&!event.target.closest('button'))packageSelection.toggle([row],!checked)}}>
        <Checkbox aria-label={'Включить в счёт наряд № '+row.number} checked={checked} disabled={blocked}
          onCheckedChange={value=>packageSelection.toggle([row],value===true)}/>
      </TableCell>}
      <TableCell className="office-id">
        <a data-row-link="" data-order-link={row.id} className="table-link" title={label} aria-label={label}
          href={route(row.id, from)}>№ {row.number}{(!office||!row.work&&!separateWork)&&' · '+row.title}</a>
        {row.priority==='urgent'&&<span className="block text-xs font-medium text-destructive">Срочный</span>}
        <PreviousOrder row={row}/>
        {office&&!separateWork&&<OrderWork row={row}/>}
        {!office&&<div className="text-xs text-muted-foreground">{sourceName(row.source)}</div>}
      </TableCell>
      {separateWork&&<TableCell>{row.work?<OrderWork row={row}/>:row.title||'—'}</TableCell>}
      <TableCell className="office-clinic">{row.clinic}{!separateDoctor&&row.doctor&&<small className="block text-muted-foreground"><span className="office-label">Врач · </span><OrderDoctor name={row.doctor}/></small>}</TableCell>
      {separateDoctor&&<TableCell><OrderDoctor name={row.doctor}/></TableCell>}
      {showTeam&&<TableCell className="office-worker">
        <span className="office-label">Исполнитель</span>
        {['new','waiting'].includes(row.status)&&(row.needs_plan||row.unpriced)?
          <span className="block whitespace-normal text-sm">Владелец<small className="block text-muted-foreground">
            {row.unpriced?'Согласовать цену':'Добавить план работ'}</small></span>:
          <RegisterTeam order={row} search={search} filtered={filter?.worker||filter?.assignment}/>}
      </TableCell>}
      <TableCell className="office-status"><OrderProgress row={row} office={showTeam}/>
        {row.work?.handed>0&&row.work.handed<=row.work.others&&
          <span className="mt-1 block text-sm">Сдано {row.work.handed} из {row.work.others+1}</span>}
        {step?.hint&&(step.statusHref?
          <a href={step.statusHref} className="mt-1 block text-xs text-muted-foreground hover:underline">{step.hint}</a>:
          <span className="mt-1 block text-sm">{step.hint}</span>)}
        {row.reply_requested&&<small className="block text-muted-foreground">Лаборатория ждёт ответ</small>}
        {!showTeam&&row.scan_state==='review'&&<a href={route(row.id,from)+(from?'&':'?')+'tab=files'}
          className="mt-1 block text-xs font-medium text-primary hover:underline">Скан на проверке</a>}
        {!showTeam&&row.scan_state==='replace'&&<small className="block text-muted-foreground">Нужна замена скана</small>}
      </TableCell>
      <TableCell className="office-created text-xs text-muted-foreground">
        <time dateTime={row.created_at} className="whitespace-nowrap" title={date(row.created_at,true)}>{date(row.created_at)}</time>
      </TableCell>
      <TableCell className="office-due text-xs text-muted-foreground"><span className="whitespace-nowrap">{date(row.due_on)}</span>
        {row.today_reason&&<span className="mt-1 block whitespace-normal text-foreground">{todayLabels[row.today_reason]}</span>}
      </TableCell>
      <TableCell className="office-total fin-value text-right"><OrderAmount row={row} from={from}/>
        {row.office_ready?.partial&&row.total>0&&<span className="mt-1 block text-xs font-normal text-muted-foreground">
          Готово на {rub(row.office_ready.amount)}</span>}
      </TableCell>
      <TableCell className="office-actions">{step?.inspect?
        <InspectItem key={row.office_check.id} row={row} csrf={csrf} refresh={refresh}>{menu}</InspectItem>:menu}</TableCell>
    </TableRow>})}</TableBody>
  </Table>
    </div>
    {paper&&<SinglePrint request={paper} close={()=>print(null)}/>}
  </>
}

const filters = [['all','Все'],['new','Новые'],['work','В работе'],['ready','Готовые'],['closed','Завершённые']]
const extraFilters = [['active','Активные'],['overdue','Просроченные'], ...Object.entries(statusLabels).filter(([key]) => !filters.some(([value]) => value === key))]

const officeFilters={...clearedFilters,sample_state:''}
const officeTabs=[['active','В работе'],['today','Сегодня'],['attention','Нужно действие'],['all','Все']]
const ownerTabs=[...officeTabs.slice(0,-1),['debt','С долгом'],officeTabs.at(-1)]
const officeChoices=[['unplanned','Нужен план'],['work','На производстве'],...filters.filter(([v])=>v!=='all'&&v!=='work'),
  ...extraFilters.filter(([v])=>v!=='active')]

function ClinicOrderFilters({clinic,value,change}) {
  const clinics=useQuery(clinic?null:'clinics')
  const doctors=useQuery('order-filter-doctors')
  const current=clinic||value.clinic_filter
  const options=(doctors.data||[]).filter(row=>!current||row.clinic_id===current)
  return <>
    {!clinic&&<Choice label="Клиника" value={current||'all'} onValueChange={id=>change({...value,clinic_filter:id==='all'?'':id,doctor_id:''})}
      options={[[ 'all','Все клиники' ],...(clinics.data||[]).map(row=>[row.id,row.name])]}/>}
    <Choice label="Врач" value={value.doctor_id||'all'} onValueChange={id=>change({...value,doctor_id:id==='all'?'':id})}
      options={[[ 'all','Все врачи' ],...options.map(row=>[row.id,current?row.name:row.name+' · '+row.clinic])]}/>
  </>
}

export function Orders({ params, production=false,clinic,createHref,office=false,owner=false,drafts=false,csrf,position }) {
  const [selected,setSelected]=useState(new Map())
  const [packageOpen,setPackageOpen]=useState(false)
  const selectedClinic=selected.values().next().value
  function togglePackageRows(rows,checked) {
    setSelected(current=>{
      const next=new Map(current)
      const clinic=current.values().next().value??rows[0]?.package_clinic_id
      for (const row of rows) {
        if (!checked) next.delete(row.id)
        else if (row.can_package&&next.size<50&&row.package_clinic_id===clinic)
          next.set(row.id,row.package_clinic_id)
      }
      return next
    })
  }
  const searchInput=useRef(null)
  const mobile=useIsMobile()
  const section = clinic ? clinicPath(clinic) : production ? '#/production' : '#/orders'
  const here=section+(params.size?'?'+params:'')
  const initialQuery = params.get('q') ?? ''
  const defaultStatus=production?'work':office?'active':'all'
  const status = params.get('status')==='drafts'?defaultStatus:params.get('status')||defaultStatus
  const showingDrafts=drafts&&params.get('tab')==='drafts'
  const sort = params.get('sort') ?? 'number'
  const page = Math.max(1, Number(params.get('page')) || 1)
  const doctorId = params.get('doctor_id')??''
  const clinicFilter=office&&!clinic?params.get('clinic_filter')||'':''
  const [query, setQuery] = useState(initialQuery)
  const [payment,setPayment]=useState(null)
  const [removal,setRemoval]=useState(null)
  const [recorded,setRecorded]=useState(null)
  const [filterOpen, setFilterOpen] = useState(false)
  const [filterStatus, setFilterStatus] = useState(status)
  const [filterSort, setFilterSort] = useState(sort)
  const worker=office?params.get('worker')||'':''
  const assignment=office?params.get('assignment')||'':''
  const scan_state=''
  const sample_state=''
  const activeFilters={worker,assignment,scan_state,sample_state,clinic_filter:clinicFilter,doctor_id:doctorId}
  const filtered=worker||assignment||scan_state||sample_state
  const [teamFilter,setTeamFilter]=useState(activeFilters)
  const filtersForPage={ q: initialQuery, status, sort, page, doctor_id:doctorId,clinic:clinic||clinicFilter||undefined,
    worker:worker||undefined,assignment:assignment||undefined,scan_state:scan_state||undefined,sample_state:sample_state||undefined }
  const result = useRegisterQuery('orders',filtersForPage,30000)
  const current=result.dataKey===JSON.stringify(filtersForPage)?result.data:null
  const {root,remember,rememberRow,fallback,clear,outside}=useOrderReturn(position,here,current?.rows)
  const change = (updates, replace=false) => {
    const next = new URLSearchParams(params)
    for (const [k,v] of Object.entries(updates)) {
      if (v === '' || (k === 'page' && v === 1) || (k === 'status' && v === defaultStatus)) next.delete(k)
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
  useEffect(()=>{
    if (!office||page<=1||!result.data||JSON.parse(result.dataKey).page!==page) return
    const last=Math.max(1,Math.ceil(result.data.count/20))
    if (page>last) change({page:last},true)
  },[office,page,result.data,result.dataKey])
  function selectWorker(value) {
    setQuery('')
    change({...value,q:'',doctor_id:'',status:'all',page:1,sort:'due',sample_state:'',tab:''})
  }
  function selectTab(value) {
    if (value==='drafts') change({tab:'drafts',...(initialQuery!==query.trim()&&{q:query.trim(),page:1})})
    else change({...(showingDrafts&&{tab:''}),status:value,page:value===status?page:1})
  }
  const createOrder=!production&&(!clinic||createHref)&&<Button asChild className="register-create ml-auto">
    <a href={createHref||newOrder}><Plus />{office?'Новый наряд':'Создать наряд'}</a>
  </Button>
  const choices=office?officeChoices:extraFilters
  const primary=office?(owner?ownerTabs:officeTabs):filters
  const tabs = primary.some(([key]) => key === status) ? primary : [...primary, [status, choices.find(([v]) => v === status)?.[1] ?? status]]
  return <>
    {!clinic&&<Heading title={office?'Наряды':production?'Производство':'Наряды'} description={production?'Наряды и производственные операции':null} />}
    {office&&<RecordedPayment payment={recorded} clear={()=>{setRecorded(null);clear()}}/>}
    {removal&&<OrderRemoval decision={removal} close={()=>setRemoval(null)} csrf={csrf} onDone={result.refresh}/>}
    <OfficeDraftList enabled={drafts} csrf={csrf} active={showingDrafts}>{(draftTab,draftRows)=>
    <section className="panel" ref={root} aria-label="Реестр нарядов">
      {showingDrafts?<div className="toolbar">{createOrder}</div>:<>
      <form className="toolbar" role="search" onSubmit={event => { event.preventDefault(); change({ q: query.trim(), page: 1 },true) }}>
        <SearchBox inputRef={searchInput} value={query} maxLength={100} onChange={event => setQuery(event.target.value)} placeholder={mobile?'Поиск':office?'Номер, зуб, работа, клиника, врач или исполнитель':'Номер, зуб, работа, клиника или врач'}/>
        <FilterPopover open={filterOpen} onOpenChange={open => { setFilterOpen(open); if (open) { setFilterStatus(status); setFilterSort(sort);setTeamFilter(activeFilters) } }}>
          <>
            <div className="filters-body">
              {office&&<ClinicOrderFilters clinic={clinic} value={teamFilter} change={setTeamFilter}/>}
              {office&&<AssignmentFilter hideScans value={teamFilter} change={setTeamFilter}/>}
              <FilterGroup label="Статус" values={[...primary, ...choices]} value={filterStatus} onChange={setFilterStatus} />
              <FilterGroup label="Сортировка" values={[[ 'number', 'Новые сверху' ],[ 'due', 'По сроку' ]]} value={filterSort} onChange={setFilterSort} />
            </div>
            <div className="filter-buttons">
              <Button type="button" variant="outline" onClick={() => { setFilterSort('number'); setFilterStatus(defaultStatus);setTeamFilter({...officeFilters,clinic_filter:'',doctor_id:''} ) }}>Сбросить</Button>
              <Button type="button" onClick={() => { change({ status: filterStatus, sort: filterSort, page: 1,...teamFilter }); setFilterOpen(false) }}>Применить</Button>
            </div>
          </>
        </FilterPopover>
        <span data-order-columns="" className="empty:hidden"/>
        {createOrder}
      </form>
      {office&&selected.size>0&&<div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-b px-5 py-3">
        <p className="text-sm text-muted-foreground" aria-live="polite">Выбрано нарядов · {selected.size}</p>
        <div className="flex flex-wrap gap-2">
          <Button type="button" variant="outline" onClick={()=>setSelected(new Map())}><Eraser/>Снять выбор</Button>
          <Button type="button" onClick={()=>setPackageOpen(true)}><Files/>Выставить общий счёт</Button>
        </div>
      </div>}
      <OrderLookup value={query} choose={q=>{setQuery(q);change({q,page:1},true)}}/>
      {office&&!clinic&&<WorkerSuggestions value={query} select={selectWorker}/>}
      {outside&&<div role="status" className="border-y bg-muted px-5 py-3 text-sm">
        {outside.paid&&status==='debt'?'Долг по наряду № '+outside.number+' погашен.':
          'Наряда № '+outside.number+' больше нет на этой странице.'}{' '}
        <a className="table-link" ref={fallback} href={route(outside.id,here)}>Открыть наряд</a>
      </div>}
      </>}
      <Tabs value={showingDrafts?'drafts':status} onValueChange={selectTab} className="gap-0">
        <TabsList className={office?'line-tabs office-tabs':'line-tabs'} aria-label="Статус наряда">
          {tabs.map(([key,label]) => <TabsTrigger key={key} value={key}>{label}</TabsTrigger>)}
          {draftTab}
        </TabsList>
        {showingDrafts?<TabsContent value="drafts">{draftRows}</TabsContent>:<TabsContent value={status}>
      <Result state={result}>{data => <>
        {owner&&data.debt!=null&&<div className="flex flex-wrap items-baseline justify-between gap-2 border-b px-5 py-3 text-sm">
          <span>Нарядов с долгом · {data.count}</span><strong className="fin-value">К оплате {rub(data.debt)}</strong>
        </div>}
        {office&&initialQuery&&status!=='all'&&<div className="flex flex-wrap items-center gap-x-3 border-b px-5 py-2 text-sm">
          <span aria-live="polite">Найдено в этой вкладке · {data.count}</span>
          <Button size="sm" variant="link" onClick={()=>change({status:'all',page:1})}>Искать во всех статусах</Button>
        </div>}
        {filtered&&<div className="flex flex-wrap items-center gap-x-4 gap-y-1 border-b px-5 py-2 text-sm">
          <span className="break-words">{assignmentSummary(activeFilters,data.worker_name)} · Найдено {data.count}</span>
          <Button size="sm" variant="link" onClick={()=>change({...officeFilters,page:1})}>{sample_state?'Сбросить фильтры':scan_state?'Сбросить фильтры по заданиям и сканам':'Сбросить фильтр по заданиям'}</Button>
        </div>}
        {clinicFilter&&<Button size="sm" variant="link" onClick={()=>change({clinic_filter:'',doctor_id:'',page:1})}>Сбросить фильтр по клинике</Button>}
        {data.doctor&&<div className="flex items-center gap-3 border-b px-5 py-2 text-sm">
          <span>{data.doctor}</span><Button variant="ghost" size="sm" onClick={()=>change({doctor_id:'',page:1})}>Сбросить фильтр по врачу</Button>
        </div>}
        {!data.rows.length&&(filtered||initialQuery||doctorId||clinicFilter)?<Empty icon={ClipboardList} title="Подходящих нарядов нет"
          message="Проверьте выбранные фильтры и текст поиска."/>:
          !data.rows.length&&office&&status==='attention'?<Empty icon={ClipboardList} title="Сейчас от вас ничего не требуется"/>:
          !data.rows.length&&office&&status==='today'?<Empty icon={CalendarClock} title="На сегодня нет сроков, визитов и выдач"/>:
          !data.rows.length&&owner&&status==='debt'?<Empty icon={ClipboardList} title="Нарядов с долгом нет"/>:
          <OrdersTable office={office} owner={owner} remember={remember} onPay={office?setPayment:undefined} csrf={csrf} refresh={result.refresh}
            onRemoval={office?setRemoval:undefined} filter={filtersForPage} search={initialQuery} rows={data.rows} from={here}
            packageSelection={office?{selected,clinic:selectedClinic,toggle:togglePackageRows}:null}
            sort={sort} onSort={() => change({sort: sort === 'due' ? 'number' : 'due',page:1})} />}
        {data.count > 0 && <div className="flex flex-wrap items-center justify-between gap-2 border-t px-5 py-3">
          <span className="text-sm text-muted-foreground">{(page-1)*20+1}–{Math.min(page*20,data.count)} из {data.count}</span>
          <div className="flex gap-2">
            <Button size="icon-sm" variant="outline" aria-label="Предыдущая страница" disabled={page<=1} onClick={() => change({page:page-1})}><ChevronLeft /></Button>
            <Button size="icon-sm" variant="outline" aria-label="Следующая страница" disabled={page*20>=data.count} onClick={() => change({page:page+1})}><ChevronRight /></Button>
          </div>
        </div>}
      </>}</Result>
        </TabsContent>}
      </Tabs>
    </section>
    }</OfficeDraftList>
    {packageOpen&&selected.size>0&&<Suspense fallback={<p role="status">Загружаем предпросмотр…</p>}>
      <OrderPackageDialog clinic={selectedClinic} orders={[...selected.keys()]} csrf={csrf} from={here} close={()=>setPackageOpen(false)}/>
    </Suspense>}
    {payment&&<OrderPaymentDialog row={payment} csrf={csrf} close={()=>setPayment(null)} refresh={result.refresh}
      onRecorded={receipt=>{
        rememberRow(payment,receipt.settled??(receipt.amount===payment.settlement.balance))
        setRecorded(receipt)
      }}/>}
  </>
}

function OrderLine({index,row,update,isLabStaff,canPrice,remove,line,repricing,previous,issue,sharedGrid=false}) {
  const hint=useId()
  const conflicts=[...issue.teeth]
  const {catalog,teeth:text='',count='1',basis='',price='0'}=row
  const {kind,teeth,error,byTeeth,automatic,quantity,unitPrice,valid,partial,excess}=entryLine(row)
  const chooseKind=catalog?.journal_kind==='ask'
  const rules=workFields(catalog,catalog?kind:undefined)
  const missingFields=neededFields(catalog,catalog?kind:undefined,{...row,teeth:!error&&teeth.length})
  const custom=!!row.one_time?.length
  const editor=canPrice&&catalog?officePriceWork(row):null
  const setText=value=>update({teeth:value})
  const change=n=>setText((teeth.includes(n)?teeth.filter(t=>t!==n):[...teeth,n]).join(' '))
  return <section aria-label={'Работа '+(index+1)} className={'@container space-y-3 '+(sharedGrid?'':'border-t pt-4 first:border-t-0 first:pt-0')}>
    <div className="flex items-center justify-between gap-3">
      <strong className="min-w-0 text-sm [overflow-wrap:anywhere]">{index+1}. {catalog?catalog.name+' · '+catalog.sku:'Работа вне прайса'}
        {isLabStaff&&catalog&&<PlanHint steps={catalog.template_steps}/>}
      </strong>
      {!sharedGrid&&<DeleteButton size="icon" aria-label={'Удалить позицию '+(index+1)} onClick={remove}/>}
    </div>
    <PriceReview row={row} update={update}/>
    <div className="order-line-fields">
      <Field label="Конструкция" name={'name'+index} required maxLength={120} value={catalog?.name??row.name??''} onChange={e=>update({name:e.target.value})} readOnly={!!catalog}/>
      {chooseKind&&<Choice required label="Единица расчёта" name={'unit_mode'+index} value={basis} placeholder="Выберите конструкцию"
        options={[['single','Отдельные изделия'],['bridge','Мост по звеньям'],['model','Модель без зубов']]}
        onValueChange={basis=>update({basis})}/>}
      {rules.material!=='hidden'&&<PresetField name={'material'+index} value={catalog?.material||row.material||''}
        onValueChange={material=>update({material})} readOnly={!!catalog?.material}/>}
      {rules.shade!=='hidden'&&<PresetField shade name={'shade'+index} value={row.shade||''} onValueChange={shade=>update({shade})}/>}
      <Field className="line-quantity" label={explicitQuantity(kind)?quantityLabel(catalog.unit):kind==='bridge'?'Звеньев в мосте':'Количество'} name={'quantity'+index}
        type="number" value={automatic||chooseKind&&kind==='model'?quantity:count}
        onChange={event=>update({count:event.target.value,manual_count:true})} readOnly={chooseKind&&kind==='model'}
        min={kind==='bridge'?2:1} max={kind==='single'?20:100} required/>
      {(isLabStaff||catalog)&&<Field className="line-price" label={custom?'Тариф за ед., ₽':'Цена за ед., ₽'} name={'price'+index} value={catalog?(repricing?'…':(unitPrice/100).toFixed(2)):price}
        onChange={e=>update({price:e.target.value})} inputMode="decimal" required readOnly={!!catalog}/>}
      {!catalog&&<Choice label="Единица расчёта" name={'unit_mode'+index} required value={basis} onValueChange={basis=>update({basis})}
        placeholder="Выберите способ расчёта" options={[[ 'single','Отдельные изделия' ],[ 'bridge','Звенья моста' ],[ 'set','Комплект' ],[ 'service','Услуга' ]]}/>}
      {catalog&&rules.implant_system!=='hidden'&&<Field label="Система импланта" name={'implant_system'+index} maxLength={100}
        value={row.implant_system||''} onChange={e=>update({implant_system:e.target.value})}/>}
    </div>
    {explicitQuantity(kind)&&<Field label={contentLabel(kind)} name={'work_content'+index} maxLength={300}
      value={row.work_content||''} onChange={e=>update({work_content:e.target.value})}/>}
    {kind!=='model'&&<div className="space-y-3">
      <div className="flex flex-wrap items-end gap-x-5 gap-y-2">
        <FdiField name={'teeth'+index} value={text} error={error} change={setText}/>
        <p className="pb-2 text-sm text-muted-foreground">{sharedGrid?'Здесь можно уточнить номера зубов.':'Выберите зубы на схеме или введите номера.'}{teeth.length>0&&' Выбрано '+teeth.length}</p>
      </div>
      {valid&&(partial||excess)&&<QuantityMismatch kind={kind} quantity={quantity} selected={teeth.length} index={index} update={update}/>}
      {!sharedGrid&&<ToothGrid teeth={teeth} disabled={!!error} toggle={change} conflicts={conflicts} conflictId={hint}/>}
      {conflicts.length>0&&<p id={hint} className="text-sm font-medium text-destructive">
        {conflicts.length===1?'Зуб ':'Зубы '}{conflicts.join(', ')} · также в {issue.others.size===1?'работе':'работах'} № {[...issue.others].join(', ')}.
        {sharedGrid?' Проверьте номера в поле «Зубы FDI».':' Нажмите на лишний номер, чтобы снять отметку.'}
      </p>}
      {!kind&&teeth.length>0&&<p className="text-sm text-amber-900">Выберите единицу расчёта. От неё зависят количество и сумма.</p>}
      {!!kind&&teeth.length>0&&!byTeeth&&<p className="text-sm text-muted-foreground">Количество для расчёта укажите отдельно.</p>}
    </div>}
    {chooseKind&&kind==='model'&&text&&<p className="text-sm text-amber-900">Номера зубов не войдут в наряд на модель. Для возврата к ним измените единицу расчёта.</p>}
    {kind&&!error&&<div className="rounded-lg border bg-muted/30 px-4 py-3 text-sm" aria-live="polite">
      {!valid?<p className="text-amber-900">{kind==='bridge'?'Для моста нужны минимум два звена.':'Проверьте количество изделий.'}</p>:
        custom?<div className="space-y-1">
          {repricing?'Проверяем цену…':line.stale?'Проверьте разовую цену':<>
            {line.parts.map(part=><p key={part.number}>
              {part.label} · {part.free?'Без оплаты':part.base?rub(part.base+part.change):'Нужна оценка'}
              {!part.free&&(part.custom?' · разовая цена':line.bp?' · '+ruleText(line.bp):'')}
            </p>)}
            {line.parts.every(part=>part.base||part.free)&&<p className="font-semibold">Итого за работу · {rub(line.amount)}</p>}
          </>}
        </div>:<p>{kind==='single'?'Отдельных изделий · '+quantity:kind==='bridge'?'Один мост · звеньев '+quantity:'Одна позиция'}
          {(isLabStaff||catalog)&&<strong className="ml-3">{catalog&&repricing?'Проверяем цену…':unitPrice===null?'Проверьте цену':unitPrice>0?
            quantity+' × '+rub(unitPrice)+(line?.change?' '+(line.change>0?'+ ':'− ')+rub(Math.abs(line.change)):'')+' = '+rub(line?.amount??unitPrice*quantity):'Нужна оценка'}</strong>}</p>}
      {catalog&&!custom&&!repricing&&<p className="mt-1 text-muted-foreground">
        {catalog.pricing_source==='doctor'?'Тариф врача':catalog.pricing_source==='contract'?'Прайс клиники':'Общий прайс'}
        {!!line?.bp&&' · '+ruleText(line.bp)}
        {previous!=null&&previous!==catalog.price&&' · Раньше за единицу '+rub(previous)}
      </p>}
    </div>}
    {editor&&(editor.rate.can_override||custom)&&<div className="space-y-2 text-sm">
      <OneTimePrice {...editor} office disabled={repricing||officeRevision(row)}
        onChange={values=>update({one_time:values.length?values:undefined})}/>
    </div>}
    {!!missingFields.length&&<p className="text-sm text-muted-foreground">Для приёмки укажите {missingFields.join(', ')}.</p>}
  </section>
}

// Rebuild each row from the destination price list. Free text, old amounts,
// sample keys and saved revisions must never be copied between clinics.
function KeepWorks({rows,next,apply}) {
  const ids=[...new Set(rows.map(r=>r.catalog.id))].join(',')
  const state=useQuery('catalog',{clinic:next.id,doctor_id:next.doctor||'',reprice:ids})
  if (state.loading) return <p role="status" className="text-sm">Проверяем цены новой клиники…</p>
  if (state.error) return <div className="space-y-2">
    <Problem>{state.error}</Problem>
    <Button type="button" variant="outline" onClick={state.refresh}>Проверить цены ещё раз</Button>
  </div>
  const fresh=new Map(state.data.rows.map(c=>[c.id,c]))
  const works=[]
  for (const row of rows) {
    const catalog=fresh.get(row.catalog.id)
    if (!catalog||catalog.journal_kind!==row.catalog.journal_kind||catalog.unit!==row.catalog.unit)
      return <Problem>Работа «{row.catalog.name}» изменилась или недоступна. Вернитесь к наряду и проверьте её.</Problem>
    const {kind,teeth,error,quantity,valid,automatic}=entryLine(row)
    if (error||!valid||catalog.journal_kind==='ask'&&!['single','bridge','model'].includes(kind))
      return <Problem>Чтобы оставить работу «{catalog.name}», вернитесь к наряду и проверьте {error?'номера зубов':!kind?'единицу расчёта':'количество'}.</Problem>
    works.push({catalog,teeth:kind==='model'?'':teeth.join(' '),
      count:automatic?(kind==='bridge'?'':'1'):String(quantity),
      ...(row.manual_count&&{manual_count:true}),
      ...(catalog.journal_kind==='ask'?{basis:kind}:{})})
  }
  const before=officeReview(rows),after=officeReview(works)
  if (after.problem) return <Problem>{after.problem}</Problem>
  return <div className="space-y-3 rounded-lg border p-4 text-sm">
    <p className="font-semibold">Можно оставить из прайса</p>
    <ul className="space-y-2 [overflow-wrap:anywhere]">
      {works.map((work,i)=>{
        const {quantity,teeth}=entryLine(work)
        return <li key={rows[i].key}>
          {work.catalog.name} × {quantity}
          {!!teeth.length&&<span className="text-muted-foreground"> · {teeth.length===1?'зуб':'зубы'} {teeth.join(', ')}</span>}
        </li>
      })}
    </ul>
    {rows.some(r=>r.one_time?.length)&&<p>Разовые цены и причины изменений не перенесутся.</p>}
    <p aria-live="polite">{after.priced?<>{before.priced&&!before.problem&&before.total!==after.total&&
      <span className="text-muted-foreground">Было {rub(before.total)} · </span>}
      <strong>Станет {rub(after.total)}</strong></>:'Для новой клиники нужна оценка'}</p>
    <Button type="button" className="w-full max-lg:min-h-11" onClick={()=>apply(works.map(work=>({...work,key:crypto.randomUUID()})))}>
      Оставить работы и зубы
    </Button>
  </div>
}

export function NewOrder(props) {
  const {params,user}=props
  if (!params.has('draft')) return <OrderForm {...props}/>
  if (!managesClinics(user.role)||user.journal||user.portal_pricing)
    return <Problem>Черновик недоступен в этом кабинете.</Problem>
  return <OfficeResume id={params.get('draft')}>{record=><OrderForm {...props} initial={record}/>}</OfficeResume>
}

function OrderForm({ user, csrf, params,initial }) {
  const saved=initial?.body
  const isLabStaff=managesClinics(user.role)
  const pickupId=saved?saved.pickup:params.get('pickup')
  const pickup=useQuery(pickupId?'logistics-item':null,pickupId?{id:pickupId}:{})
  const clinics = useQuery(isLabStaff ? 'clinics' : null)
  const mutation = useMutation(csrf)
  const formElement=useRef(null)
  const [selectedClinic,setSelectedClinic]=useState(user.clinic_id??saved?.clinic??params.get('clinic')??'')
  const [nextClinic,setNextClinic]=useState(null)
  const [assignment,setAssignment]=useState(saved?.assignment||'')
  const [linkSkipped,setLinkSkipped]=useState(false)
  const [scanLink,setScanLink]=useState({url:saved?.source_url||'',expired:saved?.link_expired})
  const [switchSource,askSwitch]=useState(false)
  const [scanIssues,setScanIssues]=useState(()=>saved?.scan_issue?[{key:'',reason:'До сохранения часть сканов не прошла проверку. Сверьте список и прикрепите недостающие файлы.'}]:[])
  const [doctorChoice,resetDoctorChoice]=useState(0)
  const [formVersion,resetForm]=useState(0)
  const from=formVersion===0?params.get('from'):null
  const back=pickupId?'#/logistics/'+pickupId:isClinicActivityPath(from)?from:'#/orders'
  const [sourceKind,chooseSource]=useState(saved?.source||'digital')
  const [branch,setBranch]=useState(saved?.branch?{id:saved.branch,restoring:true}:null)
  const [collect,setCollect]=useState(false)
  const [collectionReview,setCollectionReview]=useState(null)
  const checkCollection=collect&&sourceKind==='physical'&&user.role==='clinic'&&collectionReview
  const [pickedDoctor,setDoctor]=useState(saved?.doctor_id??null)
  const [manual,setManual]=useState(!!saved?.manual)
  const [doctorName,setDoctorName]=useState(saved?.doctor||'')
  const [due,setDue]=useState(saved?.due||'')
  const [titleText,setTitleText]=useState(saved?.title||'')
  const [urgency,setUrgency]=useState(saved?.priority||'normal')
  const portal=!!(user.journal||user.portal_pricing)
  const simple=isLabStaff&&!portal
  const initialRows=()=>simple?[]:[{key:crypto.randomUUID()}]
  const [rows, setRows] = useState(()=>saved?.rows??initialRows())
  const [activeTooth,setActiveTooth]=useState(()=>entryLine(saved?.rows?.[0]??{}).teeth[0]??null)
  const [batchTeeth,setBatchTeeth]=useState(null)
  const [appliedTeeth,setAppliedTeeth]=useState(false)
  const [batchProblem,setBatchProblem]=useState('')
  const [editWithoutTooth,setEditWithoutTooth]=useState(false)
  const [bridgeKey,setBridgeKey]=useState(null)
  const [expandedKey,setExpandedKey]=useState(null)
  const [adjustment,setAdjustment]=useState(saved?.adjustment??null)
  const review=portal?null:officeReview(rows,adjustment)
  const reviewedPairs=useToothReview(simple?[]:rows,portal)
  const pairs=simple?{...reviewedPairs,issues:rows.map(()=>({teeth:new Set(),others:new Set()}))}:reviewedPairs
  const [samples,setSamples]=useState(saved?.samples||{mode:'pending'})
  const physical=simple&&!pickupId&&saved?.source==='physical'&&samples.mode!=='pending'
  const digital=simple&&!pickupId&&Boolean(saved?.file_count||saved?.source_url||saved?.scan_issue)
  const clinicDigital=user.role==='clinic'&&!pickupId&&sourceKind==='digital'
  const scans=useClinicScans(csrf,mutation)
  const busy=mutation.pending||!!scans.upload||!!scans.uncertain
  const pieces=physical?rows.flatMap((row,index)=>{
    const {kind,teeth,quantity,error,valid}=entryLine(row)
    if (!valid||error) return []
    return Array.from({length:kind==='single'?quantity:1},(_,i)=>{
      const tooth=kind==='single'?teeth[i]:teeth.join(', ')
      return {id:row.key+'/'+(tooth||'#'+i),label:[row.catalog?.name||'Работа '+(index+1),
        tooth?'Зубы '+tooth:'Изделие '+(i+1)].join(' · ')}
    })
  }):[]
  const keys=pieces.map(p=>p.id)
  const kinds=pieces.map(()=>'physical')
  const transfer=useCadTransfer()
  const doctorId=user.clinic_doctor_id||pickedDoctor||(pickedDoctor===null&&pickupId&&pickup.data?.requested_doctor_id)||''
  const clinic=pickupId?pickup.data?.clinic_id||saved?.clinic:selectedClinic
  const check=useClinicReference(clinic,saved?.reference,{office:true,enabled:isLabStaff})
  const {reference}=check
  const rates=useOfficeRates(rows,setRows,clinic,doctorId,!portal)
  function pickClinic(id,doctor=null,doctorLabel='') {
    if (selectedClinic&&selectedClinic!==id) {
      const clinic=clinics.data.find(c=>c.id===id)
      const duplicate=clinics.data.some(c=>c.id!==id&&c.name===clinic.name)
      const label=[clinic.name,duplicate&&(clinic.inn?'ИНН '+clinic.inn:id.slice(0,6)),doctorLabel].filter(Boolean).join(' · ')
      setNextClinic({id,doctor,label})
      return
    }
    if (doctor) {
      if (samples.mode==='existing') setSamples({mode:'pending'})
      setDoctor(doctor)
      setManual(false)
      setDoctorName('')
      resetDoctorChoice(n=>n+1)
    }
    setSelectedClinic(id)
  }
  const {draft,files,missing,changeFiles,release,progress}=useOfficeDraft(initial,csrf,simple?{
    adjustment,
    clinic,branch:branch?.id||'',doctor_id:doctorId,doctor:doctorName,manual:manual||undefined,due,title:titleText,
    reference,priority:urgency,source:pickupId?'physical':sourceKind,pickup:pickupId||'',rows,samples,assignment,
    source_url:digital?scanLink.url:'',link_expired:digital&&!!scanLink.expired,
    ...(digital&&scanIssues.length>0&&{scan_issue:true}),
  }:null)
  const reusable=nextClinic&&simple?rows.filter(row=>row.catalog):[]
  function changeClinic(works) {
    setAdjustment(null)
    setSelectedClinic(nextClinic.id)
    setDoctor(nextClinic.doctor)
    setNextClinic(null)
    setBranch(null)
    setRows(works)
    setAppliedTeeth(false)
    setActiveTooth(null)
    setBatchTeeth(null)
    setBatchProblem('')
    setEditWithoutTooth(false)
    setBridgeKey(null)
    setExpandedKey(null)
    setAssignment('')
    setLinkSkipped(false)
    setScanLink({url:''})
    changeFiles([],0)
    setScanIssues([])
    chooseSource('digital')
    setSamples({mode:'pending'})
    setDue('')
    setDoctorName('')
    setManual(false)
    setTitleText('')
    setUrgency('normal')
    check.change('')
    resetForm(v=>v+1)
    mutation.setError('')
    // The old clinic's activity page is no longer a valid return destination.
    if (from||params.has('clinic')) history.replaceState(history.state,'','#/orders/new'+(draft.id?'?draft='+draft.id:''))
  }
  const waitForLink=digital&&linkWait(scanLink,files.length)
  const quantityBlocked=rows.some(row=>{
    if (portal&&row.catalog) return false
    const {partial,excess}=entryLine(row)
    return excess||partial&&!simple
  })
  const blocked=quantityBlocked||!check.ready||pairs.blocked||rates.blocked||simple&&(!!waitForLink||!draft.ready()||!!branch?.restoring||rows.some(officeRevision)||progress.pending||
    !pickupId&&sourceKind==='digital'&&missing>0)
  function readAssignment(text) {
    const value=digital&&text.length>assignment.length+1?stripScanLinks(text):text
    setLinkSkipped(value!==text)
    setAssignment(value)
  }
  const quote=usePortalBasket(rows,portal,pickupId?pickup.data?.clinic_id:selectedClinic,doctorId)
  function initialRowIsBlank() {
    if (rows.length!==1 || rows[0].catalog || !formElement.current) return false
    const data=fields(formElement.current)
    return ['name','teeth','material','shade','unit_mode'].every(key=>!data[key+'0']) && data.quantity0==='1' && (!isLabStaff || data.price0==='0')
  }
  function addCatalog(items) {
    const base=initialRowIsBlank()?[]:rows
    setBatchProblem('')
    if (batchTeeth&&(batchTeeth.length===0||items.some(catalog=>catalog.journal_kind==='model'))) {
      setBatchProblem(batchTeeth.length?'Модель добавьте через «Работа без номера».':'Отметьте зубы на схеме.')
      return false
    }
    if (batchTeeth) {
      const byId=new Set(items.map(item=>item.id))
      const duplicate=base.flatMap(row=>byId.has(row.catalog?.id)?entryLine(row).teeth.filter(tooth=>batchTeeth.includes(tooth)):[])
      if (duplicate.length) {
        setBatchProblem('Эта работа уже есть на зубах '+[...new Set(duplicate)].join(', ')+'. Снимите эти отметки и повторите.')
        return false
      }
    }
    const added=items.map(catalog=>{
      const row=portalRow(catalog)
      const selected=batchTeeth??(activeTooth?[activeTooth]:[])
      return simple&&selected.length&&catalog.journal_kind!=='model'
        ?{...row,teeth:selected.join(' '),...(catalog.journal_kind==='ask'&&selected.length>1&&{basis:'single'})}
        :row
    })
    const next=[...base]
    for (const row of added) {
      const entry=entryLine(row)
      const same=simple&&entry.kind==='single'&&entry.teeth.length&&next.findIndex(previous=>
        previous.catalog?.id===row.catalog?.id&&entryLine(previous).kind==='single'&&entryLine(previous).automatic&&
        !previous.shade&&!previous.material&&!previous.implant_system&&!previous.work_content&&!previous.one_time?.length&&
        !entry.teeth.some(tooth=>entryLine(previous).teeth.includes(tooth)))
      if (typeof same==='number'&&same>=0) {
        const previous=next[same]
        row.key=previous.key
        next[same]={...previous,teeth:[...entryLine(previous).teeth,...entry.teeth].join(' ')}
      } else next.push(row)
    }
    const issued=batchTeeth?next.reduce((sum,row)=>{
      const {kind,quantity}=entryLine(row)
      return sum+(kind==='single'&&quantity>0?quantity:1)
    },0):0
    if (next.length>20||issued>20) {
      if (batchTeeth) setBatchProblem('В наряде может быть до 20 выдаваемых изделий. Снимите лишние отметки.')
      return false
    }
    if (simple) {
      setExpandedKey(added[0]?.key??null)
      setAppliedTeeth(true)
      setBridgeKey(null)
      if (added.length===1&&added[0].catalog.journal_kind==='model') {
        setActiveTooth(null)
        setEditWithoutTooth(true)
      }
    }
    setRows(next)
    return true
  }
  function addCustom() {
    if (initialRowIsBlank()) {
      formElement.current.elements.namedItem('name0')?.focus()
      return
    }
    const selected=batchTeeth??(activeTooth?[activeTooth]:[])
    if (batchTeeth&&selected.length+rows.reduce((sum,row)=>{
      const {kind,quantity}=entryLine(row)
      return sum+(kind==='single'&&quantity>0?quantity:1)
    },0)>20) {
      setBatchProblem('В наряде может быть до 20 выдаваемых изделий. Снимите лишние отметки.')
      return
    }
    const index=rows.length
    const key=crypto.randomUUID()
    setBatchProblem('')
    setRows([...rows,simple&&selected.length?{key,teeth:selected.join(' '),basis:'single'}:{key}])
    if (simple) {
      setExpandedKey(key)
      setAppliedTeeth(true)
    }
    requestAnimationFrame(()=>formElement.current?.elements.namedItem('name'+index)?.focus())
  }
  function chooseNoTooth() {
    setAppliedTeeth(false)
    setActiveTooth(null)
    setBridgeKey(null)
    setExpandedKey(null)
    setEditWithoutTooth(true)
    setBatchTeeth(null)
    setBatchProblem('')
    requestAnimationFrame(()=>document.getElementById('order-work-target')?.focus())
  }
  const workLines=simple?rows.map(entryLine):[]
  const assignedTeeth=[...new Set(workLines.flatMap(line=>line.teeth))]
  const bridgeRow=bridgeKey&&rows.find(row=>row.key===bridgeKey)
  function chooseWorkTooth(number,event) {
    if (bridgeRow) {
      const {teeth}=entryLine(bridgeRow)
      const next=teeth.includes(number)?teeth.filter(tooth=>tooth!==number):[...teeth,number]
      setRows(rows.map(row=>row.key===bridgeRow.key?{...row,teeth:next.join(' '),manual_count:false}:row))
      return
    }
    const extend=event.ctrlKey||event.metaKey||event.shiftKey
    setBatchProblem('')
    if (!extend&&(appliedTeeth||!batchTeeth)) {
      const match=rows.findLastIndex((row,index)=>row.key===expandedKey&&workLines[index].teeth.includes(number))
      const index=match<0?workLines.findLastIndex(line=>line.teeth.includes(number)):match
      if (index>=0) {
        const teeth=workLines[index].teeth
        setActiveTooth(teeth.length===1?number:null)
        setBatchTeeth(teeth.length>1?teeth:null)
        setExpandedKey(rows[index].key)
        setEditWithoutTooth(false)
        setAppliedTeeth(true)
        return
      }
    }
    if (extend||batchTeeth&&!appliedTeeth) {
      const selected=appliedTeeth?[]:batchTeeth??(activeTooth?[activeTooth]:[])
      const next=selected.includes(number)?selected.filter(tooth=>tooth!==number):[...selected,number]
      const exact=next.length?workLines.findLastIndex(line=>line.teeth.length===next.length&&next.every(tooth=>line.teeth.includes(tooth))):-1
      setActiveTooth(null)
      setBatchTeeth(next)
      setExpandedKey(exact>=0?rows[exact].key:null)
      setEditWithoutTooth(false)
      setAppliedTeeth(false)
      return
    }
    const clear=!appliedTeeth&&activeTooth===number
    setAppliedTeeth(false)
    setBatchTeeth(null)
    setExpandedKey(null)
    setEditWithoutTooth(clear)
    setActiveTooth(clear?null:number)
  }
  function toggleBatchTeeth() {
    setBatchProblem('')
    setBridgeKey(null)
    setExpandedKey(null)
    setEditWithoutTooth(false)
    setBatchTeeth(batchTeeth&&!appliedTeeth?null:!appliedTeeth&&activeTooth?[activeTooth]:[])
    setActiveTooth(null)
    setAppliedTeeth(false)
  }
  function submit(event) {
    event.preventDefault()
    const form = fields(event.currentTarget)
    if (busy||blocked||checkCollection||quote.blocked||!rows.length||simple&&review.problem||clinicDigital&&scans.invalid) return
    const accept=simple&&event.nativeEvent.submitter?.value==='accept'
    if (accept&&(!review.ready||digital&&scanIssues.length>0)) return
    let units=0
    for (const [index,row] of rows.entries()) {
      if (portal&&row.catalog) {
        units+=quote.lines[row.key].units
        continue
      }
      const {kind}=entryLine(row)
      if (!kind) return mutation.setError('Работа '+(index+1)+'. Выберите единицу расчёта.')
      const {values,error}=readFdi(form['teeth'+index]||'',kind)
      if (error) {
        mutation.setError('Работа '+(index+1)+'. '+error)
        formElement.current.elements.namedItem('teeth'+index)?.focus()
        return
      }
      form['teeth'+index]=values.join(' ')
      const quantity=Number(form['quantity'+index])
      if (kind==='bridge'&&quantity<2) return mutation.setError('Для моста нужны минимум два звена.')
      units+=kind==='single'?quantity:1
    }
    if (units>20) return mutation.setError('В наряде может быть до 20 выдаваемых изделий.')
    const items = rows.map(({catalog}, index) => portal&&catalog?portalFields(rows[index],index,form,quote):({
      ...Object.fromEntries(['name','teeth','material','shade','quantity','price','implant_system','work_content']
        .filter(field => field !== 'price' || isLabStaff).map(field => [field,form[field+index]])),
      unit_mode:entryLine(rows[index]).kind,
      ...(simple&&entryLine(rows[index]).partial?{partial_teeth:true}:{}),
      ...(simple&&rows[index].one_time?.length?{one_time:rows[index].one_time}:{}),
      ...(catalog ? {catalog_id:catalog.id,catalog_price:catalog.price} : {}),
      ...(catalog?.entry_revision?{entry_revision:catalog.entry_revision}:{}),
    }))
    const { title, source, priority, due_on, doctor, doctor_id, case_code } = form
    const withSamples=physical&&samples.mode!=='pending'
    if (withSamples&&(!mappedSamples(samples,keys,kinds)||keys.length!==units))
      return mutation.setError('Выберите места и укажите, к каким изделиям они относятся.')
    if (withSamples&&samples.mode==='collect'&&!samples.ready)
      return mutation.setError('Подтвердите готовность слепков к забору или выберите «Укажу позже».')
    const first=rows[0].catalog?.name||form.name0.trim()
    const name=title.trim()||first+(rows.length>1?' и ещё '+(rows.length-1):'')
    if (simple) draft.lock(true)
    const data={ clinic:simple?clinic:selectedClinic, branch:branch?.id, pickup:pickupId??'', title:name,entry_units:true,
      ...(simple?{draft_id:draft.id,draft_revision:draft.revision,comment:assignment.trim()}:{}),
      ...(simple&&!pickupId&&files.length?{office_scans:files.map(file=>file.id)}:{}),
      source:pickupId?'physical':simple?(files.length?'digital':physical?'physical':'none'):source, priority, due_on, doctor, doctor_id:simple?doctorId:doctor_id, case_code, items,
      ...(check.confirmed?{reference_confirmation:check.payload.reference_confirmation}:{}),
      ...(accept?{accept_now:true}:{}),
      ...(accept||adjustment||items.some(item=>item.one_time)?{expected_total:review.total}:{}),
      ...(simple&&adjustment?{adjustment,expected_changes:review.lines.flatMap(line=>line.parts.map(p=>p.change))}:{}),
      ...(withSamples?{office_samples:officePayload(samples,keys,kinds)}:{}),
      ...(source==='physical'&&form.collect?{collection:{visit_date:form.visit_date,window_from:form.window_from,
        window_to:form.window_to,contact:form.collection_contact,shipment_count:form.shipment_count}}:{}),
      ...(quote.data?{basket_version:quote.data.version}:{}) }
    const created=result=>{
      if (result.scan_count) transfer.attached(result.id,result.scan_count)
      release()
      window.location.hash = route(result.id,isClinicActivityPath(from)?from:'')
    }
    const rejected=failure=>{
      draft.lock(false)
      if (failure.status===409&&failure.message.startsWith('Номер клиники')) {
        mutation.setError('')
        check.retry()
      }
    }
    if (clinicDigital&&scans.files.length) return scans.submit(data,created,rejected)
    mutation.send('new-order',data,created,rejected)
  }
  return <>
    <Heading title="Новый наряд" description="Данные наряда и позиции для изготовления" back={back} />
    <Result state={pickup}>{visit=><Result state={clinics}>{data => isLabStaff && !data.length
      ? <Card className="shadow-none"><Empty icon={ClipboardList} title="Добавьте клинику" message="Клиника нужна, чтобы создать наряд.">
        <Button asChild><a href="#/clinics">Перейти к клиникам</a></Button></Empty></Card>
      : <form key={formVersion} ref={formElement} onSubmit={submit} className="order-entry space-y-4">
        {simple&&clinic&&<OfficeDraftBar draft={draft} release={release} csrf={csrf} back={back} progress={progress}/>}
        <fieldset disabled={busy} className="min-w-0 space-y-4">
        <Card className="gap-3 py-4 shadow-none">
          <CardHeader><CardTitle>Основное</CardTitle></CardHeader>
          <CardContent className="form-grid @container">
            <div className="col-span-full entry-basics">
              {pickupId?<p className="text-sm">{[visit.clinic,visit.branch?.name,visit.address].filter(Boolean).join(' · ')}</p>:<>
                {simple?<OfficeClinic clinics={data} csrf={csrf} selected={selectedClinic} pick={pickClinic} disabled={mutation.pending}/>:
                  isLabStaff&&<Choice required label="Клиника" name="clinic" value={selectedClinic} disabled={mutation.pending}
                    onValueChange={pickClinic} options={data.map(clinic => [clinic.id,clinic.name])} />}
                <BranchChoice key={selectedClinic} clinic={selectedClinic} value={branch} restore={value=>{
                  setBranch(value)
                  if (!value) {setSamples({mode:'pending'});mutation.setError('Филиал из черновика недоступен. Проверьте место получения слепков.')}
                }} onChange={value=>{
                  if (collect&&value?.id!==branch?.id) setCollectionReview(true)
                  setBranch(value);setSamples({mode:'pending'})
                }} autoSingle={portal||simple||user.role==='clinic'}/>
              </>}
              {!user.clinic_doctor_id&&<DoctorChoice key={(pickupId?visit.clinic_id:selectedClinic)+'/'+doctorChoice} clinic={pickupId?visit.clinic_id:selectedClinic}
                initial={manual?'manual':pickedDoctor??(pickupId?visit.requested_doctor_id:null)} initialName={doctorName} onName={setDoctorName}
                onMode={value=>{setManual(value);setDoctorName('')}} onChange={value=>{
                  setDoctor(value);if(samples.mode==='existing')setSamples({mode:'pending'})
                }} />}
              <Field label="Срок" name="due_on" type="date" required value={due} onChange={e=>setDue(e.target.value)}/>
              {!simple&&!pickupId&&<Choice label="Что передаёт клиника" name="source" value={sourceKind} onValueChange={value=>{
                  if (digital&&value==='physical'&&(scanLink.url||files.length||missing||scanIssues.length)) return askSwitch(true)
                  if (clinicDigital&&value==='physical') {
                    if (scans.files.length) return askSwitch(true)
                    scans.change([])
                  }
                  if (value!=='physical') {setCollect(false);setCollectionReview(null)}
                  chooseSource(value);setSamples({mode:'pending'})
                }} disabled={mutation.pending}
                  options={[['digital','Скан или файл'],['physical','Слепок или модель']]} />}
            </div>
            {clinicDigital&&<EntryScans files={scans.files} change={scans.change} busy={busy}
              onInvalid={scans.setInvalid} progress={scans.progress}/>}
            {digital&&<>
              <EntryScans files={files} change={changeFiles} busy={mutation.pending} progress={progress}
                officeIssues={scanIssues} setOfficeIssues={setScanIssues}/>
              {scanLink.url&&<div className="col-span-full">
                <SavedScanLink link={scanLink} remove={()=>setScanLink({url:''})} ready={clinic&&draft.ready()}/>
              </div>}
              {!!files.length&&!assignment.trim()&&!rows.length&&<details className="col-span-full text-sm">
                <summary>Врач не прислал задание</summary><RequestText received/>
              </details>}
              {missing>0&&<div className="col-span-full space-y-2 text-sm text-amber-900">
                <p>Не все сканы успели сохраниться. Прикрепите недостающие файлы ({missing}) или добавьте их после регистрации.</p>
                <Button type="button" variant="outline" onClick={()=>changeFiles(files,0)}>Прикрепить позже</Button>
              </div>}
            </>}
            {physical&&selectedClinic&&<div className="col-span-full min-w-0">
              <SamplePlan office allowPending clinic={selectedClinic} branch={branch} doctor={doctorId}
                units={pieces.map(p=>p.label)} unitKeys={keys} kinds={kinds} plan={samples}
                change={value=>{setSamples(value);mutation.setError('')}}/>
            </div>}
            {simple&&sourceKind==='physical'&&files.length>0&&<p className="col-span-full text-sm text-amber-900">
              Выбран слепок. Сканы не загрузятся. Чтобы их приложить, вернитесь к варианту «Скан или файл».</p>}
            <details className="col-span-full" open={user.role!=='clinic'&&(!simple||!!(saved?.title||saved?.reference||saved?.priority==='urgent')&&formVersion===0)}>
            <summary className="cursor-pointer text-sm font-medium text-primary">{user.role==='clinic'?'Название, срочность и номер работы':'Дополнительно'}</summary>
            <div className="entry-basics">
            <Field label="Название наряда" name="title" placeholder="По названию работы" maxLength={160} value={titleText} onChange={e=>setTitleText(e.target.value)}/>
            <Choice label="Приоритет" name="priority" value={urgency} onValueChange={setUrgency} options={[[ 'normal','Обычный' ],[ 'urgent','Срочный' ]]} />
            <ReferenceField check={check}/>
            </div>
            </details>
            {user.role==='clinic'&&portal&&sourceKind==='physical'&&!pickupId&&
              (branch?<CollectionFields branch={branch} enabled={collect} setEnabled={v=>{setCollect(v);setCollectionReview(null)}}
                needsReview={collectionReview} onReview={setCollectionReview}/>:<p className="text-sm text-muted-foreground">Для забора слепков выберите филиал.</p>)}
          </CardContent>
        </Card>
        <Card className="gap-4 shadow-none">
          <CardHeader className="flex flex-wrap items-center justify-between gap-3">
            <div className="space-y-1">
              <CardTitle>Работы</CardTitle>
              <p className="text-sm text-muted-foreground">{simple?'Нажмите на зуб и добавьте работу. Зелёным отмечены зубы с работами.':
                isLabStaff&&!pickupId&&!selectedClinic?'Выберите клинику, чтобы открыть её прайс.':'В прайсе уже указаны название и цена. Другую работу можно описать самостоятельно.'}</p>
            </div>
            {simple&&<div className="order-work-tools flex flex-wrap gap-2">
              <Button type="button" size="sm" variant="outline" aria-pressed={editWithoutTooth} onClick={chooseNoTooth}>
                <MousePointer2/>Работа без номера
              </Button>
              <Button type="button" size="sm" variant="outline"
                aria-pressed={!!batchTeeth&&!appliedTeeth} onClick={toggleBatchTeeth}><SquareDashedMousePointer/>Мультивыбор</Button>
              <Button type="button" size="sm" variant="outline" disabled={!clinic||rows.length>=20||!!batchTeeth&&!batchTeeth.length} onClick={addCustom}>
                <Plus/>Работа вне прайса
              </Button>
              <OfficeAdjustment rows={rows} review={review} value={adjustment} owner={user.role==='owner'}
                disabled={rates.blocked||rows.some(officeRevision)||mutation.pending}
                change={next=>{setAdjustment(next);mutation.setError('')}}/>
            </div>}
            {!simple&&<CatalogPicker showPlan={isLabStaff} triggerLabel="Каталог" owner={user.role==='owner'} csrf={csrf} clinic={pickupId?visit.clinic_id:selectedClinic} doctor={doctorId}
              remaining={()=>20-rows.length+(initialRowIsBlank()?1:0)} onAdd={addCatalog}
              disabled={rows.length>=20||(isLabStaff&&!pickupId&&!selectedClinic)} />}
          </CardHeader>
          <CardContent className="space-y-4">
            {simple&&<div className="space-y-3">
              <ToothGrid teeth={bridgeRow?entryLine(bridgeRow).teeth:batchTeeth??[]} assigned={assignedTeeth}
                focused={batchTeeth?null:activeTooth} focusOnly={!bridgeRow&&!batchTeeth} toggle={chooseWorkTooth}
                conflicts={[...new Set(pairs.issues.flatMap(issue=>[...issue.teeth]))]}/>
              {bridgeRow?<div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-accent/40 p-3 text-sm">
                <span>Отметьте все зубы моста на схеме.</span>
                <Button type="button" size="sm" variant="outline" onClick={()=>setBridgeKey(null)}>Готово</Button>
              </div>:(activeTooth||editWithoutTooth||batchTeeth)&&<div className="space-y-2 rounded-lg border bg-muted/25 p-3">
                <h3 id="order-work-target" tabIndex={-1} className="font-semibold [overflow-wrap:anywhere]" aria-live="polite">
                  {batchTeeth?(batchTeeth.length?'Выбрано зубов '+batchTeeth.length+' · '+batchTeeth.join(', '):'Отметьте зубы на схеме'):
                    activeTooth?'Зуб '+activeTooth:'Работы без номера'}
                </h3>
                {(!batchTeeth||batchTeeth.length>0)&&<div className="min-w-0" aria-label="Добавить работу">
                    {clinic&&rows.length<20&&<QuickWork key={activeTooth||'no-tooth'} clinic={clinic} doctor={doctorId} onAdd={addCatalog}/>}
                    {!clinic&&<p className="text-sm text-muted-foreground">Выберите клинику, чтобы открыть её прайс.</p>}
                    {clinic&&rows.length>=20&&<p className="text-sm text-muted-foreground">В наряде уже 20 позиций.</p>}
                </div>}
                <Problem>{batchProblem}</Problem>
              </div>}
            </div>}
            {digital&&linkSkipped&&<p role="status" className="text-sm text-muted-foreground">
              Ссылка исключена из задания. Прикрепите сами файлы сканов в разделе «Основное».
            </p>}
            {simple&&rows.length>0&&<div data-register="" className="rounded-lg border">
              <div className="toolbar"><h3 className="mr-auto font-semibold">Позиции наряда</h3><span data-register-columns="" className="empty:hidden"/></div>
              <Table className="register-table order-work-lines" aria-label="Позиции наряда">
                <TableHeader><TableRow>{['Работа','Зубы','Количество','Цена за ед.','Сумма','Действия'].map(label=><TableHead key={label}>{label}</TableHead>)}</TableRow></TableHeader>
                <TableBody>{rows.map((row,index)=>{
                  const {key,catalog}=row
                  const {kind,teeth,quantity,unitPrice,automatic}=workLines[index]
                  const selected=key===expandedKey
                  const split=()=>{
                    const pieces=teeth.map((tooth,i)=>({...row,key:i?crypto.randomUUID():key,teeth:tooth}))
                    setRows(values=>values.flatMap(item=>item.key===key?pieces:[item]))
                    setExpandedKey(key)
                  }
                  const remove=()=>{
                    if(bridgeKey===key)setBridgeKey(null)
                    if(selected)setExpandedKey(null)
                    setRows(values=>values.filter(item=>item.key!==key))
                  }
                  return <Fragment key={key}>
                    <TableRow data-order-work="">
                      <TableCell className="font-medium">{catalog?.name||row.name||'Работа вне прайса'}</TableCell>
                      <TableCell>{teeth.join(', ')||'—'}</TableCell>
                      <TableCell>{quantity||'—'}</TableCell>
                      <TableCell>{unitPrice==null?'—':rub(unitPrice)}</TableCell>
                      <TableCell>{review?.lines[index]?.amount==null?'—':rub(review.lines[index].amount)}</TableCell>
                      <TableCell><div className="flex justify-end gap-2">
                        <Button type="button" variant="outline" size="icon-sm" aria-label={'Редактировать позицию '+(index+1)}
                          aria-expanded={selected} onClick={()=>{setBridgeKey(null);setExpandedKey(selected?null:key)}}><Pencil/></Button>
                        <DeleteButton size="icon-sm" aria-label={'Удалить позицию '+(index+1)} onClick={remove}/>
                      </div></TableCell>
                    </TableRow>
                    <TableRow hidden={!selected} onInvalidCapture={()=>setExpandedKey(key)}>
                      <TableCell colSpan={6}>
                        {kind==='single'&&automatic&&teeth.length>1&&!row.one_time?.length&&
                          <Button type="button" size="sm" variant="outline" disabled={rows.length+teeth.length-1>20} onClick={split}>
                            Настроить по зубам
                          </Button>}
                        {kind==='bridge'&&<Button type="button" size="sm" variant="outline" aria-pressed={bridgeKey===key}
                          onClick={()=>{setBridgeKey(bridgeKey===key?null:key);if(bridgeKey!==key)formElement.current?.querySelector('.fdi-grid')?.scrollIntoView({block:'nearest'})}}>
                          {bridgeKey===key?'Закончить выбор звеньев':'Выбрать звенья на схеме'}
                        </Button>}
                        <OrderLine index={index} row={row} isLabStaff={isLabStaff} sharedGrid canPrice={user.role==='owner'}
                          issue={pairs.issues[index]} line={review?.lines[index]} repricing={rates.blocked} previous={rates.previous?.get(key)}
                          update={patch=>setRows(values=>values.map(item=>item.key===key?{...item,...patch}:item))}/>
                      </TableCell>
                    </TableRow>
                  </Fragment>
                })}</TableBody>
              </Table>
            </div>}
            {!simple&&rows.map(({key,catalog},index) => {
              if (portal&&catalog) return (
                <div key={key} className="border-t pt-4 first:border-t-0 first:pt-0">
                  <PortalLine row={rows[index]} index={index} quote={quote}
                    update={patch=>setRows(values=>values.map(v=>v.key===key?{...v,...patch}:v))}
                    remove={()=>setRows(rows.length===1?[{key:crypto.randomUUID()}]:rows.filter(v=>v.key!==key))}/>
                </div>
              )
              return <OrderLine key={key} index={index} row={rows[index]} isLabStaff={isLabStaff}
                issue={pairs.issues[index]} line={review?.lines[index]} repricing={rates.blocked} previous={rates.previous?.get(key)}
                update={patch=>setRows(values=>values.map(v=>v.key===key?{...v,...patch}:v))}
                remove={()=>setRows(rows.length===1?initialRows():rows.filter(row=>row.key!==key))}/>
            })}
          {simple&&<label className="block space-y-2 text-sm font-medium">
            <span>Комментарий к наряду</span>
            <Textarea value={assignment} maxLength={3000} onChange={event=>setAssignment(event.target.value)}/>
          </label>}
          <BasketTotal quote={quote} onRefresh={()=>mutation.setError('')}/>
          {!simple&&<ToothReview check={pairs} onRefresh={()=>mutation.setError('')}/>}
          {!simple&&<Button type="button" variant="outline" disabled={rows.length>=20} onClick={addCustom}><Plus />Работа вне прайса</Button>}
          </CardContent>
        </Card>
        </fieldset>
        <Problem>{mutation.error}</Problem>
        {rates.blocked&&<Problem>{rates.error}</Problem>}
        {!check.ready&&<div aria-live="polite" className="flex flex-wrap items-center gap-2 text-sm">
          {!clinic?'Сначала выберите клинику':!check.result?'Проверяем номер работы…':<>
            <span>{check.result.error?'Не удалось проверить номер работы':'В клинике уже есть работа с таким номером'}</span>
            <Button type="button" size="sm" variant="outline" onClick={check.focus}>Проверить номер</Button>
          </>}
        </div>}
        {!busy&&!portal&&rows.some(r=>r.catalog)&&(rates.error||mutation.error&&!scans.failed)&&<Button variant="outline" type="button" onClick={()=>{rates.refresh();mutation.setError('')}}>Обновить расчёт</Button>}
        {clinicDigital&&scans.invalid&&<p role="alert" className="text-sm text-destructive">Проверьте файлы в начале формы.</p>}
        {scans.upload&&<p role="status" className="text-sm [overflow-wrap:anywhere]">{scans.upload.percent===100?'Проверяем':'Загружаем'} {scans.upload.current}. Оставьте страницу открытой.</p>}
        {rates.blocked?<p role="status">{!rates.error&&'Проверяем цены врача и клиники…'}</p>:simple?<OfficeSubmit
          review={review} pairs={pairs} onRefresh={()=>mutation.setError('')}
          busy={mutation.pending} empty={!rows.length} back={back} draft={clinic?draft:null} blocked={blocked}
          source={pickupId?'physical':sourceKind} hasFiles={!!files.length} uploading={progress.pending}
          waitForLink={waitForLink} incompleteScans={digital&&scanIssues.length>0}/>:<div className="flex flex-wrap justify-end gap-2">
          {review&&!review.problem&&!pairs.blocked&&review.priced&&rows.length>0&&<strong className="mr-auto self-center">Итого {rub(review.total)}</strong>}
          {!busy&&<Button variant="outline" asChild><a href={back}>Отмена</a></Button>}
          {scans.uncertain?<Button type="button" disabled={mutation.pending} onClick={scans.uncertain}>
            {mutation.pending?'Проверяем…':'Проверить отправку'}</Button>:
            <Button type="submit" disabled={busy||blocked||checkCollection||quote.blocked||!rows.length||clinicDigital&&scans.invalid}>
              {scans.upload?'Отправляем сканы…':mutation.pending?'Сохраняю…':scans.failed?'Повторить отправку':'Создать наряд'}</Button>}
        </div>}
      </form>}
    </Result>}</Result>
    <Dialog open={switchSource} onOpenChange={askSwitch}>
      <DialogContent>
        <DialogHeader><DialogTitle>Перейти к слепку или модели?</DialogTitle>
          <DialogDescription>{clinicDigital?'Уберём сканы из наряда. Выбранные работы сохранятся.':
            scanLink.url?'Из черновика будут удалены сканы и ссылка на них. Работы и задание врача сохранятся.':
              'Из черновика будут удалены сканы. Работы и задание врача сохранятся.'}</DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="outline" onClick={()=>askSwitch(false)}>Отмена</Button>
          <Button onClick={()=>{
            if (clinicDigital) scans.change([])
            else {changeFiles([],0);setScanIssues([])}
            setLinkSkipped(false);setScanLink({url:''});chooseSource('physical');setSamples({mode:'pending'});askSwitch(false)
          }}>Перейти к слепку</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <Dialog open={!!nextClinic} onOpenChange={open=>{if(!open)setNextClinic(null)}}>
      <DialogContent className="max-h-[90svh] overflow-y-auto">
        <DialogHeader className="pr-5 text-left">
          <DialogTitle>Сменить клинику?</DialogTitle>
          <DialogDescription className="[overflow-wrap:anywhere]">
            <strong className="text-foreground">{nextClinic?.label}</strong>
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-1 text-sm">
          <p>Данные прежней клиники{rows.length?', срок и параметры работ':''} очистятся.</p>
          {(assignment||files.length>0||missing>0||scanLink.url)&&<p>
            {assignment?'Текст задания будет удалён. ':''}
            {files.length||missing?'Сканы уберём из черновика. ':''}
            {scanLink.url?'Ссылка на сканы будет удалена.':''}
          </p>}
          {physical&&<p>Укажите заново, как получить слепки.</p>}
        </div>
        {simple&&rows.length>reusable.length&&<p className="text-sm font-medium text-amber-900">
          Работы вне прайса не перенесутся · {rows.length-reusable.length}
        </p>}
        {adjustment&&<p className="text-sm">Для другой клиники применятся её условия. Разовая скидка или надбавка не перенесётся.</p>}
        {!!reusable.length&&<KeepWorks rows={reusable} next={nextClinic} apply={changeClinic}/>}
        <DialogFooter className="max-lg:[&>button]:min-h-11">
          <Button variant="outline" onClick={()=>setNextClinic(null)}>Отмена</Button>
          <Button variant={reusable.length?'outline':'default'} onClick={()=>changeClinic(initialRows())}>Очистить форму</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </>
}
