import { labDay } from './lab-time'
import { useState } from 'react'
import { Eye, FilePlus2, Files } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useMutation, useQuery } from './api'
import { DocumentPaper } from './document-preview'
import { InvoiceBank } from './invoice-bank'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, billingDocLabels, fields, rub, date } from './ui'
import { BillingSearch, useBillingSearch } from './billing-search'

export const accrualLabels={handoff:'При получении изделий',ready:'После ОТК всего наряда',review:'Договор на проверке'}

export function ClinicAccrualRule({ clinic,csrf,close }) {
  const [basis,choose]=useState(clinic.accrual_basis)
  const [confirmed,confirm]=useState(false)
  const mutation=useMutation(csrf)
  return <Dialog open onOpenChange={open=>!open&&!mutation.pending&&close()}>
    <DialogContent>
      <DialogHeader><DialogTitle>Основание начисления</DialogTitle>
        <DialogDescription>{clinic.name} · {clinic.accrual_revision?'версия '+clinic.accrual_revision:'по умолчанию'}</DialogDescription>
      </DialogHeader>
      <Choice label="Когда возникает долг" options={Object.entries(accrualLabels)} value={basis}
        onValueChange={v=>{choose(v);confirm(false)}} />
      <p className="text-sm">{basis==='ready'?'Весь наряд начисляется после проверки последнего изделия. Счёт доступен до вручения. Акт оформляется при каждой выдаче.':
        basis==='review'?'Приёмка новых нарядов приостановится, пока владелец не сверит условия договора.':
        'При каждой выдаче начисляется только стоимость полученных изделий.'}</p>
      <p className="text-sm text-muted-foreground">Изменение действует при приёмке новых нарядов в журнале. У принятых нарядов сохраняется прежнее правило.</p>
      {basis!=='review'&&<Label className="items-start leading-normal"><Checkbox checked={confirmed} onCheckedChange={v=>confirm(v===true)}/>Я сверил основание начисления с договором</Label>}
      <Problem>{mutation.error}</Problem>
      <DialogFooter><Button variant="outline" disabled={mutation.pending} onClick={close}>Отмена</Button>
        <Button disabled={mutation.pending||(basis===clinic.accrual_basis&&clinic.accrual_revision>0)||(basis!=='review'&&!confirmed)}
          onClick={()=>mutation.send('journal-accrual',{clinic:clinic.id,basis,confirmed,revision:clinic.accrual_revision},close)}>Сохранить</Button></DialogFooter>
    </DialogContent>
  </Dialog>
}

export function ClinicBillingRule({ clinic, mutation, onSave }) {
  return <form className="space-y-4" onSubmit={event=>{
    event.preventDefault()
    mutation.send('clinic-billing',{id:clinic.id,...fields(event.currentTarget)},onSave)
  }}>
    <Choice label="Как готовить комплект после готовности" name="mode" defaultValue={clinic.billing_mode}
      options={[[ 'manual','Вручную' ],[ 'per_order','На каждый наряд' ],[ 'monthly','За календарный месяц' ]]} />
    <Problem>{mutation.error}</Problem>
    <Button type="submit" disabled={mutation.pending}>Сохранить</Button>
  </form>
}

export function BillingPreparations({ csrf,journal,invoiceOnly=false }) {
  const [mode,setMode]=useState(journal||invoiceOnly?'handoff':'per_order')
  const [period,setPeriod]=useState('all')
  const [doctor,setDoctor]=useState('all')
  const [chosen,setChosen]=useState([])
  const [open,setOpen]=useState(false)
  const grouped=mode==='monthly'||mode==='handoff'
  const handoff=mode==='handoff'
  const search=useBillingSearch('billing-preparations',{mode,...(grouped&&{period,doctor})})
  const selection=new Set(chosen.map(row=>row.order_id))
  const first=chosen[0]
  const compatible=row=>!first||first.clinic_id===row.clinic_id&&first.period===row.period&&first.accrual_basis===row.accrual_basis
  function toggle(row,checked) {
    if (!checked) setChosen(list=>list.filter(entry=>entry.order_id!==row.order_id))
    else if (compatible(row)) setChosen(list=>list.length>=50||list.some(entry=>entry.order_id===row.order_id)?list:[...list,row])
  }
  function change(setter,value) {
    setter(value)
    search.setPage(1)
    setChosen([])
  }
  return <><Heading title={invoiceOnly?'Подготовка счёта':'Подготовка документов'} back={invoiceOnly?'#/finance':'#/documents'}>
    {invoiceOnly&&<Button asChild><a href="#/documents/new">Счёт на один наряд</a></Button>}
    {journal&&<Button size="lg" asChild><a href="#/documents/preparation?mode=month">Собрать за месяц</a></Button>}
  </Heading>
    <div className="mb-4 space-y-4">
      {!invoiceOnly&&<div className="max-w-sm">
        <Choice label="Комплекты" value={mode} onValueChange={value=>change(setMode,value)}
          options={[[ 'handoff','Начисления без счёта' ],[ 'per_order','На наряд' ],[ 'monthly','За месяц' ]]} />
      </div>}
      {mode==='handoff'&&<p className="text-sm text-muted-foreground">Наряды с полным начислением, включая наряды с актом. В один счёт можно включить работы одной клиники за один месяц с одинаковым основанием начисления.</p>}
      <BillingSearch search={search} invoiceOnly={invoiceOnly} />
    </div>
    {grouped&&first&&<section className="panel mb-4 space-y-2 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <strong>{first.clinic} · {first.period}</strong>
        <span className="text-sm">Выбрано {chosen.length} из 50 · {rub(chosen.reduce((sum,row)=>sum+Number(row.total),0))}</span>
      </div>
      <p className="break-words text-sm text-muted-foreground">В комплекте {chosen.map(row=>'№ '+row.number).join(', ')}</p>
      {handoff&&<MatchingOrders clinic={first.clinic_id} period={first.period} doctor={doctor} basis={first.accrual_basis}
        selection={selection} add={rows=>setChosen([...chosen,...rows].slice(0,50))} />}
      <div className="flex flex-wrap gap-2">
        <Button type="button" onClick={()=>setOpen(true)}>{handoff?'Предпросмотр общего счёта':'Предпросмотр комплекта'}</Button>
        <Button type="button" variant="outline" onClick={()=>setChosen([])}>Очистить выбор</Button>
      </div>
      <Dialog open={open} onOpenChange={setOpen}>
        {open&&<PeriodPreview invoiceOnly={invoiceOnly} csrf={csrf} params={{mode,clinic:first.clinic_id,period:first.period,orders:chosen.map(row=>row.order_id).join(',')}} />}
      </Dialog>
    </section>}
    <Result state={search.result}>{({rows,periods,doctors})=><>
      {grouped&&<>
        <div className="mb-3 grid max-w-2xl gap-3 sm:grid-cols-2">
          <Choice label="Период" value={period} onValueChange={value=>{change(setPeriod,value);setDoctor('all')}}
            options={[[ 'all','Все месяцы' ],...periods.map(value=>[value,value])]} />
          {!invoiceOnly&&<Choice label="Врач" value={doctor} onValueChange={value=>change(setDoctor,value)}
            options={[[ 'all','Все врачи' ],...doctors.map(row=>[row.key,row.label])]} />}
        </div>
        <p className="mb-3 text-sm text-muted-foreground">Отметьте до 50 нарядов одной клиники за один месяц. Поиск и смена страницы сохраняют выбор. Изменение {invoiceOnly?'периода':'периода или врача'} очищает его.</p>
      </>}
      {!rows.length?<section className="panel"><Empty title={search.query?'По вашему запросу наряды не найдены':'Комплектов для подготовки пока нет'} /></section>:
        <section className="panel"><PreparationTable invoiceOnly={invoiceOnly} rows={rows} selection={grouped?selection:null} toggle={toggle} compatible={compatible} /></section>}
    </>}</Result>
  </>
}

function MatchingOrders({ clinic,period,doctor,selection,add,basis }) {
  const result=useQuery('billing-preparations',{mode:'handoff',suggest_clinic:clinic,period,doctor,basis})
  return <Result state={result}>{data=>{
    const extra=data.rows.filter(row=>!selection.has(row.order_id)).slice(0,50-selection.size)
    if (!extra.length) return data.count>50?<p className="text-sm">Остальные наряды можно включить в следующий счёт.</p>:null
    return <Button type="button" className="h-auto whitespace-normal p-0" variant="link" onClick={()=>add(extra)}>
      Добавить ещё {extra.length} за этот месяц · {rub(extra.reduce((n,r)=>n+Number(r.total),0))}
    </Button>
  }}</Result>
}

export function NewDocumentPackage({csrf,params}) {
  const clinics=useQuery('clinics')
  const [clinic,setClinic]=useState(params.get('clinic')||'')
  const [period,setPeriod]=useState(labDay(new Date()).slice(0,7))
  const [selection,setSelection]=useState(new Map())
  const [open,setOpen]=useState(false)
  const search=useBillingSearch(clinic?'document-package-orders':null,{clinic})
  const request={clinic,period,mode:'selection',orders:[...selection.keys()].sort().join(',')}
  function select(order,checked) {
    setSelection(previous=>{
      const next=new Map(previous)
      if (checked&&next.size<50) next.set(order.id,order)
      if (!checked) next.delete(order.id)
      return next
    })
  }
  return <>
    <Heading title="Комплект по нескольким нарядам" description="Один счёт, один акт и детализация для выбранных нарядов" back="#/documents/new"/>
    <section className="panel space-y-4 p-5" data-register="">
      <div className="flex flex-wrap items-end gap-3">
        <Choice label="Клиника" options={(clinics.data||[]).map(row=>[row.id,row.name])} value={clinic}
          onValueChange={value=>{setClinic(value);setSelection(new Map())}}/>
        <Field type="month" label="Расчётный месяц" value={period} min="2000-01" max="2099-12" onChange={event=>setPeriod(event.target.value)}/>
      </div>
      {clinic&&<>
        <div className="flex flex-wrap items-center gap-2">
          <div className="min-w-0 flex-1"><BillingSearch search={search}/></div>
          <span data-register-columns="" className="empty:hidden"/>
        </div>
        <Result state={search.result}>{data=><Table className="register-table" aria-label="Наряды для комплекта">
          <TableHeader><TableRow><TableHead>Наряд</TableHead><TableHead>Врач</TableHead><TableHead>Сумма</TableHead></TableRow></TableHeader>
          <TableBody>{data.rows.map(order=><TableRow key={order.id}>
            <TableCell><Label className="flex items-center gap-3">
              <Checkbox checked={selection.has(order.id)} disabled={!selection.has(order.id)&&selection.size>=50}
                onCheckedChange={value=>select(order,value===true)}/>
              № {order.number} · {order.title}
            </Label></TableCell>
            <TableCell>{order.doctor||'—'}</TableCell><TableCell>{rub(order.total)}</TableCell>
          </TableRow>)}</TableBody>
        </Table>}</Result>
        <div className="flex flex-wrap items-center gap-3">
          <span className="mr-auto text-sm">Выбрано {selection.size} · {rub([...selection.values()].reduce((sum,r)=>sum+Number(r.total),0))}</span>
          {selection.size>0&&<Button type="button" variant="outline" onClick={()=>setSelection(new Map())}>Снять выделение</Button>}
          <Button type="button" disabled={!selection.size||!period} onClick={()=>setOpen(true)}><Eye/>Предпросмотр комплекта</Button>
        </div>
      </>}
    </section>
    <Dialog open={open} onOpenChange={setOpen}>{open&&<PeriodPreview csrf={csrf} params={request}/>}</Dialog>
  </>
}

export function OrderPackageDialog({clinic,orders,csrf,from,close}) {
  const request={clinic,orders:orders.join(','),mode:'selection',period:labDay(new Date()).slice(0,7)}
  return <Dialog open onOpenChange={open=>{if(!open)close()}}>
    <PeriodPreview csrf={csrf} params={request} from={from}/>
  </Dialog>
}

function PeriodPreview({ csrf,params,invoiceOnly,from }) {
  const handoff=params.mode==='handoff'
  const [credit,setCredit]=useState(!invoiceOnly)
  const request=handoff?{...params,use_credit:credit?'1':'0'}:params
  const result=useQuery('period-document-preview',request)
  const mutation=useMutation(csrf)
  const [due,setDue]=useState('')
  return <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-[940px]">
    <DialogHeader><DialogTitle>{handoff?'Общий счёт':'Комплект'} за {params.period}</DialogTitle>
      <DialogDescription>{handoff?'Ранее полученные оплаты учтены. Акты остаются у каждой выдачи.':'Счёт и детализация для выбранных нарядов. Общий акт выпустим, если по нарядам ещё нет отдельных актов.'}</DialogDescription></DialogHeader>
    <Result state={result}>{draft=>{
      const acts=draft.snapshot.existing_acts??[]
      const tabs=Object.entries(billingDocLabels).filter(([kind])=>kind!=='act'||!acts.length)
      return <>
      <InvoiceBank check={draft.bank_check} seller={draft.snapshot.seller} csrf={csrf}
        refresh={()=>{mutation.setError('');result.refresh()}}/>
      {draft.offered?.length>0&&<Label className="items-start leading-normal">
        <Checkbox checked={credit} onCheckedChange={v=>setCredit(v===true)} />
        Зачесть аванс клиники · {draft.offered.map(r=>r.reference+' — '+rub(r.amount)).join(', ')}
      </Label>}
      {handoff?<DocumentPaper snapshot={draft.snapshot} total={draft.total} kind="invoice" title={'Счёт за '+params.period} />:<Tabs defaultValue="invoice">
        <TabsList aria-label="Документы комплекта">{tabs.map(([kind,label])=><TabsTrigger key={kind} value={kind}>{label}</TabsTrigger>)}</TabsList>
        {tabs.map(([kind,label])=><TabsContent key={kind} value={kind}>
          <DocumentPaper snapshot={draft.snapshot} total={draft.total} kind={kind} title={label+' за '+params.period} />
        </TabsContent>)}
      </Tabs>}
      {acts.length>0&&<p className="text-sm text-muted-foreground">Отдельные акты уже выпущены по нарядам {acts.map(act=>'№ '+act.order_number).join(', ')}.</p>}
      <form className="space-y-3" onSubmit={event=>{
        event.preventDefault()
        if (draft.bank_check) return
        mutation.send('period-document-issue',{...request,finance_version:draft.finance_version,pay_due_on:due,preview_hash:draft.preview_hash},response=>{
          window.location.hash='/documents/'+response.id+(from?'?from='+encodeURIComponent(from):'')
        })
      }}>
        <Field label="Оплатить до" type="date" value={due} onChange={event=>setDue(event.target.value)} />
        <Problem>{mutation.error}</Problem>
        <DialogFooter><DialogClose asChild><Button type="button" variant="outline">Вернуться</Button></DialogClose>
          {mutation.error&&!draft.bank_check&&<Button type="button" variant="outline" onClick={()=>{mutation.setError('');result.refresh()}}>Обновить предпросмотр</Button>}
          <Button type="submit" disabled={mutation.pending||!!draft.bank_check}>{handoff?'Выпустить счёт':'Выпустить комплект'}</Button></DialogFooter>
      </form>
    </>}}</Result>
  </DialogContent>
}

function preparationLink(row,selection) {
  if (selection&&row.mode!=='handoff') return '#/orders/'+row.order_id
  return '#/documents/new?order='+row.order_id+(row.mode==='handoff'?'':'&prepared=1')
}

function PreparationTable({ rows,selection,toggle,compatible,invoiceOnly }) {
  return <Table aria-label="Наряды для подготовки документов">
    <TableHeader><TableRow>{selection&&<TableHead className="w-10"><span className="sr-only">Включить</span></TableHead>}
      <TableHead>Наряд</TableHead><TableHead>{invoiceOnly?'Клиника':'Клиника и врач'}</TableHead>
      <TableHead>Стоимость работ и позиций</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
    <TableBody>{rows.map(row=><TableRow key={row.order_id}>
      {selection&&<TableCell><Checkbox aria-label={'Включить наряд № '+row.number} checked={selection.has(row.order_id)}
        disabled={!compatible(row)||!selection.has(row.order_id)&&selection.size>=50} onCheckedChange={value=>toggle(row,value===true)} /></TableCell>}
      <TableCell><a className="table-link" href={preparationLink(row,selection)}>№ {row.number}{row.title&&' · '+row.title}</a>
        <small className="block text-muted-foreground">{row.accrual_basis&&accrualLabels[row.accrual_basis]+' · '}{date(row.ready_on)}{row.clinic_reference&&' · '+row.clinic_reference}</small></TableCell>
      <TableCell>{row.clinic}<small className="block text-muted-foreground">{row.doctor}</small></TableCell>
      <TableCell>{rub(row.total)}</TableCell>
      <TableCell className="text-right"><Actions label={'Действия наряда № '+row.number}
        items={[(!selection||row.mode==='handoff')?{
          text:row.mode==='handoff'?'Подготовить счёт':'Открыть комплект',icon:row.mode==='handoff'?FilePlus2:Files,
          href:preparationLink(row,selection),
        }:{text:'Открыть наряд',icon:Eye,href:preparationLink(row,selection)}]}/></TableCell>
    </TableRow>)}</TableBody>
  </Table>
}
