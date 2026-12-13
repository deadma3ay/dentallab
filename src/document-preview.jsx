import { workTotal, ruleText } from './journal-amounts'
import { useEffect, useState } from 'react'
import { Eye, FileText } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useMutation, useQuery } from './api'
import { operationAmount, operationQuantityLabel, operationRateUnit } from './operation-billing'
import { clinicPath, isClinicActivityPath } from './clinic-sections'
import { IssueWorkOrder, WorkOrderPaper } from './work-order'
import { BillingSearch, useBillingSearch } from './billing-search'
import { InvoiceBank } from './invoice-bank'
import { Choice, Empty, Field, Heading, Problem, Result, billingDocLabels, date, docLabels, rub } from './ui'

export function documentScopeLabel(snapshot) {
  return snapshot.period?'За период '+snapshot.period+' · заказов '+snapshot.orders.length:
    'Заказ № '+snapshot.order_number+' · '+snapshot.title
}

export function DocumentPaper({ snapshot, total, kind, title }) {
  if (kind==='work_order') return <WorkOrderPaper snapshot={snapshot} title={title} />
  const {seller,client,items,operations}=snapshot
  const discount=items.reduce((sum,i)=>sum-Math.min(i.price_adjustment||0,0),0)
  const markup=items.reduce((sum,i)=>sum+Math.max(i.price_adjustment||0,0),0)
  const doctors=new Map(kind==='detail'?(snapshot.orders??[]).map(order=>[String(order.number),order.doctor]):[])
  const orderLabel=number=>['Заказ № '+number,doctors.get(String(number))].filter(Boolean).join(' · ')
  return <Card className="print-document w-full shadow-none">
    <CardHeader className="border-b">
      <CardTitle className="text-xl">{title}</CardTitle>
      <p className="text-sm text-muted-foreground">{documentScopeLabel(snapshot)}</p>
      {kind!=='act'&&snapshot.charge_label&&<p className="text-sm text-muted-foreground">{snapshot.charge_label}</p>}
      {kind==='detail'&&snapshot.doctor&&<p className="text-sm text-muted-foreground">Врач · {snapshot.doctor}</p>}
    </CardHeader>
    <CardContent className="space-y-6">
      <div className="form-grid text-sm">
        <PartySummary heading="Исполнитель" party={seller} />
        <PartySummary heading="Заказчик" party={client} />
      </div>
      {snapshot.conditions&&<p className="whitespace-pre-line text-sm"><strong>Условия поставки</strong><br />{snapshot.conditions}</p>}
      <Table className="document-lines" aria-label="Строки документа">
        <TableHeader><TableRow><TableHead>Позиция</TableHead><TableHead>Количество</TableHead><TableHead>Тариф</TableHead><TableHead className="text-right">Сумма</TableHead></TableRow></TableHeader>
        <TableBody>
          {items.map((item,index)=><TableRow key={'item'+index}><TableCell>{item.name}
            {item.no_charge&&<small className="block text-muted-foreground">Без оплаты</small>}
            {!!item.price_adjustment&&<small className="block text-muted-foreground">{ruleText(item.applied_bp)} · {rub(Math.abs(item.price_adjustment))}</small>}
            {(item.sku||item.order_number)&&<div className="text-xs text-muted-foreground">
              {[item.order_number&&orderLabel(item.order_number),item.sku].filter(Boolean).join(' · ')}</div>}</TableCell>
            <TableCell>{item.quantity} {item.unit??'шт.'}</TableCell><TableCell>{rub(item.unit_price)}</TableCell><TableCell className="text-right">{rub(workTotal(item))}</TableCell></TableRow>)}
          {operations.map((work,index)=><TableRow key={'work'+index}><TableCell>{work.name}
            {work.order_number&&<div className="text-xs text-muted-foreground">{orderLabel(work.order_number)}</div>}</TableCell><TableCell>{operationQuantityLabel(work)}</TableCell>
            <TableCell>{rub(work.rate)} / {operationRateUnit(work)}</TableCell>
            <TableCell className="text-right">{work.included?'Включено':rub(operationAmount(work))}</TableCell></TableRow>)}
        </TableBody>
      </Table>
      <div className="space-y-1 border-t pt-4 text-right text-sm">
        {!!(discount||markup)&&<p>Позиции по тарифу · {rub(items.reduce((sum,i)=>sum+i.quantity*i.unit_price,0))}</p>}
        {!!discount&&<p>Скидка по позициям · {rub(discount)}</p>}
        {!!markup&&<p>Надбавка по позициям · {rub(markup)}</p>}
        {Boolean(snapshot.prior_correction)&&<p>Ранее согласованная корректировка · {rub(snapshot.prior_correction)}</p>}
        {Boolean(snapshot.billing?.discount)&&<p>Скидка {snapshot.billing.discount_rate/100}% · {rub(snapshot.billing.discount)}</p>}
        {Boolean(snapshot.billing?.delivery)&&<p>Доставка · {rub(snapshot.billing.delivery)}</p>}
        {kind==='invoice'&&snapshot.paid_before_issue!=null?<InvoiceAmounts total={total} paid={snapshot.paid_before_issue} />:
          <p>Итого <strong className="ml-2">{rub(total)}</strong></p>}
      </div>
      {kind==='act'&&snapshot.handoff&&<p>{snapshot.handoff.mode==='delivery'?'Доставка':'Самовывоз'} · {date(snapshot.handoff.handed_on)} · Получатель {snapshot.handoff.recipient}</p>}
      {kind==='act'&&<div className="grid gap-6 py-6 text-sm sm:grid-cols-2">
        <Signature heading="Исполнитель" party={seller} /><Signature heading="Заказчик" party={client} />
      </div>}
    </CardContent>
  </Card>
}

export function PartySummary({ heading,party }) {
  const details=[
    ['ИНН',party.inn],['КПП',party.kpp],['ОГРН / ОГРНИП',party.ogrn],['Юридический адрес',party.address],
    ['Почтовый адрес',party.mailing_address],['Адрес доставки',party.delivery_address],
    ['Банк',party.bank_name],['БИК',party.bik],['Р/с',party.bank_account],['К/с',party.correspondent_account],
    ['Телефон',party.phone],['Почта',party.email],
  ]
  return <section>
    <p className="mb-1 text-muted-foreground">{heading}</p><p className="mb-2 font-semibold">{party.legal_name || party.name}</p>
    <dl className="space-y-0.5">{details.filter(([,value])=>value).map(([label,value])=><div key={label} className="break-words">
      <dt className="inline text-muted-foreground">{label} </dt> <dd className="inline">{value}</dd>
    </div>)}</dl>
    {party.bank_details&&<p className="whitespace-pre-line break-words">{party.bank_details}</p>}
  </section>
}

function Signature({ heading,party }) {
  const signer=[party.signer_position,party.signer_name].filter(Boolean).join(' · ')
  return <div><p>{heading} __________________</p>
    {signer&&<p className="mt-1">{signer}</p>}
    {party.signer_authority&&<p className="text-muted-foreground">{party.signer_authority}</p>}
  </div>
}

export function useDocumentPanel(close,enabled=true) {
  const [wide,setWide]=useState(()=>enabled&&matchMedia('(min-width: 1440px)').matches)
  useEffect(()=>{
    if (!enabled) return
    const query=matchMedia('(min-width: 1440px)')
    const change=()=>{setWide(query.matches);if(query.matches)close(false)}
    change()
    query.addEventListener('change',change)
    return ()=>query.removeEventListener('change',change)
  },[close,enabled])
  return enabled&&wide
}

export function NewDocument({ csrf, params,invoiceOnly=false }) {
  const workOrder=!invoiceOnly&&params?.get('kind')==='work_order'
  const clinic=params?.get('clinic')??''
  const from=params?.get('from')
  const back=invoiceOnly?'#/documents/preparation':isClinicActivityPath(from)?from:'#/documents'
  const [id,setId]=useState(params?.get('order')??'')
  const search=useBillingSearch('document-orders',{clinic,target:params?.get('order')??'',...(workOrder&&{kind:'work_order'})})
  return <>
    <Heading title={invoiceOnly?'Новый счёт':workOrder?'Новый заказ-наряд':'Новый документ'} description="Выберите заказ и проверьте предпросмотр перед выпуском" back={back} />
    <div className="mb-4 max-w-3xl"><BillingSearch search={search} invoiceOnly={invoiceOnly} onEdit={()=>setId('')} /></div>
    <Result state={search.result}>{({rows})=>{
      const selected=rows.find(row=>row.id===id)
      const form=fields=><Card className="min-w-0 max-w-3xl shadow-none">
      <CardHeader><CardTitle>Заказ</CardTitle></CardHeader>
      <CardContent className="space-y-4">
        <Choice label="Заказ" options={rows.map(row=>[row.id,['№ '+row.number,row.clinic_reference,row.title,row.clinic].filter(Boolean).join(' · ')])}
          value={selected?id:''} onValueChange={setId} />
        {fields}
      </CardContent>
      </Card>
      if (!rows.length) return <Card className="shadow-none"><Empty icon={FileText}
        title={search.query?'По вашему запросу заказы не найдены':workOrder?'Нет принятых заказов':'Нет готовых заказов'}>
        <Button variant="outline" asChild><a href={invoiceOnly?'#/finance':clinic?clinicPath(clinic,'orders'):'#/orders'}>{invoiceOnly?'К финансам':'Перейти к заказам'}</a></Button>
      </Empty></Card>
      if (!selected) return form(null)
      if (workOrder) return form(<IssueWorkOrder key={id} orderId={id} csrf={csrf} from={back} />)
      return <IssueDocuments invoiceOnly={invoiceOnly} actOnly={selected.act_only} key={id} orderId={id} csrf={csrf} from={back} separateAct={selected.separate_act} prepared={!invoiceOnly&&params?.get('prepared')==='1'} wrapForm={form} />
    }}</Result>
  </>
}

export function IssueDocuments({ orderId, csrf, prepared=false,from,initialKind='invoice',handoffId,wrapForm,invoiceOnly=false,separateAct=false,actOnly=false }) {
  const [selectedKind,setKind]=useState(initialKind)
  const kind=actOnly?'act':selectedKind
  const [act,setAct]=useState(prepared&&!separateAct)
  const [detail,setDetail]=useState(prepared)
  const [due,setDue]=useState('')
  const [open,setOpen]=useState(false)
  const wide=useDocumentPanel(setOpen,Boolean(wrapForm))
  const secondary=[['act','Выпустить акт',act,setAct],['detail','Выпустить детализацию',detail,setDetail]].filter(([key])=>key!=='act'||!separateAct)
  const inputs=<form className="space-y-3" onSubmit={event=>{event.preventDefault();if(!wide)setOpen(true)}}>
      <div className="flex flex-wrap items-end gap-3">
        {actOnly?<p className="self-center text-sm">Наряд без оплаты. Можно выпустить акт на 0 ₽.</p>:
          !handoffId&&!invoiceOnly&&<Choice label="Тип документа" options={Object.entries(billingDocLabels).filter(([k])=>k!=='act'||!separateAct)} value={kind} onValueChange={setKind} />}
        {kind==='invoice'&&<Field type="date" label="Оплатить до" value={due} onChange={event=>setDue(event.target.value)} />}
        {!wide&&<Button type="submit" variant={handoffId?'outline':'default'}><Eye />{handoffId||actOnly?'Предпросмотр акта':'Предпросмотр'}</Button>}
      </div>
      {separateAct&&<p className="text-sm text-muted-foreground">Акты оформляются по фактическим выдачам в журнале.</p>}
      {kind==='invoice'&&!invoiceOnly&&<div className="flex flex-wrap gap-4">
        {secondary.map(([key,label,checked,select])=><Label key={key} className="gap-2">
          <Checkbox checked={checked} onCheckedChange={value=>select(value===true)} />{label}
        </Label>)}
      </div>}
    </form>
  const form=wrapForm?wrapForm(inputs):inputs
  const preview=<DocumentConfirmation key={kind+'-'+act+'-'+detail} inline={wide} orderId={orderId} csrf={csrf} kind={kind} from={from}
    extra={{handoff_id:handoffId,pay_due_on:kind==='invoice'?due:'',with_act:kind==='invoice'&&act,with_detail:kind==='invoice'&&detail}} />
  if (wide) return <div className="document-editor-layout">{form}{preview}</div>
  return <>{form}<Dialog open={open} onOpenChange={setOpen}>{open&&preview}</Dialog></>
}

function invoiceAmounts(total,paid) {
  return [['Сумма счёта',rub(total)],['Оплачено до выпуска',rub(paid)],['К оплате на дату выпуска',rub(Math.max(0,total-paid))]]
}

function InvoiceAmounts({total,paid}) {
  return invoiceAmounts(total,paid).map(([label,value])=><p key={label}>{label} <strong className="ml-2">{value}</strong></p>)
}

function DocumentConfirmation({ orderId, csrf, kind, extra,from,inline }) {
  const result=useQuery('document-preview',{id:orderId,kind,...(extra.with_act?{with_act:'1'}:{}),
    ...(extra.handoff_id?{handoff_id:extra.handoff_id}:{})})
  const mutation=useMutation(csrf)
  const types=[kind,...(extra.with_act?['act']:[]),...(extra.with_detail?['detail']:[])]
  const content=<Result state={result}>{data=>data.multiple_handoffs&&extra.with_act?
      <Problem>Для каждой выдачи нужен отдельный акт. Снимите отметку «Выпустить акт» и откройте нужную выдачу в журнале.</Problem>:<>
      <InvoiceBank check={data.bank_check} seller={data.snapshot.seller} csrf={csrf}
        refresh={()=>{mutation.setError('');result.refresh()}}/>
      <Tabs defaultValue={inline||data.snapshot.handoff&&kind==='act'?kind:'data'} className="min-w-0 overflow-x-auto">
        <TabsList aria-label="Предпросмотр документов"><TabsTrigger value="data">Данные</TabsTrigger>
          {types.map(type=><TabsTrigger key={type} value={type}>{docLabels[type]}</TabsTrigger>)}
        </TabsList>
        <TabsContent value="data" className="space-y-4 pt-3">
          <dl className="form-grid text-sm">
            {[['Заказ','№ '+data.snapshot.order_number+' · '+data.snapshot.title],
              ['Заказчик',data.snapshot.client.legal_name || data.snapshot.client.name],
              ['Исполнитель',data.snapshot.seller.legal_name || data.snapshot.seller.name],
              ...(kind==='invoice'&&data.snapshot.paid_before_issue!=null?invoiceAmounts(data.total,data.snapshot.paid_before_issue):
                [[kind==='invoice'?'К оплате':'Сумма документа',rub(data.total)]]),
              ...(extra.pay_due_on&&kind==='invoice'?[['Оплатить до',date(extra.pay_due_on)]]:[])]
              .map(([label,value])=><div key={label} className="rounded-lg border bg-background p-3">
                <dt className="text-xs text-muted-foreground">{label}</dt><dd className="mt-1 font-medium">{value}</dd>
              </div>)}
          </dl>
        </TabsContent>
        {types.map(type=>{
          const draft=type==='act'&&data.act?data.act:data
          return <TabsContent key={type} value={type} className={inline?'document-preview-scroll':undefined}>
            {type==='invoice'&&extra.pay_due_on&&<p className="mb-2 text-sm">Оплатить до {date(extra.pay_due_on)}</p>}
            <DocumentPaper snapshot={draft.snapshot} total={draft.total}
            title={docLabels[type]} kind={type} /></TabsContent>
        })}
      </Tabs>
      <Problem>{mutation.error}</Problem>
      <DialogFooter>
        {!inline&&<DialogClose asChild><Button type="button" variant="outline">Вернуться к форме</Button></DialogClose>}
        {mutation.error&&<Button type="button" variant="outline" onClick={()=>{mutation.setError('');result.refresh()}}>Обновить предпросмотр</Button>}
        <Button type="button" disabled={mutation.pending||!!data.bank_check} onClick={()=>mutation.send(
          'issue',{id:orderId,kind,finance_version:data.finance_version,preview_hash:data.preview_hash,act_hash:data.act?.preview_hash,...extra},response=>{
            window.location.hash='/documents/'+response.id+(from?'?from='+encodeURIComponent(from):'')
          },
        )}>{types.length>1?'Выпустить документы':'Выпустить документ'}</Button>
      </DialogFooter>
    </>}</Result>
  if (inline) return <aside aria-label="Предпросмотр" className="document-preview-panel">
    <Card className="min-w-0 gap-3 shadow-none">
      <CardHeader><CardTitle>Предпросмотр</CardTitle></CardHeader>
      <CardContent className="min-w-0 space-y-3">{content}</CardContent>
    </Card>
  </aside>
  return <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-[896px]">
    <DialogHeader><DialogTitle>Проверка перед выпуском</DialogTitle>
      <DialogDescription>Проверьте реквизиты, позиции и итоговую сумму.</DialogDescription></DialogHeader>
    {content}
  </DialogContent>
}
