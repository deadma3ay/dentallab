import { useEffect, useState } from 'react'
import { ChevronLeft, ChevronRight, Download, Eye, FileCheck, FileText, ListTree, Pencil, Plus, SlidersHorizontal } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog } from '@/components/ui/dialog'
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useQuery } from './api'
import { DocumentQuickView } from './document-quick-view'
import { clinicPath } from './clinic-sections'
import { Actions, Empty, Field, FilterGroup, Heading, Problem, Result, SearchBox, date, docLabels, managesClinics, rub } from './ui'

const types=[['all','Все'],['invoice','Счета'],['act','Акты'],['detail','Детализация'],['work_order','Заказ-наряды']]
const payments=[['all','Все статусы'],['unpaid','Не оплачен'],['partial','Частично оплачен'],
  ['paid','Оплачен'],['overpaid','Переплата'],['overdue','Просрочен'],['cancelled','Отменён'],['none','Статус не указан']]
const periods=[['all','За всё время'],['quarter','Текущий квартал'],['year','Этот год']]
const defaultFilters={kind:'all',period:'all',payment:'all',from:'',to:''}
const payNames=Object.fromEntries(payments)
const docIcons={invoice:FileText,act:FileCheck,detail:ListTree,work_order:ListTree}

function getFilters(params) {
  return Object.fromEntries(Object.entries(defaultFilters).map(([field,initial])=>[field,params.get(field)??initial]))
}

function WorkBalances({ works,clinic }) {
  const basis=[works.on_handoff&&'выдачи',works.on_ready&&'прохождения ОТК',works.on_invoice&&'выставления счёта'].filter(Boolean)
  const link=clinic&&works.first_charge&&'#/finance/reconciliation?'+new URLSearchParams({
    clinic,from:works.first_charge,to:works.today,view:'items',state:'open'})
  return <section aria-label="Остатки за всё время" className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h2 className="font-semibold">Остатки за всё время</h2>
      {link&&<a className="table-link inline-flex min-h-11 items-center text-sm lg:min-h-8" href={link}>Сверить по работам</a>}
    </div>
    <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      {[
        ['К получению по работам',works.outstanding],['Из них по счетам',works.billed],
        ['Без счёта',works.unbilled],['Свободный аванс',works.available],
      ].map(([label,amount],index)=><div key={label} className={'flex min-w-0 flex-wrap items-baseline justify-between gap-x-2 sm:block '+
        (index===3?'border-t pt-3 sm:border-t-0 sm:pt-0 lg:border-l lg:pl-5':'')}>
        <dt className="text-sm text-muted-foreground">{label}</dt>
        <dd className={'break-words font-[650] tabular-nums '+(index===0?'text-xl':'text-lg')}>{rub(amount)}</dd>
      </div>)}
    </dl>
    <p className="text-sm text-muted-foreground">
      {!!basis.length&&'Начисляем на дату '+basis.join(' или ')+' по условиям наряда. '}
      {works.available>0&&'Свободный аванс уменьшит долг после распределения. '}
      {works.on_invoice&&link&&'В сверке по работам видны только наряды журнала.'}
    </p>
  </section>
}

export function InvoiceTotals({ totals,works,clinic,filtered=false }) {
  const hasOverpayment=Number(totals.overpaid)>0
  const refunded=Number(totals.refunded??0)
  const appliedDiffers=Number(totals.applied)!==Number(totals.paid)-refunded
  const items=[['Выставлено по счетам',totals.total],['Получено по счетам',totals.paid],...(refunded?[['Возвращено',refunded]]:[]),
    ...(appliedDiffers?[['Учтено по счетам',totals.applied]]:[]),
    ['Остаток по счетам',totals.due],...(hasOverpayment?[['Переплата',totals.overpaid]]:[])]
  const columns=items.length===3?'sm:grid-cols-3':items.length===4?'sm:grid-cols-2 lg:grid-cols-4':
    items.length===5?'sm:grid-cols-2 xl:grid-cols-5':'sm:grid-cols-2 xl:grid-cols-6'
  return <Card className="mb-6 py-4 shadow-none"><CardContent className="space-y-3">
    {works&&<WorkBalances works={works} clinic={clinic}/>}
    <details open={filtered||hasOverpayment||!works}>
      <summary>{filtered?'Итоги по счетам с учётом фильтров':'Итоги по счетам'}</summary>
      <dl className={'mt-3 grid gap-3 '+columns}>
        {items.map(([label,amount])=><div key={label}>
          <dt className="text-sm text-muted-foreground">{label}</dt><dd className="break-words text-lg font-[650]">{rub(amount)}</dd>
        </div>)}
      </dl>
    </details>
  </CardContent></Card>
}

export function Documents({ user, params:routeParams, finance=false,clinic,reception=false,order }) {
  // A nested register has its own search. It must not replace the order tab,
  // the source list's filters, or the return address stored in the URL.
  const [localParams,setLocalParams]=useState(()=>new URLSearchParams())
  const params=order?localParams:routeParams
  const section=clinic?clinicPath(clinic):finance||reception?'#/finance':'#/documents'
  const here=order?location.hash:section+(params.size?'?'+params:'')
  const initialQuery=params.get('q')??''
  const applied=getFilters(params)
  const [query,setQuery]=useState(initialQuery)
  const [filtersOpen,setFiltersOpen]=useState(false)
  const page=Math.max(1,Number(params.get('page'))||1)
  const result=useQuery('documents',{...applied,q:initialQuery,finance:finance?'1':'0',page,clinic,order})
  const filtersActive=Boolean(initialQuery || Object.entries(applied).some(([field,value])=>value!==defaultFilters[field]))
  function change(updates,replace=false) {
    const next=new URLSearchParams(params)
    for (const [field,value] of Object.entries(updates)) {
      if (value===''||value==='all'||(field==='page'&&value===1)||(field==='period'&&value==='custom')) next.delete(field)
      else next.set(field,value)
    }
    if (order) {setLocalParams(next);return}
    const hash=section+(next.size?'?'+next:'')
    if (replace) { window.history.replaceState(null,'',hash); window.dispatchEvent(new HashChangeEvent('hashchange')) }
    else window.location.hash=hash
  }
  useEffect(()=>setQuery(initialQuery),[initialQuery])
  useEffect(()=>{
    if (query.trim()===initialQuery) return
    const debounce=setTimeout(()=>change({q:query.trim(),page:1},true),250)
    return ()=>clearTimeout(debounce)
  },[query,initialQuery,params])
  const activeTab=finance?'invoice':applied.kind
  return <>
    {!order&&!clinic&&<Heading title={reception||finance&&managesClinics(user.role)?'Расчёты':finance?'Финансы':'Документы'} description={finance?'Долг за работы, счета и авансы всех клиник':'Счета, акты, детализация и заказ-наряды'}>
      {(reception||finance&&managesClinics(user.role))&&<Button variant="outline" asChild><a href="#/documents">Документы</a></Button>}
      {finance&&<Button variant="outline" asChild><a href="#/finance/reconciliation">Сверка расчётов</a></Button>}
      {finance&&<Button variant="outline" asChild><a href="#/finance/advances">Платежи и авансы</a></Button>}
      {finance&&result.data?.finance_access?.issue&&<Button asChild><a href="#/documents/preparation">Подготовить счёт</a></Button>}
      {finance&&user.role==='owner'&&<Button variant="outline" asChild><a href="#/finance/profitability">Рентабельность</a></Button>}
      {!finance&&managesClinics(user.role)&&<>
        <Button size="lg" variant="outline" asChild><a href="#/documents/new?kind=work_order">Подготовить бланк наряда</a></Button>
        <Button size="lg" variant="outline" asChild><a href="#/documents/preparation">Подготовка</a></Button>
        <Button size="lg" asChild><a href="#/documents/new"><Plus />Создать документ</a></Button>
      </>}
    </Heading>}
    {finance&&result.data?.totals&&<InvoiceTotals totals={result.data.totals} works={result.data.work_totals}
      clinic={clinic} filtered={filtersActive}/>}
    <section className="panel doc-register" aria-label="Реестр документов">
      <Tabs value={activeTab} onValueChange={kind=>change({kind,page:1})} className="gap-0">
        <div className="registry-toolbar">
          <TabsList className="line-tabs" aria-label="Тип документа">
            {(finance?[['invoice','Счета']]:types).map(([value,label])=><TabsTrigger key={value} value={value}>{label}</TabsTrigger>)}
          </TabsList>
          <div className="registry-tools">
            <SearchBox label="Найти документ" placeholder="Найти документ" value={query} onChange={event=>setQuery(event.target.value)} />
            <Sheet open={filtersOpen} onOpenChange={setFiltersOpen}>
              <SheetTrigger asChild><Button type="button" variant="outline"><SlidersHorizontal />Фильтры</Button></SheetTrigger>
              {filtersOpen&&<DocumentFilters showPayments={result.data?.can_view_payments!==false&&!!result.data} applied={applied} finance={finance} query={initialQuery} clinic={clinic} order={order}
                onApply={draft=>{change({...draft,page:1});setFiltersOpen(false)}} />}
            </Sheet>
          </div>
        </div>
        <TabsContent value={activeTab}>
          <Result state={result}>{data=><>
            {filtersActive&&<div className="registry-results">
              <span>Найдено: {data.count} из {data.all}</span>
              <Button variant="ghost" size="sm" onClick={()=>{setQuery('');change({...defaultFilters,q:'',page:1})}}>Сбросить фильтры</Button>
            </div>}
            <div className="border-t">
              {data.rows.length?<DocumentTable rows={data.rows} balances={finance||Boolean(order&&data.can_view_payments!==false)} user={user} returnTo={here} />
                :<Empty icon={FileText} title={filtersActive?'Документы не найдены':'Документов пока нет'}
                  message={filtersActive?undefined:'Выпустите документ по готовому заказу.'} />}
            </div>
            {data.count>20&&<div className="flex items-center justify-between gap-2 border-t px-5 py-3">
              <span className="text-sm text-muted-foreground">{(page-1)*20+1}–{Math.min(page*20,data.count)} из {data.count}</span>
              <div className="flex gap-2">
                <Button size="icon-sm" variant="outline" aria-label="Предыдущая страница" disabled={page<=1} onClick={()=>change({page:page-1})}><ChevronLeft /></Button>
                <Button size="icon-sm" variant="outline" aria-label="Следующая страница" disabled={page*20>=data.count} onClick={()=>change({page:page+1})}><ChevronRight /></Button>
              </div>
            </div>}
          </>}</Result>
        </TabsContent>
      </Tabs>
    </section>
  </>
}

function DocumentFilters({ applied,finance,query,clinic,order,onApply,showPayments }) {
  const [draft,setDraft]=useState(applied)
  const [forCount,setForCount]=useState(applied)
  const valid=!draft.from || !draft.to || draft.from<=draft.to
  useEffect(()=>{
    if (!valid) return
    const timer=setTimeout(()=>setForCount(draft),220)
    return ()=>clearTimeout(timer)
  },[draft,valid])
  const count=useQuery('documents',{...forCount,q:query,finance:finance?'1':'0',page:1,clinic,order})
  const update=value=>setDraft(current=>({...current,...value}))
  return <SheetContent side="right" className="doc-filters w-full sm:max-w-sm">
    <SheetHeader><SheetTitle>Фильтры</SheetTitle><SheetDescription>Журнал документов</SheetDescription></SheetHeader>
    <div className="filters-body">
      {!finance&&<FilterGroup label="Тип документа" value={draft.kind} values={types} onChange={kind=>update({kind})} />}
      <FilterGroup label="Дата создания" value={draft.from||draft.to?'':draft.period} values={periods}
        onChange={period=>update({period,from:'',to:''})} />
      <div className="grid grid-cols-2 gap-3">
        <Field label="С" type="date" value={draft.from} onChange={event=>update({from:event.target.value,period:'all'})} />
        <Field label="По" type="date" value={draft.to} onChange={event=>update({to:event.target.value,period:'all'})} />
      </div>
      {!valid&&<Problem>Дата «По» должна быть не раньше даты «С».</Problem>}
      {showPayments&&<FilterGroup label="Статус счёта" value={draft.payment} values={finance?payments.filter(([key])=>!['none','cancelled'].includes(key)):payments}
        onChange={payment=>update({payment})} />}
    </div>
    <SheetFooter>
      <Button variant="outline" onClick={()=>setDraft(defaultFilters)}>Сбросить</Button>
      <Button disabled={!valid} onClick={()=>onApply(draft)}>{count.data&&forCount===draft?'Показать · '+count.data.count:'Показать документы'}</Button>
    </SheetFooter>
  </SheetContent>
}

function DocumentTable({ rows,balances,returnTo,user }) {
  const [selected,setSelected]=useState(null)
  return <><Table aria-label="Выпущенные документы" className="doc-table min-w-[740px]">
    <TableHeader><TableRow><TableHead>Документ</TableHead><TableHead>Контрагент</TableHead><TableHead>Дата создания</TableHead>
      <TableHead className="text-right">Сумма</TableHead>{balances&&<TableHead className="text-right">Остаток</TableHead>}<TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
    <TableBody>{rows.map(doc=>{
      const href='#/documents/'+doc.id+'?from='+encodeURIComponent(returnTo)
      const title=docLabels[doc.kind]+' № '+doc.number+' от '+date(doc.issued_on??doc.created_at)
      const Icon=docIcons[doc.kind]
      const tone=doc.cancelled_at?'bg-muted text-muted-foreground':['paid','overpaid'].includes(doc.payment_state)?'doc-paid':doc.payment_state==='overdue'?'doc-overdue':'doc-unpaid'
      return <TableRow key={doc.id}>
        <TableCell className="whitespace-normal">
          <div className="flex items-center gap-3">
            <span className="doc-kind-icon" data-kind={doc.kind}><Icon size={16} /></span>
            <div><button type="button" className="table-link" onClick={()=>setSelected(doc.id)}>{title}</button>
              <div className="mt-1 text-xs text-muted-foreground">
                {doc.kind==='invoice'&&doc.payment_state?<Badge className={'rounded-full '+tone} variant="outline"><span className="size-1.5 rounded-full bg-current" />{payNames[doc.payment_state]}</Badge>
                  :doc.cancelled_at?'Отменён':doc.kind!=='invoice'&&doc.invoice_number&&doc.kind!=='work_order'?'К счёту № '+doc.invoice_number:'Заказ № '+doc.order_number}
              </div>
              {doc.billing_period&&<div className="mt-1 text-xs text-muted-foreground">Период {doc.billing_period}</div>}
            </div>
          </div>
        </TableCell>
        <TableCell data-label="Контрагент" className="whitespace-normal">{doc.clinic}{doc.clinic_inn&&<div className="mt-1 text-xs text-muted-foreground">ИНН {doc.clinic_inn}</div>}</TableCell>
        <TableCell data-label="Дата создания" className="text-xs text-muted-foreground">{date(doc.created_at)}</TableCell>
        <TableCell data-label="Сумма" className="fin-value text-right">{doc.kind==='work_order'?'—':rub(balances&&doc.kind==='invoice'?doc.effective_total:doc.total)}</TableCell>
        {balances&&<TableCell data-label="Остаток" className="fin-value text-right">
          {doc.kind==='invoice'&&doc.paid!=null&&!doc.cancelled_at?rub(doc.effective_total-doc.paid):'—'}
        </TableCell>}
        <TableCell className="document-actions"><div className="flex justify-end gap-1">
          <Actions label={'Действия: '+title} items={[
            {text:'Предпросмотр',icon:Eye,onSelect:()=>setSelected(doc.id)},
            {text:'Скачать PDF',icon:Download,href:'/api.php?action=pdf&id='+doc.id},
            ...(doc.editable&&managesClinics(user.role)&&(doc.kind!=='work_order'||!doc.order_canceled)?[{text:'Изменить',icon:Pencil,href:href+'&mode=edit'}]:[]),
            {text:'Открыть документ',icon:FileText,href},
          ]} />
        </div></TableCell>
      </TableRow>
    })}</TableBody>
  </Table>
    <Dialog open={selected!==null} onOpenChange={open=>{if(!open)setSelected(null)}}>
      {selected&&<DocumentQuickView key={selected} id={selected} user={user} returnTo={returnTo} onSelect={setSelected} />}
    </Dialog>
  </>
}
