import { DeliveryChoice, useDelivery, pointLabel } from './delivery-point'
import { OrderRemoval, orderRemovalItems } from './order-removal'
import { RepeatWorks } from './repeat-works'
import { explicitQuantity } from './work-kinds'
import { workTotal, ruleText } from './journal-amounts'
import { IntakeDecision, CollectionReview } from './auto-intake'
import { CadFiles } from './cad'
import { useCadTransfer } from './cad-transfer'
import { WaitFilter, WaitHistory, WaitSummary, waitOptions } from './order-waits'
import { MaterialShortages } from './material-options'
import { useEffect, useRef, useState } from 'react'
import { ArrowDown, ChartNoAxesColumn, Download, EllipsisVertical, FileCheck2, Files, PackageCheck, Plus, SlidersHorizontal, Wallet } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuTrigger, DropdownMenuContent, DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useQuery, useMutation } from './api'
import { Choice, Empty, Field, Heading, Problem, Result, SearchBox, date, docLabels, fields, rub, statusLabels } from './ui'
import { IssueWorkOrder, PrintButton, SinglePrint, canPrint } from './work-order'
import { CompactTeam, OrderTeam, executionSummary, itemExecution } from './order-team'
import { guided, TechnicianDecision } from './dispatch'
import { AssignmentFilter, assignmentSummary, clearedFilters } from './assignment-filter'
import { TeamLoadButton, WorkerSuggestions } from './team-load'
import { IssueDocuments } from './document-preview'
import { priceSources } from './journal-form'
import { DraftRegister, JournalDraft } from './journal-draft'
import { ProjectDecision } from './dental-projects'
import { LeadAssignment } from './order-leads'
import { AssemblyTools, PackingPage, PickupChecks, useAssembly } from './journal-packing'
import { AdjacentOrders, payment, useJournalView, useJournalFocus } from './journal-view'
import { OrderLookup, PreviousOrder, hasClinicNumber, useRegisterWidth } from './order-lookup'
import { ArchiveMatches } from './trial-archive'
import { inputLabels, OrderSamples } from './samples'
import { OrderLabels, ScanTag } from './labels'
import { Fittings } from './fittings'
import { UsedLots } from './production-lots'
import { ReviewDetails, ReviewFields, completeReview, reviewProof } from './quality-review'
import { ReceiptForm } from './receipt-allocation'
import { IntakeQuestion, LatestAnswer, elapsed } from './clarifications'

const filters=[['open','В работе'],['today','Сегодня'],['attention','Нужно действие'],['debt','С долгом'],['all','Все']]
const link=id=>'#/journal/'+id
const workTitle=i=>[i.name,i.teeth,explicitQuantity(i.kind)&&i.quantity+' '+i.unit,i.work_content].filter(Boolean).join(' · ')
const description=row=>[row.works||row.title,row.teeth,row.shades].filter(Boolean).join(' · ')
const muted='block text-sm text-muted-foreground'

export function Journal({id,params,user,csrf}) {
  if (id==='dental') return <ProjectDecision key={params.get('project')} focus={params.get('project')} csrf={csrf}/>
  if (id==='packing') return <PackingPage key={params.get('list')} list={params.get('list')} csrf={csrf}/>
  if (id==='new') return <JournalDraft key={[user.lab_id,user.id,params.toString()].join(':')} params={params} owner={user.role==='owner'} csrf={csrf} />
  return <Registry id={id} route={params} user={user} csrf={csrf} storage={'journal:'+user.lab_id+':'+user.id+':'+user.role} />
}

function Registry({id,route,user,csrf,storage}) {
  const owner=user.role==='owner'
  const showingDrafts=!id&&route.get('tab')==='drafts'
  const from=route.get('from')
  const back=from==='#/dashboard'||/^#\/orders(?:\?|$)/.test(from||'')?from:'#/'
  const selection=useAssembly()
  const [paper,print]=useState(null)
  const [removal,setRemoval]=useState(null)
  useEffect(()=>{if(id)print(null)},[id])
  useEffect(()=>{
    if (!id&&['print','pack'].includes(route.get('select'))) {
      selection.set(ids=>ids||[])
      window.history.replaceState(null,'','#/journal')
    }
  },[route,id])
  const options=filters.filter(([key])=>owner||key!=='debt')
  const [filter,setFilter]=useState(()=>{
    let saved
    try { saved=localStorage.getItem(storage+'-filter') } catch { /* Optional preference */ }
    return options.find(([key])=>(sessionStorage.getItem(storage)||saved)===key)?.[0]||'open'
  })
  const [term,setTerm]=useState(()=>sessionStorage.getItem(storage+'-term')||'')
  const searchInput=useRef(null)
  const [wait,setWait]=useState(()=>{
    let saved
    try { saved=localStorage.getItem(storage+'-wait') } catch { /* Optional preference */ }
    return saved&&saved!=='none'&&Object.hasOwn(waitOptions,saved)?saved:''
  })
  const [team,setTeam]=useState(()=>({
    worker:sessionStorage.getItem(storage+'-worker')||'',
    assignment:sessionStorage.getItem(storage+'-assignment')||'',
    scan_state:sessionStorage.getItem(storage+'-scan')||'',
  }))
  const [editing,setEditing]=useState(null)
  const teamActive=team.worker||team.assignment||team.scan_state
  function applyTeam(value=clearedFilters) {
    sessionStorage.setItem(storage+'-worker',value.worker)
    sessionStorage.setItem(storage+'-assignment',value.assignment)
    sessionStorage.setItem(storage+'-scan',value.scan_state)
    setTeam(value)
    setEditing(null)
    navigate()
  }
  function selectWorker(value) {
    if (showingDrafts) window.location.hash='#/journal'
    setTerm('');setQuery('');setFilter('open');setWait('');applyTeam(value)
  }
  function selectTab(value) {
    if (value==='drafts') {
      window.location.hash='#/journal?tab=drafts'
      return
    }
    if (showingDrafts) window.location.hash='#/journal'
    if (value!==filter) {setFilter(value);navigate()}
  }
  const [query,setQuery]=useState(term)
  const [page,setPage]=useState(()=>Number(sessionStorage.getItem(storage+'-page'))||1)
  const [anchor,setAnchor]=useState(id)
  function navigate(to=1) { setAnchor(null);setPage(to) }
  useEffect(()=>{
    const timer=setTimeout(()=>setQuery(term.trim()),200)
    return ()=>clearTimeout(timer)
  },[term])
  useEffect(()=>{
    sessionStorage.setItem(storage,filter)
    sessionStorage.setItem(storage+'-term',term)
    sessionStorage.setItem(storage+'-page',String(page))
    try {
      localStorage.setItem(storage+'-filter',filter)
      localStorage.setItem(storage+'-wait',wait)
    } catch { /* Session only */ }
  },[filter,page,term,storage,wait])
  const target=id||anchor
  const params={filter:filter==='open'?'active':filter,page,q:query,...(wait?{wait}:{}),...(target?{anchor:target}:{}),...(teamActive?team:{})}
  const reg=useQuery('journal',params,30000)
  const current=reg.dataKey===JSON.stringify(params)?reg.data:null
  const cursor=current?.rows.find(row=>row.id===target)
  const focus=useJournalFocus(id,anchor,setAnchor,current?.page===page?current.rows:null)
  const view=useJournalView(storage,owner||!!current?.rows.some(row=>Object.hasOwn(row,'balance')))
  useEffect(()=>{
    if (current) setPage(Math.max(1,Math.min(current.page,Math.ceil(current.count/30))))
  },[current])
  return <>
    <Heading title="Наряды">
      <TeamLoadButton orderLink={link} onSelect={selectWorker}/>
      {owner&&<Button variant="outline" asChild><a href="#/dashboard"><ChartNoAxesColumn/>Сводка</a></Button>}
      <Button asChild className="new-order-action"><a href="#/journal/new?fresh=1"><Plus />Новый наряд</a></Button>
    </Heading>
    {!!current?.incoming&&<div className="mb-3">
      <Button asChild variant="outline"><a href="#/messages/incoming">Входящие сканы · {current.incoming}</a></Button>
    </div>}
    {owner&&current?.first_order&&<section className="panel mb-4 flex flex-wrap items-center justify-between gap-3 p-5">
      <div><h2 className="font-semibold">Первый запуск</h2>
        <p className="text-sm text-muted-foreground">Добавьте клинику и врача, проверьте цену и шаблон на пробном наряде.</p></div>
      <Button variant="outline" asChild><a href="#/settings/start">Настроить лабораторию</a></Button>
    </section>}
    <DraftRegister active={showingDrafts} csrf={csrf}>{(draftTab,draftRows)=>
    <section className="panel journal-list" aria-label="Журнал нарядов" ref={focus.root}>
      <div className="registry-toolbar">
        <Tabs className="min-w-0 max-sm:w-full" value={showingDrafts?'drafts':filter} onValueChange={selectTab}>
          <TabsList className="line-tabs" aria-label="Фильтр нарядов">
            {options.map(([value,label])=><TabsTrigger key={value} value={value}>{label}</TabsTrigger>)}
            {draftTab}
          </TabsList>
        </Tabs>
        {!showingDrafts&&<div className="registry-tools">
          <SearchBox inputRef={searchInput} label="Найти наряд" value={term} maxLength={100} placeholder="Найти наряд"
            onChange={event=>{setTerm(event.target.value);navigate()}}>
            <ScanTag compact manualRef={searchInput} onRead={value=>{setTerm(value);setQuery(value);navigate()}}/>
          </SearchBox>
          <Sheet open={!!editing} onOpenChange={open=>setEditing(open?team:null)}>
            <SheetTrigger asChild><Button variant="outline"><SlidersHorizontal/>Фильтры</Button></SheetTrigger>
            <SheetContent side="right" className="w-full sm:max-w-sm">
              <SheetHeader><SheetTitle>Фильтры</SheetTitle><SheetDescription>Производственные задания нарядов</SheetDescription></SheetHeader>
              <div className="filters-body">
                {editing&&<AssignmentFilter value={editing} change={setEditing}/>}
              </div>
              <SheetFooter>
                <Button variant="outline" onClick={()=>setEditing(clearedFilters)}>Сбросить</Button>
                <Button onClick={()=>applyTeam(editing)}>Применить</Button>
              </SheetFooter>
            </SheetContent>
          </Sheet>
          {view.menu}
        </div>}
      </div>
      {showingDrafts?draftRows:<>
      <OrderLookup value={term} choose={value=>{setTerm(value);setQuery(value);navigate()}}/>
      <WorkerSuggestions value={term} select={selectWorker}/>
      <Result state={reg}>{data=><>
        <div className="registry-results" aria-live="polite">
          <span>{data.archive?.length?'В рабочем журнале':'Найдено'} {data.count}</span>
          {owner&&<span>Долг {rub(data.debt)}</span>}
          {(wait||data.has_waits)&&<WaitFilter value={wait} onChange={value=>{setWait(value);navigate()}}/>}
          {teamActive&&<span className="break-words">{assignmentSummary(team,data.worker_name)}</span>}
          {term&&(filter!=='all'||wait||teamActive)&&<Button variant="link" size="sm" onClick={()=>{setWait('');setFilter('all');applyTeam()}}>Искать во всём архиве</Button>}
          {(filter!=='open'||term||wait||teamActive)&&<Button size="sm" variant="ghost" onClick={()=>{applyTeam();setFilter('open');setTerm('');setWait('')}}>Сбросить</Button>}
          <AssemblyTools selection={selection} rows={data.rows} csrf={csrf}/>
        </div>
        {!id&&anchor&&current&&!cursor&&<p role="status" className="border-t bg-muted px-5 py-3 text-sm">
          Наряд не подходит под {query?'текущий поиск и ':''}фильтр «{options.find(([key])=>key===filter)[1]}»{wait&&' · '+waitOptions[wait]}.{' '}
          <a data-missing-order className="table-link text-primary" href={link(anchor)}>Открыть наряд</a>
        </p>}
        {data.archive?.length>0&&<ArchiveMatches key={JSON.stringify([query,data.archive[0].batch_number])}
          query={query} matches={data.archive} total={data.archive_count} size={data.archive_size}
          csrf={csrf} onUpdate={reg.refresh}/>}
        {data.rows.length?<JournalList print={print} rows={data.rows} search={query} focus={focus} view={view} selection={selection}
          onRemoval={setRemoval}/>:!data.archive?.length&&<Empty title="Нарядов по этим условиям нет" />}
        {removal&&<OrderRemoval decision={removal} close={()=>setRemoval(null)} csrf={csrf} onDone={reg.refresh}/>}
        {data.count>30&&<div className="flex flex-wrap items-center justify-between gap-2 border-t px-5 py-3 text-sm">
          <span>По всей выборке · {data.count} {owner&&<> · Долг {rub(data.debt)}</>}</span>
          <div className="flex items-center gap-3">
            <Button size="sm" variant="outline" disabled={page<=1} onClick={()=>navigate(page-1)}>Назад</Button>
            <span>{page} из {Math.ceil(data.count/30)}</span>
            <Button size="sm" variant="outline" disabled={page*30>=data.count} onClick={()=>navigate(page+1)}>Далее</Button>
          </div>
        </div>}
      </>}</Result>
      </>}
    </section>
    }</DraftRegister>
    {paper&&!id&&<SinglePrint request={paper} close={()=>print(null)}/>}
    {id&&<Sheet open onOpenChange={open=>{if(!open)window.location.hash=back}}>
      <SheetContent key={id} onCloseAutoFocus={event=>event.preventDefault()} className="w-full gap-0 overflow-y-auto sm:max-w-[610px]">
        <CardBody key={id} id={id} target={route.get('focus')} cursor={cursor} csrf={csrf} owner={owner} onUpdate={reg.refresh} />
      </SheetContent>
    </Sheet>}
  </>
}

function Amount({row,list=false}) {
  if (row.warranty) return <><strong>Гарантия</strong><span className={muted}>Без начислений</span></>
  if (row.handover_mode&&!Number(row.total)&&!row.unpriced) return <strong>Без оплаты</strong>
  if (row.command==='price'||row.request&&row.unpriced) return <><strong>На оценке</strong>
    {row.total>0&&<span className={muted}>Известно {rub(row.total)}</span>}</>
  if (row.request) return <><strong className="fin-value">{rub(row.total)}</strong><span className={muted}>Заявка</span></>
  const partial=row.allow_partial_handoff&&['handoff','delivery'].includes(row.command)&&
    row.available_count>0&&row.available_count<row.item_count&&row.available_total!=null
  return <><strong className="fin-value">{rub(row.total)}</strong>
    {partial&&<span className={muted}>Готово на {rub(row.available_total)}</span>}
    {row.active&&row.charged>0&&(!list||row.charged!==row.balance)&&<span className={muted}>Начислено {rub(row.charged)}</span>}
    {row.balance>0?<span className={muted}>Долг {rub(row.balance)}</span>:
      row.balance<0?<span className={muted}>Переплата {rub(-row.balance)}</span>:
      row.charged?<span className={muted}>{row.active&&row.accrual_basis!=='ready'?'Выданное оплачено':'Оплачено'}</span>:
      row.accrual_basis==='ready'&&row.active?<span className={muted}>{row.first_charged_on?'После ОТК':'До ОТК без начисления'}</span>:
      !partial&&row.handover_mode&&!row.handed_on&&row.active?<span className={muted}>Ещё не сдан</span>:null}</>
}

function monthPath(row,detail) {
  return '#/documents/preparation?'+new URLSearchParams({mode:'month',clinic:row.clinic_id,period:row.invoice_month,
    from:detail?link(row.id):'#/journal'})
}

function documentPath(doc,order) {
  return '#/documents/'+doc+'?from='+encodeURIComponent(order?link(order):'#/journal')
}

const paperLink='journal-paper-action inline-flex items-center text-left text-primary font-medium hover:underline underline-offset-4 max-lg:min-h-11'

function HelpLink({row}) {
  if (!row.help_needed) return null
  return <a className="table-link inline-flex items-center py-1 text-sm font-medium max-lg:min-h-11"
    href={'#/production?order='+row.id} onClick={event=>event.stopPropagation()}>Ответить технику</a>
}

function InvoiceLink({row,detail=false}) {
  if (row.invoice_id) return <a className={paperLink} href={documentPath(row.invoice_id,detail&&row.id)}>Счёт № {row.invoice_number}</a>
  if (row.invoice_month) {
    const month=new Date(row.invoice_month+'-01T00:00:00Z').toLocaleDateString('ru-RU',{month:'long',timeZone:'UTC'})
    return <a className={paperLink} href={monthPath(row,detail)}>В счёт за {month}{detail&&' '+row.invoice_month.slice(0,4)}</a>
  }
  if (detail&&row.total>0&&Object.hasOwn(row,'balance')) return <span>
    {row.active&&row.accrual_basis!=='ready'?'Счёт после полной выдачи':'Счёт ещё не выставлен'}
  </span>
  return null
}

function actCaption(row) {
  if (row.handoff_count===1) return row.act_count?'Акт готов':'Нужен акт'
  return 'Актов готово '+row.act_count+' из '+row.handoff_count
}

function ActLink({row,focus}) {
  if (!row.handoff_count||row.warranty) return null
  const missing=row.act_count<row.handoff_count
  return <a className={paperLink} href={link(row.id)+'?focus='+(missing?'act':'acts')}
    onClick={event=>focus.remember(event,row)}>{actCaption(row)}</a>
}

function partialPickup(order) {
  return order.active&&order.command==='handoff'&&order.handed_count>0&&order.available_count>0
}

function PickupOverview({order,panel}) {
  const financial=Object.hasOwn(order,'balance')&&!order.warranty&&order.total>0
  return <section aria-label="Частичная выдача" className="space-y-3 rounded-xl border bg-card p-4">
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h3 className="flex items-center gap-2 font-semibold"><PackageCheck aria-hidden className="size-5 text-primary"/>К выдаче · {order.available_count}</h3>
        <span className={muted}>Сдано {order.handed_count} из {order.item_count}</span>
      </div>
      {financial&&<div className="text-sm sm:text-right">
        <span className="block text-muted-foreground">{order.balance>0?'Текущий долг':order.balance<0?'Переплата':'Долга нет'}</span>
        {order.balance!==0&&<strong className="fin-value text-base">{rub(Math.abs(order.balance))}</strong>}
      </div>}
      {(order.warranty||!order.total)&&<Amount row={order}/>}
    </div>
    <Button type="button" className="w-full" onClick={()=>focusCardPart(panel.current,'action')}>
      <ArrowDown/>Перейти к выдаче
    </Button>
    {!order.warranty&&order.total>0&&<details data-part="calculation" tabIndex={-1} className="text-sm">
      <summary className="cursor-pointer py-2 font-medium text-primary max-md:min-h-11">Расчёт наряда</summary>
      <dl className="space-y-2 border-t pt-3">
        <div className="flex flex-wrap justify-between gap-1"><dt>Весь наряд</dt><dd className="fin-value">{rub(order.total)}</dd></div>
        {order.available_total!=null&&<div className="flex flex-wrap justify-between gap-1"><dt>Готово к выдаче</dt><dd className="fin-value">{rub(order.available_total)}</dd></div>}
        {financial&&order.charged!=null&&<div className="flex flex-wrap justify-between gap-1"><dt>Начислено</dt><dd className="fin-value">{rub(order.charged)}</dd></div>}
      </dl>
      <AccrualNote order={order}/>
      <Button type="button" variant="link" className="px-0" onClick={()=>focusCardPart(panel.current,'amount')}>Показать изделия</Button>
    </details>}
  </section>
}

function AccrualNote({order}) {
  return <p className="mt-2 text-sm text-muted-foreground">
    Начисление {order.accrual_basis==='ready'?'после ОТК всего наряда':'при получении изделий'}
    {order.accrual_revision>0&&' · версия '+order.accrual_revision}
    {order.accrual_basis==='ready'&&order.first_charged_on&&' · начислено '+date(order.first_charged_on)}
  </p>
}

function HandoffStatus({order,panel}) {
  if (!order.handover_mode||order.warranty||!order.handoff_count&&!order.invoice_month&&!order.invoice_id) return null
  return <section aria-label="Выдача и документы" className="flex flex-wrap gap-x-4 gap-y-1 rounded-lg border bg-muted/30 p-3 text-sm">
    {!partialPickup(order)&&<strong>Выдано {order.handed_count} из {order.item_count}</strong>}
    {!!order.handoff_count&&<button type="button" className={paperLink} onClick={()=>focusCardPart(panel.current,'act')}>
      {actCaption(order)}</button>}
    <InvoiceLink row={order} detail/>
  </section>
}

function ControlDate({row}) {
  const next=row.fitting_date&&row.fitting_date<=row.due_on
  return <span className={row.active&&row.control_date<row.today?'text-destructive':''}>
    {date(row.control_date||row.due_on)}{next&&' · '+row.fitting_time}
    {row.handover_mode&&<span className={muted}>{next?'Примерка':'Сдача'}{row.fitting_conflict?' · проверить сроки':''}</span>}
  </span>
}

function firstScan(row) {
  return row.active&&!row.paused&&row.missing_source&&row.source==='digital'&&!row.has_files&&
    (row.command==='source'||(row.command==='open'&&row.responsible==='Владелец'&&!row.pending_quality))
}

function ownerStep(row) {
  if (!row.active||row.command!=='open'||row.responsible!=='Владелец') return ''
  if (row.cad_blocked_count>0) return 'согласовать скан'
  if (row.allow_partial_handoff&&row.pending_quality) return 'проверить изделие'
  if (row.missing_source) return row.has_files?'проверить файлы':''
  if (row.status==='quality') return 'проверить качество'
  return row.unassigned?'назначить техника':''
}

function Stage({row,list=false}) {
  if (list&&row.wait) {
    const step=row.allow_partial_handoff&&{'check-item':'К проверке',handoff:'К выдаче',delivery:'К доставке'}[row.command]
    const teeth=row.command==='check-item'?row.check_teeth:row.available_teeth
    return <>
      {step&&<span className="block whitespace-normal text-sm font-medium text-primary">
        {step}{teeth&&(/^[1-4][1-8]$/.test(teeth)?' · зуб ':' · ')+teeth}
      </span>}
      <WaitSummary wait={row.wait}/>
    </>
  }
  if (list&&!row.active&&row.handed_count>0&&!row.need_return&&!row.awaiting_receipt) return <>
    Выдано {row.handed_count} из {row.item_count}
    {row.canceled_count>0&&<span className={muted}>Отменено {row.canceled_count}</span>}
  </>
  if (!list&&row.wait?.kind==='stock'&&row.command==='open'&&row.shortage&&!row.paused&&!row.missing_source&&
      !row.missing_sample&&!row.cad_blocked_count&&!row.fitting_status) return <>
    {executionSummary(row)||statusLabels[row.status]}<span className={muted}>Готово {row.checked_count}/{row.item_count} · сдано {row.handed_count}</span>
  </>
  if(row.waiting_since) return <>Ждём ответ врача<span className={muted}>{elapsed(row.waiting_since)}</span></>
  if(row.missing_fields) return <>Не хватает данных<span className={muted}>Позиций для уточнения · {row.missing_fields}</span></>
  if(row.request) return <>{row.command==='accept'?'Можно принять':row.command==='price'?'Нужна оценка':
    row.request.review?'Нужна сверка договора':'Нужен план работ'}<span className={muted}>{row.responsible}</span></>
  if(row.answer_received) return <>Ответ получен<span className={muted}>{row.responsible}</span></>
  const label=row.command==='plan'?'Нужен план работ':
    row.scan_state==='replace'?'Нужна замена скана':
    row.active&&row.cad_blocked_count>0&&row.command==='open'?'Ждём согласования скана':
    row.active&&row.cad_blocked_count>0?'Проверить CAD · '+row.cad_blocked_count:
    row.fitting_status==='doctor'?'У врача на примерке':row.fitting_status==='returning'?'Ждём возврат с примерки':
    row.fitting_status==='packed'?'На примерку':row.fitting_ready?'Контроль к примерке':
    row.awaiting_receipt?'Слепок у курьера':row.need_return?'Ждёт возврата':
    row.canceled_count>0?'Сдано '+row.handed_count+' · отменено '+row.canceled_count:
    row.active&&row.unassigned_samples?'Связать с забором':
    row.active&&row.awaiting_review?'Проверить слепок':row.active&&row.rejected_sample?'Нужна замена':
    row.active&&row.missing_sample?'Ждём слепок':
    row.handed_on&&!row.active?'Сдан':row.missing_source?(row.source==='physical'?'Нет слепка':row.has_files?'Скан на проверке':'Ждём скан из клиники'):
    row.shortage?'Дефицит материала':row.paused?'Приостановлено':executionSummary(row)||statusLabels[row.status]
  if (row.handed_count>0&&row.active&&row.status==='ready'&&label===statusLabels.ready) return <>
    Сдано {row.handed_count} из {row.item_count}
    {row.available_count>0&&<span className={muted}>К выдаче · {row.available_count}</span>}
    {row.next_pickup&&<PickupSummary row={row}/>}
  </>
  return <>{row.handed_count>0&&row.active?'Сдано '+row.handed_count+' из '+row.item_count:label}
    <span className={muted}>{row.handed_count>0&&row.active?label:row.handover_mode==='self'&&row.status==='ready'?'Самовывоз':
      firstScan(row)?null:ownerStep(row)?'Ждём владельца · '+ownerStep(row):row.team?.length&&row.assignee===row.responsible?null:row.responsible}</span>
    {row.next_pickup&&<PickupSummary row={row}/>}</>
}

function PickupSummary({row}) {
  return <span className={muted}>Забор {row.next_pickup.date===row.today?'сегодня':date(row.next_pickup.date)} · {row.next_pickup.start}–{row.next_pickup.end}
    {row.next_pickup.status==='failed'?' · не состоялся':row.next_pickup.status==='on_way'?' · курьер в пути':row.next_pickup.assigned?' · назначен курьер':''}</span>
}

function canPay(row) {
  // The list omits the balance without a grant. The sheet fetches the
  // current order and the server checks the grant again before posting.
  return Boolean(row.handover_mode&&!row.warranty&&row.balance>0)
}

function RowCommands({row,focus,print,onRemoval}) {
  const acts=row.handed_count>0&&!row.warranty
  const payment=canPay(row)&&row.command!=='payment'
  const removal=orderRemovalItems(row,onRemoval)
  const jump=target=>({
    href:link(row.id)+'?focus='+target,
    onClick:event=>focus.remember(event,row),
  })
  return <div className="journal-commands">
    <Button size="sm" variant="outline" asChild>
      <a {...jump('action')}>{firstScan(row)?'Добавить скан':row.next_action}</a>
    </Button>
    <PrintButton row={row} print={print}/>
    {(acts||payment||removal.length>0)&&<DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button type="button" size="icon-sm" className="journal-icon" variant="outline"
          aria-label={'Ещё для наряда № '+row.number}><EllipsisVertical/></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {acts&&<DropdownMenuItem asChild><a {...jump('acts')}><FileCheck2/>Акты сдачи</a></DropdownMenuItem>}
        {payment&&<DropdownMenuItem asChild><a {...jump('payment')}><Wallet/>Учесть оплату</a></DropdownMenuItem>}
        <DropdownMenuItem asChild><a {...jump('documents')}><Files/>Документы наряда</a></DropdownMenuItem>
        {removal.map(({text,icon:Icon,onSelect})=><DropdownMenuItem key={text} variant="destructive" onSelect={onSelect}>
          <Icon/>{text}
        </DropdownMenuItem>)}
      </DropdownMenuContent>
    </DropdownMenu>}
  </div>
}

function JournalList({rows,view,focus,selection,print,search,onRemoval}) {
  const {compact,columns}=view
  const [panel,width]=useRegisterWidth(!compact)
  const separateTeam=!compact&&width>=920
  const separateDoctor=!compact&&width>=980
  const showLead=!columns.some(col=>col.key==='lead')
  const headings=separateDoctor?
    [['Наряд и клиника',15],['Врач',10],['Работа',13],['Исполнитель',12],['Срок',10],['Состояние',11],['Сумма',11]]:
    separateTeam?
    [['Наряд и врач',18],['Работа',15],['Исполнитель',14],['Срок',11],['Состояние',12],['Сумма',12]]:
    [['Наряд и врач',22],['Работа',19],['Срок',11],['Состояние',15],['Сумма',13]]
  const team=row=><>
    {showLead&&row.lead_name&&<span className={muted}>Главный техник · {row.lead_name}</span>}
    {!!row.team?.length&&<OrderTeam order={row} search={search}/>}
    {separateTeam&&!row.team?.length&&!(showLead&&row.lead_name)&&'—'}
  </>
  const bind=row=>({
    'data-journal-id':row.id,href:link(row.id),onClick:event=>focus.remember(event,row),onKeyDown:event=>focus.move(event,row)
  })
  return <>
    <div ref={panel} className="journal-grid hidden lg:block">
      <Table aria-label="Наряды" className={compact?'journal-compact':'journal-normal'}
        style={columns.length?{minWidth:1000+columns.length*158}:undefined}>
        <TableHeader><TableRow>{headings.map(([title,size],i)=>
          <TableHead key={title} style={{width:columns.length?(compact?[234,177,104,161,142][i]:size*10):size+'%'}}>{title}</TableHead>)}
          {columns.map(col=><TableHead key={col.key} style={{width:158}}>{col.title}</TableHead>)}
          <TableHead className="text-right">Следующий шаг</TableHead>
        </TableRow></TableHeader>
        <TableBody>{rows.map(row=><TableRow key={row.id}>
          <TableCell className={'relative max-w-60 whitespace-normal '+(selection.active?'!pl-10':'')}>
            {selection.active&&selection.box(row,'absolute left-3 top-1/2 -translate-y-1/2')}
            <a className="table-link" {...bind(row)} title={['№ '+row.number,row.clinic,row.doctor,row.case_code,row.prior_case,row.clinic_reference].filter(Boolean).join(' · ')}>
              № {row.number} · {row.clinic}</a>
            <PreviousOrder row={row}/>
            <span className={muted}>{!separateDoctor&&row.doctor}{!separateDoctor&&row.doctor&&row.case_code?' · ':''}
              {row.case_code&&<bdi className={compact?'whitespace-nowrap':'[overflow-wrap:anywhere]'}>{row.case_code}</bdi>}
              {compact&&hasClinicNumber(row)&&((row.doctor||row.case_code?' · ':'')+row.clinic_reference)}</span>
            {!compact&&hasClinicNumber(row)&&<span className={muted+' break-all'}>№ клиники · {row.clinic_reference}</span>}</TableCell>
          {separateDoctor&&<TableCell>{row.doctor||'—'}</TableCell>}
          <TableCell className="max-w-56 whitespace-normal" title={description(row)}>
            <span>{description(row)}</span>
            {compact?<CompactTeam order={row} search={search} href={link(row.id)} onClick={event=>focus.remember(event,row)}/>:<>
              {!separateTeam&&team(row)}
              {row.active&&row.item_count>1&&row.checked_count<row.item_count&&<span className={muted}>Готово {row.checked_count}/{row.item_count}</span>}
            </>}
            <HelpLink row={row}/>
          </TableCell>
          {separateTeam&&<TableCell>{team(row)}</TableCell>}
          <TableCell><ControlDate row={row}/></TableCell>
          <TableCell className="journal-state"><div><Stage row={row} list /></div><ActLink row={row} focus={focus}/></TableCell>
          <TableCell className="journal-amount">
            <a className="block hover:text-primary" href={link(row.id)+'?focus=amount'} onClick={event=>focus.remember(event,row)}
              aria-label={'Состав и сумма наряда № '+row.number} title={Object.hasOwn(row,'balance')?payment(row):'Состав и сумма'}>
              <Amount row={row} list />
            </a>
            <InvoiceLink row={row}/>
          </TableCell>
          {columns.map(col=><TableCell key={col.key}><span title={col.format(row)}>{col.format(row)}</span></TableCell>)}
          <TableCell><RowCommands row={row} focus={focus} print={print} onRemoval={onRemoval}/></TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </div>
    <ul className="divide-y border-t lg:hidden">{rows.map(row=><li key={row.id} className={selection.active?'relative pl-7':''}>
      {selection.active&&selection.box(row,'absolute left-4 top-4 size-5')}
      <div className="space-y-2 break-words p-4 text-sm">
        <a {...bind(row)} className="block space-y-1">
        <strong>№ {row.number} · {row.clinic}</strong>
        <PreviousOrder row={row}/>
        {row.doctor&&<p><span className="text-muted-foreground">Врач · </span>{row.doctor}</p>}
        <p>{description(row)}</p>
        {row.lead_name&&<p className={muted}>Главный техник · {row.lead_name}</p>}
        {!!row.team?.length&&<><span className={muted}>Исполнитель</span><OrderTeam order={row} search={search}/></>}
        {row.case_code&&<p className={muted}>{row.case_code}</p>}
        {hasClinicNumber(row)&&<p className={muted+' break-all'}>№ клиники · {row.clinic_reference}</p>}
        <div className="flex flex-wrap justify-between gap-2"><div><Stage row={row} list /></div><ControlDate row={row}/></div>
        </a>
        <HelpLink row={row}/>
        {(row.handoff_count>0&&!row.warranty||row.invoice_id||row.invoice_month)&&<div className="flex flex-wrap items-center gap-x-4 gap-y-2">
          <ActLink row={row} focus={focus}/><InvoiceLink row={row}/>
        </div>}
        <div className="flex flex-wrap items-center justify-between gap-2">
          <a onClick={event=>focus.remember(event,row)} href={link(row.id)+'?focus=amount'} aria-label={'Состав и сумма наряда № '+row.number}><Amount row={row} list/></a>
          <RowCommands row={row} focus={focus} print={print} onRemoval={onRemoval}/>
        </div>
      </div>
    </li>)}</ul>
  </>
}

function focusCardPart(panel,name,handoffId) {
  if (!panel) return false
  const part=key=>panel.querySelector('[data-part="'+key+'"]')
  const node=handoffId?panel.querySelector('[data-part="act"][data-handoff="'+handoffId+'"]'):
    (name==='act'?part('act')||part('acts'):part(name))||part('status')
  const sheet=panel.closest('[role="dialog"]')
  if (!node||!sheet) return false
  if (node.tagName==='DETAILS') node.open=true
  sheet.scrollTop+=node.getBoundingClientRect().top-sheet.getBoundingClientRect().top-16
  node.focus({preventScroll:true})
  return true
}

// Resolve the target against fresh server state. Never perform a mutation from a link.
function useCardTarget(target,row,newHandoff) {
  const panel=useRef(null)
  const visited=useRef('')
  useEffect(()=>{
    if (!row||!panel.current) return
    const receipt=newHandoff.current
    if (!receipt&&!['amount','action','act','acts','payment','documents'].includes(target)) return
    const key=row.id+':'+target
    if (!receipt&&visited.current===key) return
    const destinations={clarify:'question','await-answer':'question',documents:'documents',
      samples:'samples','sample-return':'samples',fitting:'fitting',open:firstScan(row)?'action':'status'}
    if (!row.warranty&&row.act_count<row.handoff_count) {
      destinations.documents='act'
      if (!row.active) destinations.open='act'
    }
    const name=target==='amount'&&panel.current.querySelector('[data-part="calculation"]')?'calculation':
      target==='action'?(destinations[row.command]||'action'):
      target==='payment'&&row.command==='payment'?'action':target
    const frame=requestAnimationFrame(()=>{
      if (focusCardPart(panel.current,name,receipt)) {
        visited.current=key
        newHandoff.current=null
      }
    })
    return ()=>cancelAnimationFrame(frame)
  },[row,target,newHandoff])
  return panel
}

function CardBody({id,target,csrf,owner,onUpdate,cursor}) {
  const card=useQuery('journal',{id})
  const [preview,setPreview]=useState(null)
  useEffect(()=>{ if (!card.loading) setPreview(null) },[card.loading])
  const row=card.data
  const newHandoff=useRef(null)
  const panel=useCardTarget(target,row,newHandoff)
  const afterAction=result=>{
    if (result?.handoff_id&&!row.warranty) newHandoff.current=result.handoff_id
    card.refresh()
    onUpdate()
  }
  return <>
    <SheetHeader className="border-b bg-card p-5">
      <SheetTitle className="pr-8 text-xl">{row?'Наряд № '+row.number:'Наряд'}</SheetTitle>
      <SheetDescription>{row?[row.clinic,row.branch,row.doctor].filter(Boolean).join(' · '):'Сведения о работе'}</SheetDescription>
      {row&&<AdjacentOrders row={cursor} />}
    </SheetHeader>
    {card.loading&&preview&&<div className="space-y-3 px-5 pt-4">
      <LatestAnswer question={preview}/>
      <p className={muted}>Обновляем позиции и доступные действия…</p>
    </div>}
    <Result state={card}>{order=><div ref={panel} className="space-y-4 p-4 sm:p-5">
      {partialPickup(order)?<div tabIndex={-1} data-part="status" className="space-y-2">
        <PickupOverview order={order} panel={panel}/>
        {order.wait&&<WaitSummary wait={order.wait}/>}
        {order.next_pickup&&<PickupSummary row={order}/>}
        {!!order.team?.length&&<OrderTeam order={order}/>}
        <HelpLink row={order}/>
      </div>:<div tabIndex={-1} data-part="status" className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
        <div className="space-y-2"><Stage row={order} />{!!order.team?.length&&<OrderTeam order={order} detail/>}<HelpLink row={order}/></div>
        <div className="border-t pt-3 sm:border-0 sm:pt-0 sm:text-right"><Amount row={order} /></div>
      </div>}
      <p className={muted}>{order.case_code&&order.case_code+' · '}Срок {date(order.due_on)}
        {order.handover_mode==='self'?' · Самовывоз':order.handover_mode==='delivery'?' · Доставка':''}</p>
      {order.cancellation_reason&&<p className="text-sm break-words">Причина отмены — {order.cancellation_reason}</p>}
      <HandoffStatus order={order} panel={panel}/>
      {order.handover_mode==='delivery'&&order.delivery_point&&<p className="text-sm [overflow-wrap:anywhere]">
        <strong>{order.alternate_delivery?'Выдача':'Доставка в филиал'}</strong> · {pointLabel(order.delivery_point)}
      </p>}
      <IntakeDecision order={order}/>
      <WaitHistory order={order} owner={owner}/>
      {owner&&order.active&&order.shortage&&!order.paused&&
        <MaterialShortages orderId={id} csrf={csrf} grouped={order.waits?.some(w=>w.kind==='stock'&&!w.closed_at)}
          onSaved={()=>{card.refresh();onUpdate()}}/>}
      <LeadAssignment order={order} csrf={csrf} refresh={()=>{card.refresh();onUpdate()}}/>
      {order.transfer&&<section aria-label="История до переноса" className="space-y-1 break-words rounded-lg border bg-muted/40 p-3 text-sm">
        <h3 className="font-semibold">До переноса · № {order.transfer.legacy_number} · {order.transfer.prior_case}</h3>
        <p className="text-muted-foreground">Пакет № {order.transfer.batch_number} на {date(order.transfer.as_of)} · {order.transfer.external_key}</p>
        {order.transfer.history.map(h=><p key={h.type+h.key}>{h.name} · {h.type==='fitting'?'состоялась '+date(h.closed):h.type==='operation'?
          'выполнено '+date(h.closed)+' · '+h.technician:'держатель на дату среза — '+h.holder}</p>)}
      </section>}
      {order.clinic_reference&&<p className="break-all text-sm">№ клиники · {order.clinic_reference}
        {order.reference_duplicate_of&&<> · <a className="table-link" href={link(order.reference_duplicate_of)}>Предыдущий случай с этим номером</a></>}
      </p>}
      {!partialPickup(order)&&order.handover_mode&&!order.warranty&&!order.request&&order.total>0&&<AccrualNote order={order}/>}
      {order.handover_mode==='delivery'&&<a className="table-link block text-sm" href={'#/orders/'+id+'?tab=logistics'}>Заявки и движение мест</a>}
      {order.incoming_id&&<a className="table-link block text-sm" href={'#/messages/incoming?scan='+order.incoming_id}>Исходные сканы и задание врача</a>}
      {order.original_order&&<a className="table-link block text-sm" href={order.original_order.journal?link(order.original_order.id):'#/orders/'+order.original_order.id}>
        {order.original_order.decision==='billable'?'Платная работа по рекламации · ':''}Исходный наряд № {order.original_order.number}</a>}
      {owner&&!order.warranty&&order.handed_count>0&&<a className="table-link block text-sm" href={'#/orders/'+id+'?tab=warranty'}>Рекламации и гарантия</a>}
      {partialPickup(order)&&!!order.team?.length&&<details className="text-sm">
        <summary className="cursor-pointer py-2 font-medium text-primary max-md:min-h-11">Кто выполнял работы</summary>
        <OrderTeam order={order} detail/>
      </details>}
      <div tabIndex={-1} data-part="amount" aria-label="Состав и стоимость" className="panel divide-y">{order.items.map(item=><div key={item.id} className="p-3 text-sm">
        <strong>{[item.name,item.teeth,item.shade].filter(Boolean).join(' · ')}</strong>
        {item.input_kind&&<span className={muted}>{[inputLabels[item.input_kind],item.no_input_reason].filter(Boolean).join(' · ')}</span>}
        {item.material&&<span className={muted}>{item.material}</span>}
        {item.implant_system&&<span className={muted}>Система импланта · {item.implant_system}</span>}
        {item.work_content&&<div className="break-words">{item.work_content}</div>}
        {item.technical_note&&<div className="whitespace-pre-wrap break-words">{item.technical_note}</div>}
        <UsedLots lots={item.used_lots} />
        <span className={muted}>{item.quantity} {item.unit} {order.warranty?'· По гарантии':item.no_charge?'· Без оплаты':
          order.unpriced&&!item.no_charge&&!Number(item.unit_price)?'· Нужна оценка':<>× {rub(item.unit_price)}
            {!!item.price_adjustment&&<> {item.price_adjustment<0?'−':'+'} {rub(Math.abs(item.price_adjustment))}</>}
            {' = '}{rub(workTotal(item))} · {order.transfer&&item.price_source==='legacy'?'Цена до переноса':priceSources[item.price_source]||'Цена наряда'}</>}</span>
        {owner&&item.price_decision&&<div className="my-2 space-y-1 rounded-md bg-muted/50 p-3 text-sm [overflow-wrap:anywhere]">
          <p className="font-medium">Разовая цена · {rub(item.price_decision.previous_price)} → {rub(item.price_decision.new_price)}</p>
          <p>{item.price_decision.reason}</p>
          <p className="text-xs text-muted-foreground">{item.price_decision.author} · {date(item.price_decision.created_at,true)}</p>
        </div>}
        {(!!item.applied_bp||item.adjustment_reason)&&<span className={muted}>{ruleText(item.applied_bp)}
          {item.adjustment_reason&&<> · По прайсу — {ruleText(item.clinic_bp).toLowerCase()} · {item.adjustment_reason}</>}</span>}
        {order.handover_mode&&<span data-item-state={item.id} className="whitespace-pre-line break-words text-sm font-medium">{item.canceled_at?'Отменено · '+item.cancel_reason:item.handoff_id?'Передано':
          order.status==='canceled'?'Отменено':item.fitting_id?'Назначена примерка':item.cad_blocked?
            (order.scan_state==='replace'?'Нужна замена скана':'Ждём согласования CAD'):item.quality_checked_at?'Контроль пройден':
          item.missing_sample?'Ожидает приёмки и проверки образцов':
          order.missing_source&&!order.cad_blocked_count&&order.source==='digital'&&!['physical','none'].includes(item.input_kind)?'Ожидает проверки скана':
          item.needs_check?'Ожидает контроля качества':itemExecution(order,item,order.needs_plan?'Нужен план работ':'В очереди')}</span>}
        {(owner||order.receipt_revision)&&!item.no_charge&&item.outstanding!=null&&<span className={muted}>{item.outstanding===0?'Оплачено':
          'К оплате '+rub(item.outstanding)} · {order.documents.some(d=>d.kind==='invoice')?'В счёте':'Без счёта'}</span>}
        {owner&&<ReviewDetails item={item} order={order} csrf={csrf} refresh={()=>{card.refresh();onUpdate()}} />}
      </div>)}</div>
      <div data-part="samples" tabIndex={-1} className="empty:hidden"><OrderSamples order={order} csrf={csrf} refresh={()=>{card.refresh();onUpdate()}} /></div>
      {owner&&order.active&&!order.paused&&order.source==='digital'&&order.missing_source&&
        !['source','files'].includes(order.command)&&<details>
          <summary className="mb-2 cursor-pointer font-semibold text-primary">{order.has_files?'Проверить скан':'Добавить скан'}</summary>
          <NextAction row={{...order,command:order.has_files?'files':'source',next_action:order.scan_state==='replace'?'Заменить скан':order.has_files?'Проверить файлы':'Проверить исходник'}}
            owner={owner} csrf={csrf} refresh={()=>{card.refresh();onUpdate()}} />
        </details>}
      {order.handoffs.length>0&&<div data-part="acts" tabIndex={-1} className="space-y-3">
      {!order.warranty&&<h3 className="font-semibold">Акты сдачи</h3>}
      {order.handoffs.map(receipt=>{
        const items=order.items.filter(i=>i.handoff_id===receipt.id)
        const act=order.documents.find(d=>d.kind==='act'&&d.handoff_id===receipt.id)
        return <section key={receipt.id} data-handoff={receipt.id} data-part={!act&&!order.warranty?'act':undefined} tabIndex={-1} className="panel space-y-2 p-3 text-sm">
          <strong>Получатель {receipt.recipient} · {date(receipt.handed_on)}</strong>
          <p>{items.map(i=>workTitle(i)).join(', ')} · {rub(items.reduce((s,i)=>s+workTotal(i),0))}</p>
          {order.warranty?<p className={muted}>Гарантийная замена выдана без начисления.</p>:act?<a className="table-link" href={documentPath(act.id,id)}>Акт № {act.number}</a>:
            <IssueDocuments orderId={id} handoffId={receipt.id} csrf={csrf} initialKind="act" from={link(id)} />}
        </section>
      })}
      </div>}
      {order.handover_mode&&order.planned_production&&<div data-part="fitting" tabIndex={-1}><Fittings orderId={id} csrf={csrf} onUpdate={()=>{card.refresh();onUpdate()}}/></div>}
      {order.intake&&<div data-part="question" tabIndex={-1} className="empty:hidden"><IntakeQuestion key={order.intake.version} order={order} csrf={csrf}
        onAnswer={answer=>{setPreview(answer);card.refresh();onUpdate()}}
        refresh={()=>{card.refresh();onUpdate()}}/></div>}
      <div data-part="action" tabIndex={-1} className="empty:hidden">
      <NextAction key={[id,order.command,order.handed_count,order.checked_count,order.balance,order.receipt_revision,order.intake?.version].join('-')}
        row={order} owner={owner} csrf={csrf} refresh={afterAction} />
      </div>
      {owner&&order.command==='files'&&order.can_handoff_independent&&<section aria-label="Готовые изделия" className="space-y-2">
        <h3 className="font-semibold">Можно передать отдельно</h3>
        <NextAction row={{...order,command:order.handover_mode==='self'?'handoff':'delivery',
          next_action:order.handover_mode==='self'?'Сдать':'Оформить доставку'}} csrf={csrf} refresh={afterAction} />
      </section>}
      {owner&&order.pending_quality&&(order.allow_partial_handoff&&['handoff','delivery'].includes(order.command)||
        order.command==='files'&&order.cad_blocked_count>0)&&
        <details key={'quality-'+order.checked_count}>
          <summary className="mb-2 cursor-pointer font-semibold text-primary">Проверить другое изделие</summary>
          <NextAction row={{...order,command:'check-item',next_action:'Проверить изделие'}} csrf={csrf}
            refresh={()=>{card.refresh();onUpdate()}} />
        </details>}
      {(owner||order.receipt_revision)&&order.command!=='payment'&&canPay(order)&&<details data-part="payment" tabIndex={-1}>
        <summary className="mb-2 cursor-pointer font-semibold text-primary">{order.accrual_basis==='ready'?'Учесть оплату за наряд':'Учесть оплату за выданные изделия'}</summary>
        <NextAction key={[order.balance,order.receipt_revision].join('-')} row={{...order,command:'payment'}} csrf={csrf} refresh={()=>{card.refresh();onUpdate()}} />
      </details>}
      <div className="flex flex-wrap gap-2">
        <OrderLabels order={order} />
        <RepeatWorks key={order.id} order={order} csrf={csrf} />
        {!['open','plan'].includes(order.command)&&<Button asChild variant="outline" size="sm"><a href={'#/orders/'+id+'?tab=work'}>Все сведения</a></Button>}
        {order.command!=='files'&&<Button asChild variant="outline" size="sm"><a href={'#/orders/'+id+'?tab=files'}>Файлы</a></Button>}
        <Button asChild variant="outline" size="sm"><a href={'#/orders/'+id+'?tab=chat'}>Переписка</a></Button>
        {owner&&<Button asChild variant="outline" size="sm"><a href={'#/finance/reconciliation?'+new URLSearchParams({
          clinic:order.clinic_id,from:order.first_charged_on||order.first_handed_on||order.today.slice(0,7)+'-01',to:order.today})}>Сверка</a></Button>}
      </div>
      <div data-part="documents" tabIndex={-1} className="space-y-3 border-t pt-4">
        <h3 className="font-semibold">Документы</h3>
        {order.documents.map(doc=><div key={doc.id} className="flex flex-wrap items-center justify-between gap-2">
          <a className="table-link" href={documentPath(doc.id,id)}>{docLabels[doc.kind]} № {doc.number}</a>
          <Button size="sm" variant="outline" asChild><a href={'/api.php?action=pdf&id='+doc.id}><Download />PDF</a></Button>
        </div>)}
        {canPrint(order)&&!order.documents.some(d=>d.kind==='work_order')&&
          <IssueWorkOrder orderId={id} csrf={csrf} from={link(id)} />}
        {!order.warranty&&order.first_charged_on&&(!order.active||order.accrual_basis==='ready'&&['ready','transferred'].includes(order.status))&&!order.documents.some(d=>d.kind==='invoice')&&
          (order.invoice_month?<div className="space-y-3">
            <Button asChild size="sm"><a href={monthPath(order,true)}>Открыть документы за месяц</a></Button>
            <details><summary className="cursor-pointer text-sm font-medium">Оформить отдельный документ</summary>
              <p className="my-2 text-sm text-muted-foreground">Если выставить отдельный счёт, наряд выйдет из месячной подборки.</p>
              <IssueDocuments orderId={id} csrf={csrf} from={link(id)} separateAct/>
            </details>
          </div>:<IssueDocuments orderId={id} csrf={csrf} from={link(id)} separateAct={order.active||order.handoffs.length!==1||order.act_count>0} />)}
      </div>
      {owner&&order.active&&order.handed_count>0&&order.allow_partial_handoff&&!(order.accrual_basis==='ready'&&order.first_charged_on)&&
        <CancelRemainder key={order.handed_count} row={order} csrf={csrf} refresh={()=>{card.refresh();onUpdate()}} />}
    </div>}</Result>
  </>
}

function CancelRemainder({row,csrf,refresh}) {
  const action=useMutation(csrf)
  const remaining=row.items.filter(i=>!i.handoff_id&&!i.canceled_at)
  const [checked,setChecked]=useState(false)
  return <details className="border-t pt-4 text-sm">
    <summary className="cursor-pointer font-medium text-destructive">Отменить невыданные изделия</summary>
    <form className="mt-4 space-y-3" onSubmit={event=>{
      event.preventDefault()
      action.send('journal-cancel-remainder',{id:row.id,item_ids:remaining.map(i=>i.id),reason:fields(event.currentTarget).reason},refresh)
    }}>
      <ul>{remaining.map(i=><li key={i.id}>{workTitle(i)}</li>)}</ul>
      <p>Оставшийся резерв освободится. Расход и платежи сохранятся. Итог наряда составит {rub(row.items.filter(i=>i.handoff_id).reduce((s,i)=>s+workTotal(i),0))}.</p>
      {row.accrual_basis==='ready'&&<p>После отмены останутся только проверенные и выданные изделия. Их стоимость будет начислена сейчас.</p>}
      <Field name="reason" label="Причина отмены" required maxLength={350} />
      <Label className="leading-normal"><Checkbox checked={checked} onCheckedChange={v=>setChecked(v===true)} />
        Подтверждаю отмену всех перечисленных изделий</Label>
      <Problem>{action.error}</Problem>
      <Button type="submit" variant="destructive" disabled={!checked||action.pending}>Отменить остаток наряда</Button>
    </form>
  </details>
}

function JournalScan({row,owner,csrf,refresh}) {
  const action=useMutation(csrf)
  const [checked,confirm]=useState(false)
  const {jobs}=useCadTransfer()
  const busy=jobs[row.id]?.pending
  const manual=owner&&!row.has_files&&row.command==='source'
  return <section aria-label="Скан из клиники" className="min-w-0 space-y-3">
    <h3 className="font-semibold">{row.has_files?'Проверьте скан':'Скан из клиники'}</h3>
    {!row.has_files&&<p className={muted}>{owner?'Выберите файл с компьютера или телефона. После загрузки проверьте его и согласуйте для работы.':
      'Выберите файл с компьютера или телефона. После загрузки его проверит владелец лаборатории.'}</p>}
    <CadFiles inline orderId={row.id} csrf={csrf} onChange={refresh}/>
    {manual&&<details className="text-sm">
      <summary className="cursor-pointer py-2 font-medium text-primary">Скан уже проверен в другой программе</summary>
      <form className="space-y-3 pt-2" onSubmit={event=>{
        event.preventDefault()
        if (checked&&!busy&&!action.pending) action.send('production-source',
          {order_id:row.id,reference:fields(event.currentTarget).reference},refresh)
      }}>
        <Field name="reference" required maxLength={240} label="Ссылка на скан или его номер в программе"
          onChange={()=>confirm(false)} disabled={busy||action.pending}/>
        <Label className="items-start leading-normal"><Checkbox checked={checked} disabled={busy||action.pending}
          onCheckedChange={v=>confirm(v===true)}/>Я проверил скан, он подходит для этой работы</Label>
        <Problem>{action.error}</Problem>
        <Button type="submit" disabled={!checked||busy||action.pending}>Подтвердить проверку</Button>
      </form>
    </details>}
    {row.has_files&&<a className="table-link text-sm" href={'#/orders/'+row.id+'?tab=files'}>Все файлы наряда</a>}
  </section>
}

function NextAction({row,owner,csrf,refresh}) {
  const action=useMutation(csrf)
  const [checked,setChecked]=useState(false)
  const available=row.items.filter(i=>i.quality_checked_at&&!i.handoff_id&&!i.canceled_at&&!i.cad_blocked)
  const choose=row.allow_partial_handoff&&available.length>1
  const [picked,setPicked]=useState([])
  const delivery=useDelivery()
  const {mode}=delivery
  const [defer,setDefer]=useState(false)
  const selected=choose?available.filter(i=>picked.includes(i.id)):available
  const [verified,verify]=useState([])
  function pickForHandoff(ids) {
    setPicked(ids)
    setChecked(false)
    verify([])
  }
  const places=selected.filter(i=>i.pickup_place)
  const [checkId,setCheckId]=useState(row.items.find(i=>i.needs_check)?.id||'')
  const [answers,setAnswers]=useState({})
  const inspection=row.command==='quality'||row.command==='check-item'
  const inspecting=inspection?row.items.filter(i=>i.needs_check&&(row.command==='quality'||i.id===checkId)):[]
  const ready=!inspection||completeReview(inspecting,answers)
  const id=row.id
  if (['clarify','await-answer'].includes(row.command)) return null
  if (row.command==='request-setup') return <section aria-label="Что мешает приёмке" className="space-y-3 rounded-lg border p-4 text-sm">
    <h3 className="font-semibold">Заявка сохранена. Производство не началось.</h3>
    {row.request.review&&<p>Владелец должен сверить договор. {owner&&<a className="table-link" href={'#/clinics/'+row.clinic_id}>Открыть клинику</a>}</p>}
    {Object.entries(row.request.works).map(([item,work])=><div key={item} className="space-y-1 [overflow-wrap:anywhere]">
      <p>{work.name} · {work.reason}</p>
      {owner?<Button asChild className="max-lg:min-h-11"><a href={'#/catalog/'+item+'?request='+id}>Открыть в прайсе</a></Button>:
        <p className={muted}>Владелец проверит работу в прайсе.</p>}
    </div>)}
    <Button type="button" className="max-lg:min-h-11" variant="outline" onClick={refresh}>Проверить ещё раз</Button>
  </section>
  if (row.command==='accept'&&row.intake?.tooth_conflict) return <div className="space-y-3">
    <Problem>{row.intake.tooth_conflict} Сверьте работы с владельцем лаборатории.</Problem>
    <Button variant="outline" onClick={refresh}>Обновить заявку</Button>
  </div>
  if (row.command==='accept'&&row.request) return <div className="space-y-3 text-sm">
    <p>Всё готово к приёмке. Задания и резерв материалов появятся после подтверждения.</p>
    {row.total>0&&<p>Начисление {row.intake.accrual_basis==='ready'?'после ОТК всего наряда':'при получении изделий'} · {rub(row.total)}</p>}
    <Problem>{action.error}</Problem>
    {action.error?<Button variant="outline" onClick={refresh}>Обновить заявку</Button>:
      <Button disabled={action.pending} onClick={()=>action.send('status',{id,status:'accepted',intake_version:row.intake.version},refresh)}>Принять наряд</Button>}
  </div>
  if (row.command==='accept') return <div className="space-y-3">
    {row.intake?.requires_handover&&(row.intake.accrual_basis==='review'?<Problem>Владелец должен сверить договор в разделе «Клиники».</Problem>:
      <><p className="text-sm">{row.total>0?'Начисление '+(row.intake.accrual_basis==='ready'?'после ОТК всего наряда':'при получении изделий'):'Наряд без оплаты'}
        {row.intake.accrual_revision>0&&' · версия '+row.intake.accrual_revision}</p>
        <DeliveryChoice state={delivery} origin={row.delivery_point} clinic={row.clinic_id}/></>)}
    {row.intake?.missing_plans>0&&<p className="text-sm">Без шаблона · {row.intake.missing_plans}. После приёмки владелец задаёт операции вручную.</p>}
    <CollectionReview collection={row.intake?.collection} defer={defer} onChange={setDefer}/>
    <Problem>{action.error}</Problem>
    {action.error?<Button variant="outline" onClick={refresh}>Обновить заявку</Button>:
      <Button disabled={action.pending||!row.intake?.priced||row.intake.requires_handover&&!delivery.ready(row.branch_id)}
        onClick={()=>action.send('status',{id,status:'accepted',intake_version:row.intake.version,handover_mode:mode,...delivery.payload,
          ...(defer?{defer_collection:true}:{})},refresh)}>Принять заказ</Button>}
  </div>
  if (row.command==='price'||row.command==='plan') return <div className="space-y-3 text-sm">
    <p>{row.command==='price'?'Владелец должен назначить цену каждой позиции до приёмки.':
      'В наряде есть изделия без операций. Владелец может взять план из каталога или задать его вручную.'}</p>
    <Button asChild variant="outline"><a href={'#/orders/'+id+'?tab='+(row.command==='price'?'main':'work')}>
      {row.command==='price'?'Открыть позиции':'Открыть работы'}</a></Button>
  </div>
  if (row.command==='fitting') return null
  if (row.command==='payment') return <div className="order-receipt panel p-4">
    <ReceiptForm clinic={row.clinic_id} order={row} csrf={csrf} onSave={refresh} refresh={refresh} />
  </div>
  if (row.command==='samples') return <Button variant="outline" onClick={refresh}>Обновить</Button>
  if (row.command==='sample-return') return <Button asChild><a href={'#/logistics/new?kind=return&order='+id}>{row.next_action}</a></Button>
  if (row.command==='delivery') return <Button asChild><a href={'#/logistics/new?kind=delivery&order='+id}>{row.next_action}</a></Button>
  if (row.command==='assign') return <Assign id={id} csrf={csrf} refresh={refresh} />
  if (row.command==='source'||firstScan(row)||owner&&row.command==='files'&&row.scan_state!=='replace'&&row.source==='digital')
    return <JournalScan row={row} owner={owner} csrf={csrf} refresh={refresh}/>
  if (row.command==='files') return <Button asChild><a href={'#/orders/'+id+'?tab=files'}>{row.next_action}</a></Button>
  if (!row.active&&row.handoff_count>0&&!row.warranty&&row.command==='open') return null
  if (row.command==='documents') return <Button asChild><a href={'#/orders/'+id+'?tab=docs'}>Открыть документы</a></Button>
  if (row.command==='open') return <div className="flex flex-wrap gap-2">
    {ownerStep(row)&&<p className="w-full text-sm">Ждём владельца · {ownerStep(row)}</p>}
    {row.cad_blocked_count>0&&ownerStep(row)?
      <Button asChild><a href={'#/orders/'+id+'?tab=files'}>Открыть файлы</a></Button>:
      <Button asChild><a href={'#/orders/'+id+'?tab='+(row.source==='physical'&&row.missing_source?'logistics':'work')}>
        {row.next_action==='Открыть'?'Открыть работы':row.next_action}</a></Button>}
    <Button variant="outline" onClick={refresh}>Обновить</Button>
  </div>
  const submit=event=>{
    event.preventDefault()
    const input=fields(event.currentTarget)
    const [name,body]={
      quality:['production-quality',{order_id:id,checked,...reviewProof(inspecting,answers)}],
      'check-item':['production-quality',{order_id:id,checked,item_id:checkId,...reviewProof(inspecting,answers)}],
      handoff:['journal-handoff',{id,item_ids:selected.map(i=>i.id),recipient:input.recipient,handed_on:input.handed_on,
        place_ids:places.map(i=>i.pickup_place.id).filter(place=>verified.includes(place))}],
    }[row.command]
    if (ready&&checked) action.send(name,body,refresh)
  }
  const confirm={quality:'Качество всех изделий проверено','check-item':'Качество выбранного изделия проверено',handoff:'Указанные изделия переданы получателю'}[row.command]
  return <form className="panel space-y-3 p-4" onSubmit={submit}>
    {row.total>0&&row.accrual_basis==='ready'&&['quality','check-item','handoff'].includes(row.command)&&
      <p className="text-sm text-muted-foreground">{row.first_charged_on?'Стоимость уже начислена. Повторного начисления не будет.':
        'Весь наряд будет начислен после проверки последнего изделия.'}</p>}
    {row.command==='check-item'&&<Choice label="Изделие для проверки" options={row.items.filter(i=>i.needs_check).map(i=>
      [i.id,workTitle(i)])} value={checkId} onValueChange={v=>{setCheckId(v);setChecked(false)}} />}
    {inspection&&<ReviewFields items={inspecting} answers={answers} onChange={values=>{setAnswers(values);setChecked(false)}}/>}
    {row.command==='handoff'&&<>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="font-semibold">{choose?'Выберите изделия для выдачи':'К выдаче'}</p>
        {choose&&<Button type="button" size="sm" variant="outline" disabled={action.pending}
          onClick={()=>pickForHandoff(selected.length===available.length?[]:available.map(i=>i.id))}>
          {selected.length===available.length?'Снять выбор':'Выбрать все готовые · '+available.length}
        </Button>}
      </div>
      {available.map(i=><Label key={i.id} className="min-w-0 break-words leading-normal [overflow-wrap:anywhere]">
        {choose&&<Checkbox checked={picked.includes(i.id)} disabled={action.pending} onCheckedChange={v=>
          pickForHandoff(v===true?[...picked,i.id]:picked.filter(id=>id!==i.id))} />}
        {[workTitle(i),i.no_charge?'Без оплаты':rub(workTotal(i))].filter(Boolean).join(' · ')}
      </Label>)}
      {row.warranty?<p>Гарантийная замена без начисления.</p>:<div aria-live="polite">
        {choose&&<p className="text-sm text-muted-foreground">Выбрано {selected.length} из {available.length} готовых</p>}
        <p>Сумма выдачи <strong>{rub(selected.reduce((s,i)=>s+workTotal(i),0))}</strong></p>
      </div>}
      <PickupChecks key={places.map(i=>i.pickup_place.id).join()} items={places} verified={verified} onChange={values=>{verify(values);setChecked(false)}}/>
      <Field name="recipient" required label="Получатель" maxLength={140} onChange={()=>setChecked(false)} />
      <Field name="handed_on" type="date" label="Дата сдачи" defaultValue={row.today} max={row.today} required onChange={()=>setChecked(false)} />
    </>}
    <Label className="items-start leading-normal"><Checkbox className="mt-0.5" disabled={!ready} checked={checked&&ready} onCheckedChange={v=>setChecked(v===true)} />{confirm}</Label>
    <Problem>{action.error}</Problem>
    <Button type="submit" disabled={action.pending||!checked||!ready||(row.command==='handoff'&&(!selected.length||places.some(i=>!verified.includes(i.pickup_place.id))))}>{row.next_action}</Button>
  </form>
}

function Assign({id,csrf,refresh}) {
  const tasks=useQuery('production-queue',{order:id})
  return <Result state={tasks}>{list=>{
    const open=list.filter(t=>!t.item_canceled_at&&!t.finished_at&&!t.outsourced)
    return <section aria-label="Назначения по операциям" className="space-y-3">
      <h3 className="font-semibold">Исполнители по операциям</h3>
      <ul className="divide-y rounded-lg border px-3">{open.map(t=>{
        const teeth=Array.isArray(t.item_teeth)?t.item_teeth.join(', '):t.item_teeth
        return <li key={t.id} className="space-y-1 py-3 text-sm [overflow-wrap:anywhere]">
          <p className="font-medium">{[t.name,t.item_name,teeth].filter(Boolean).join(' · ')}</p>
          {t.technician_id||t.assignee||t.started_at?
            <p className={muted}>{t.task_paused_at||t.order_paused?'Приостановлено':t.started_at?'В работе':'Назначено'} · {t.assignee}</p>:
            t.work_dispatch==='scan'?<p className={muted}>Техник возьмёт по бирке</p>:
            guided(t)?<TechnicianDecision task={t} csrf={csrf} refresh={refresh}/>:
            <ManualAssignment task={t} csrf={csrf} refresh={refresh}/>}
        </li>
      })}</ul>
      <Button variant="outline" type="button" onClick={refresh}>Обновить наряд</Button>
    </section>
  }}</Result>
}

function ManualAssignment({task,csrf,refresh}) {
  const staff=useQuery('technicians')
  const [person,setPerson]=useState('')
  const action=useMutation(csrf)
  return <Result state={staff}>{people=>people.length?<div className="flex flex-wrap items-end gap-2">
    <Choice label="Исполнитель" value={person} onValueChange={setPerson} options={people.map(p=>[p.id,p.name])} />
    <Button type="button" disabled={!person||action.pending} onClick={()=>action.send('production-assign',
      {id:task.id,order_id:task.order_id,technician_id:person,only_if_free:true},refresh)}>Назначить</Button>
    <Problem>{action.error}</Problem>
  </div>:<Button asChild><a href="#/technicians">Пригласить техника</a></Button>}</Result>
}
