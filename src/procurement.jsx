import { changeSupplySearch, supplyMatch, supplyRoute } from './supply-search'
import { RegisterTools } from './register-tools'
import { labDay } from './lab-time'
import { HeadingStatus } from './heading-status'
import { useEffect, useRef, useState } from 'react'
import { Ban, Check, CreditCard, FileText, Mail, PackageCheck, Send, Building2, ClipboardCopy, ClipboardList, Download, Plus, TriangleAlert, Undo2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery, useRegisterQuery } from './api'
import { PartyEditor } from './party-editor'
import { lotTag } from './labels'
import { blankLot, receiptLine, ReceiptLots, WaybillFields } from './stock-lot-fields'
import { Actions, HistorySummary, Choice, Empty, Field, Heading, Problem, Result, date, fields, rub } from './ui'

const stages={prepared:'Запрос готов',sent:'Запрос отправлен',invoiced:'Счёт получен',paid:'Оплачено',partial:'Недопоставка',
  received:'Приёмка завершена',canceled:'Отменён',short_closed:'Недопоставка закрыта'}
const purchaseTone=({status,mail_state})=>status==='canceled'?'cancel':
  status==='partial'||status==='prepared'&&mail_state==='failed'?'wait':
    ['paid','received','short_closed'].includes(status)?'done':'active'
const settlementMethods={refund:'Возврат денег',credit:'Зачёт поставщиком',no_compensation:'Без компенсации'}
const mailStates={queued:'В очереди',sending:'Передаётся почте',submitted:'Передан почте',failed:'Запрос не отправлен'}
const mailEvents={queued:'Поставлено в очередь',sending:'Передаётся почте',blocked:'Остановлено до отправки',
  submitted:'Почта приняла письмо',failed:'Почта отклонила письмо',confirmed:'Отправка подтверждена при сверке',
  not_sent:'При сверке подтверждено отсутствие отправки',manual:'Отправлено вручную',canceled:'Закупка отменена'}
const mailIssue=state=>state==='sending'?'Результат отправки неизвестен':mailStates[state]
const qtyFormatter=new Intl.NumberFormat('ru-RU',{maximumFractionDigits:3})
const qty=milli=>qtyFormatter.format(Number(milli)/1000)

const supplierFields=[['contact','Контакт'],['phone','Телефон'],['email','Почта для заказов'],['inn','ИНН']]
const supplierFilters=[
  {key:'auto',label:'Автоотправка',options:[['all','Все'],['yes','Разрешена'],['no','Выключена']]},
  {key:'mail',label:'Почта для заказов',options:[['all','Все'],['yes','Указана'],['no','Не указана']]},
]
const yesNo=value=>['yes','no'].includes(value)?value:'all'

export function SupplierRegister({params,result}) {
  const query=params.get('q')||''
  const matches=supplyMatch(query)
  const auto=yesNo(params.get('auto')), mail=yesNo(params.get('mail'))
  const change=q=>changeSupplySearch('#/suppliers',params,{q})
  const columns=supplierFields.filter(([key])=>result.data?.some(s=>s[key]))
  const rows=result.data?.filter(s=>(auto==='all'||(auto==='yes')===Boolean(s.auto_email))&&
    (mail==='all'||(mail==='yes')===Boolean(s.email?.trim()))&&
    matches(s.name,s.legal_name,s.inn,s.email,s.phone,s.contact))||[]
  return (
    <section className="panel supplier-panel">
      <RegisterTools label="Найти поставщика" placeholder="Название, ИНН, телефон или почта" query={query} onSearch={change}
        summary={query&&result.data&&<>
          <span role="status">Найдено {rows.length} из {result.data.length}</span>
          <Button size="sm" variant="link" onClick={()=>change('')}>Сбросить поиск</Button>
        </>}
        groups={supplierFilters} values={{auto,mail}} onApply={values=>changeSupplySearch('#/suppliers',params,values)}>
        <span data-supplier-columns="" className="empty:hidden"/>
        <Button asChild className="register-create"><a href={supplyRoute('#/suppliers/new',params)}><Plus />Добавить поставщика</a></Button>
      </RegisterTools>
      <Result state={result}>{all=>
        <div className="border-t">{rows.length?<Table className="supply-lines supplier-register" aria-label="Контрагенты лаборатории">
        <TableHeader><TableRow><TableHead>Поставщик</TableHead>
          {columns.map(([key,label])=><TableHead key={key}>{label}</TableHead>)}
          <TableHead>Автоотправка</TableHead></TableRow></TableHeader>
        <TableBody>{rows.map(supplier=><TableRow key={supplier.id}>
          <TableCell><a className="table-link" href={supplyRoute('#/suppliers/'+supplier.id,params)}>{supplier.name}</a></TableCell>
          {columns.map(([key,label])=><TableCell key={key} data-label={label}>{supplier[key]||'—'}</TableCell>)}
          <TableCell data-label="Автоотправка"><Badge variant="outline">{supplier.auto_email?'Разрешена':'Выключена'}</Badge></TableCell>
        </TableRow>)}</TableBody>
      </Table>:all.length?<Empty icon={Building2} title="Поставщики не найдены" message="Измените запрос или сбросьте фильтры."/>:
        <Empty icon={Building2} title="Поставщиков пока нет" message="Добавьте поставщика здесь или при создании закупки." />}</div>
      }</Result>
    </section>
  )
}

export function Supplier({ id,csrf,role='owner',params }) {
  const result=useQuery(id?'supplier':null,id?{id}:{})
  const mutation=useMutation(csrf)
  const auto=useMutation(csrf)
  return <>
    <Heading title={id?'Реквизиты поставщика':'Новый поставщик'} back={supplyRoute('#/suppliers',params)} />
    <Result state={result}>{source=><>
      <Card className="mb-4 shadow-none">
        <CardHeader><CardTitle>Поставщик</CardTitle></CardHeader>
        <CardContent><PartyEditor party={id?source:{}} supplier mutation={mutation} onSave={saved=>{
          if (id) result.refresh()
          else window.location.hash=supplyRoute('#/suppliers/'+saved.id,params)
        }}/></CardContent>
      </Card>
      {id&&role==='owner'&&<Card className="shadow-none">
        <CardHeader><CardTitle>Автоотправка закупок</CardTitle></CardHeader>
        <CardContent><form className="space-y-4" onSubmit={event=>{
          event.preventDefault()
          const values=fields(event.currentTarget)
          auto.send('supplier-auto',{id,auto_budget:values.auto_budget,auto_email:values.auto_email==='on'},result.refresh)
        }}>
          <Label className="gap-2"><Checkbox name="auto_email" defaultChecked={source.auto_email} />Разрешить автоматически отправлять закупочные листы</Label>
          <Field label="Дневной лимит автозакупок, ₽" name="auto_budget" inputMode="decimal" defaultValue={(source.auto_budget/100).toFixed(2)} required />
          <p className="text-sm text-muted-foreground">Для каждого материала укажите максимальное количество и назначьте этого поставщика основным.</p>
          <Problem>{auto.error}</Problem><Button type="submit" disabled={auto.pending}>Сохранить</Button>
        </form></CardContent>
      </Card>}
    </>}</Result>
  </>
}

export function MaterialVendors({ material,csrf,refresh,role='owner' }) {
  const result=useQuery('suppliers')
  const mutation=useMutation(csrf)
  const [selected,setSelected]=useState('')
  const linked=material.suppliers.find(row=>row.supplier_id===selected)
  const [editing,setEditing]=useState(!material.suppliers.length)
  return <div className="space-y-4 p-4">
    {!editing&&<Button variant="outline" onClick={()=>setEditing(true)}><Plus/>Настроить поставщиков</Button>}
      {material.suppliers.length>0&&<ul className="divide-y rounded-lg border">
        {material.suppliers.map(row=><li className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm" key={row.supplier_id}>
          <div><a className="table-link" href={'#/suppliers/'+row.supplier_id}>{row.name}</a>
            <p className="mt-1 text-xs text-muted-foreground">{row.supplier_sku} · {rub(row.unit_price)} / {material.unit}
              {row.pack_quantity&&' · упаковка '+qty(row.pack_quantity)+' '+material.unit}</p></div>
          {row.preferred&&<Badge variant="outline">Основной</Badge>}
        </li>)}
      </ul>}
      {editing&&<Result state={result}>{rows=>rows.length?<form key={selected} className="max-w-3xl space-y-4" onSubmit={event=>{
        event.preventDefault()
        const values=fields(event.currentTarget)
        mutation.send('supplier-material',{...values,material_id:material.id,preferred:values.preferred==='on'},refresh)
      }}>
        <Choice label="Поставщик" name="supplier_id" options={rows.map(row=>[row.id,row.name])} required value={selected} onValueChange={setSelected} />
        <div className="form-grid">
          <Field label="Артикул поставщика" name="supplier_sku" maxLength={64} required defaultValue={linked?.supplier_sku} />
          <Field label={'Цена за '+material.unit+', ₽'} name="unit_price" defaultValue={linked?(linked.unit_price/100).toFixed(2):''} inputMode="decimal" required />
          <Field label={'В упаковке, '+material.unit} name="pack_quantity" placeholder="Без округления"
            defaultValue={linked?.pack_quantity?String(linked.pack_quantity/1000):''} inputMode="decimal" />
          {role==='owner'&&<Field label={'Лимит одной автозакупки, '+material.unit} name="auto_limit"
            defaultValue={linked?String(linked.auto_limit/1000):'0'} inputMode="decimal" required />}
        </div>
        <p className="text-sm text-muted-foreground">При заданной фасовке пополняем до минимального остатка целыми упаковками. Без фасовки пополняем до целевого остатка.</p>
        <Label className="gap-2"><Checkbox defaultChecked={linked?.preferred??material.suppliers.length===0} name="preferred" />Основной поставщик материала</Label>
        <Problem>{mutation.error}</Problem>
        <div className="flex flex-wrap gap-2">
          {material.suppliers.length>0&&<Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>setEditing(false)}>Отмена</Button>}
          <Button type="submit" disabled={mutation.pending}>Сохранить привязку</Button>
        </div>
      </form>:<Button asChild variant="outline"><a href="#/suppliers/new"><Plus />Добавить поставщика</a></Button>}</Result>}
  </div>
}

const replyReason={missing_ref:'В ответе нет номера закупки',ambiguous:'В ответе несколько листов',
  missing_pdf:'Нет подходящего PDF',address:'Адрес не совпадает с поставщиком',
  pending:'Лист ещё не ждёт счёт или уже обработан',capacity:'У листа уже десять вложений'}

function ReviewReply({row,csrf,refresh,focus}) {
  const [open,show]=useState(focus)
  const [selected,select]=useState('')
  const [confirmed,confirm]=useState(false)
  const action=useMutation(csrf)
  const attach=row.candidates.length>0&&selected!=='dismiss'
  function resolve(event) {
    event.preventDefault()
    if (attach&&(!selected||!confirmed)) return
    action.send('purchase-reply-review',{id:row.id,decision:attach?'attach':'dismiss',
      ...(attach?{batch_id:selected,confirmed}:{note:fields(event.currentTarget).note})},saved=>{
      show(false)
      if (saved.batch_id) window.location.hash='/purchases/'+saved.batch_id
      else refresh()
    })
  }
  return <li className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
    <div className="min-w-0 flex-1 basis-56 [overflow-wrap:anywhere]">
      <p className="font-semibold">{replyReason[row.reason]}</p>
      <p>{row.sender}</p>
      <p className="text-muted-foreground">{date(row.received_at,true)}{row.original_name&&' · '+row.original_name}</p>
    </div>
    <Dialog open={open} onOpenChange={value=>{show(value);if (!value) {select('');confirm(false)}}}>
      <DialogTrigger asChild><Button type="button" size="sm" variant="outline">Разобрать</Button></DialogTrigger>
      <DialogContent className="max-h-[92dvh] grid-cols-1 overflow-y-auto [overflow-wrap:anywhere]">
        <DialogHeader><DialogTitle>Ответ поставщика</DialogTitle>
          <DialogDescription>{replyReason[row.reason]} · {date(row.received_at,true)}</DialogDescription>
        </DialogHeader>
        <div className="space-y-2 text-sm"><p>{row.sender}</p>
          {row.original_name?<><p>{row.original_name}</p>
            <Button asChild size="sm" variant="outline"><a href={'/api.php?action=supplier-invoice-inbox-pdf&review='+row.id}>
              <Download/>Скачать PDF для проверки</a></Button></>:<p>Проверьте исходное письмо в почтовом ящике лаборатории. При необходимости запросите счёт в PDF.</p>}
        </div>
        <form className="space-y-4" onSubmit={resolve}>
          {!!row.candidates.length&&<Choice className="grid-cols-1" label="Закупочный лист" value={selected}
            onValueChange={v=>{select(v);confirm(false)}} options={[...row.candidates.map(item=>[item.id,
              `№ ${item.number} · ${item.supplier} · ${rub(item.amount)}`]),
              ['dismiss','Закрыть без привязки']]} />}
          {attach?<><p className="text-sm text-muted-foreground">Здесь только листы с этим адресом поставщика, ожидающие счёт. PDF попадёт в выбранный лист на проверку. Зарегистрировать счёт и оплату можно отдельно.</p>
            <Label className="items-start leading-normal"><Checkbox className="mt-0.5" checked={confirmed} disabled={!selected} onCheckedChange={v=>confirm(v===true)}/>
              Сверил отправителя, состав и номер закупки</Label></>:<>
            {!row.candidates.length&&row.original_name&&<p className="text-sm">Подходящих листов сейчас нет. Проверьте отправку запроса и обновите список. Можно оставить ответ на разборе.</p>}
            <Field label="Как решён вопрос" name="note" maxLength={240} required />
            <p className="text-sm text-muted-foreground">После закрытия вложение из этой очереди удалится. Оригинал останется в почтовом ящике.</p>
          </>}
          <Problem>{action.error}</Problem>
          <DialogFooter>
            <DialogClose asChild><Button type="button" variant="outline">Оставить на разборе</Button></DialogClose>
            <Button type="submit" disabled={action.pending||attach&&(!selected||!confirmed)}>{attach?'Передать на проверку':'Закрыть вопрос'}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  </li>
}

export function usePurchaseRegister(role,params,enabled,active) {
  const [page,setPage]=useState(1)
  const [returnsPage,setReturnsPage]=useState(1)
  const review=params.get('review')
  const focus=/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(review||'')?review:''
  const overview=useRegisterQuery(enabled?'purchase-workspace':null,
    {view:'register',reply_page:page,review:focus,return_page:returnsPage},30000,null,!active)
  const receiving=role==='storekeeper'
  const batches=useBatchSearch(params,receiving,enabled,active)
  return {overview,focus,setPage,setReturnsPage,receiving,batches}
}

export function ProcurementOverview({register,csrf,params,renderReceipts}) {
  const {overview,focus,setPage,setReturnsPage,receiving,batches}=register
  return <Result state={overview}>{data=><div className="mb-4 space-y-4">
    {!receiving&&data.open_returns?.count>0&&<section className="panel" aria-label="Возвраты на сверке">
      <h2 className="px-5 py-3 font-[650]">Закупки с возвратами на сверке · {data.open_returns.count}</h2>
      <ul>{data.open_returns.rows.map(row=><li key={row.id} className="flex flex-wrap items-center justify-between gap-2 border-t px-5 py-3 text-sm">
        <div className="min-w-0 [overflow-wrap:anywhere]"><a className="table-link font-medium" href={'#/purchases/'+row.id}>
          Закупка № {row.number} · {row.supplier_name}</a>
          <p className="mt-1 text-muted-foreground">На сверке · {row.pending} · с {date(row.oldest)}</p></div>
        <Button size="sm" variant="outline" asChild><a href={'#/purchases/'+row.id}>К возвратам</a></Button>
      </li>)}</ul>
      {data.open_returns.count>10&&<div className="flex items-center justify-between border-t px-5 py-3 text-sm">
        <Button type="button" size="sm" variant="outline" disabled={data.open_returns.page===1} onClick={()=>setReturnsPage(data.open_returns.page-1)}>Назад</Button>
        {data.open_returns.page} из {Math.ceil(data.open_returns.count/10)}
        <Button type="button" size="sm" variant="outline" disabled={data.open_returns.page*10>=data.open_returns.count} onClick={()=>setReturnsPage(data.open_returns.page+1)}>Далее</Button>
      </div>}
    </section>}
    {!receiving&&data.replies?.count>0&&<section className="panel" aria-label="Ответы поставщиков">
      <h2 className="border-b px-5 py-3 font-[650]">Ответы на разборе · {data.replies.count}</h2>
      <ul className="divide-y">{data.replies.rows.map(row=><ReviewReply key={row.id} row={row}
        csrf={csrf} refresh={overview.refresh} focus={focus===row.id}/>)}</ul>
      {data.replies.count>10&&<div className="flex items-center justify-between border-t px-5 py-3 text-sm">
        <Button type="button" size="sm" variant="outline" disabled={data.replies.page===1} onClick={()=>setPage(data.replies.page-1)}>Назад</Button>
        {data.replies.page} из {Math.ceil(data.replies.count/10)}
        <Button type="button" size="sm" variant="outline" disabled={data.replies.page*10>=data.replies.count} onClick={()=>setPage(data.replies.page+1)}>Далее</Button>
      </div>}
    </section>}
    {data.mail_issues?.length>0&&<section className="panel" aria-label="Проблемы с отправкой поставщикам">
      <h2 className="px-5 py-3 font-[650]">Проблемы с отправкой поставщикам</h2>
      <Table>
        <TableHeader><TableRow><TableHead>Лист</TableHead><TableHead>Поставщик</TableHead>
          <TableHead>Состояние</TableHead><TableHead>Последняя попытка</TableHead></TableRow></TableHeader>
        <TableBody>{data.mail_issues.map(issue=><TableRow key={issue.id}>
          <TableCell><a className="table-link" href={'#/purchases/'+issue.id}>Закупка № {issue.number}</a></TableCell>
          <TableCell>{issue.supplier_name}</TableCell><TableCell>{mailIssue(issue.state)}
            {issue.last_error&&<small className="block max-w-80 text-muted-foreground whitespace-normal">{issue.last_error}</small>}
          </TableCell>
          <TableCell>{date(issue.handled_at,true)}</TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </section>}
    <BatchRegister data={data} receiving={receiving} params={params} search={batches}/>
    {!!data.incoming?.length&&renderReceipts(data.incoming,overview.refresh)}
  </div>}</Result>
}

function useBatchSearch(params,receiving,enabled,active) {
  const query=params.get('batch_q')||''
  const [term,setTerm]=useState(query.trim())
  useEffect(()=>{
    if (query.trim()===term) return
    const timer=setTimeout(()=>setTerm(query.trim()),200)
    return ()=>clearTimeout(timer)
  },[query,term])
  const statuses=Object.entries(stages).filter(([id])=>!receiving||['paid','partial','received','short_closed'].includes(id))
  const status=statuses.find(([id])=>id===params.get('batch_status'))?.[0]||'all'
  const invoice=receiving?'all':yesNo(params.get('batch_invoice'))
  const groups=[{key:'batch_status',label:'Этап закупки',options:[['all','Все'],...statuses]}]
  if (!receiving) groups.push({key:'batch_invoice',label:'Счёт из почты',options:[['all','Все'],['yes','На проверке'],['no','Нет на проверке']]})
  const filtered=!!term||status!=='all'||invoice!=='all'
  const request={view:'batches',...(term&&{batch_q:term}),...(status!=='all'&&{batch_status:status}),...(invoice!=='all'&&{batch_invoice:invoice})}
  const result=useRegisterQuery(enabled&&filtered?'purchase-workspace':null,request,30000,null,!active)
  return {result,filtered,query,invoice,status,groups}
}

function BatchRegister({data,receiving,params,search}) {
  const {result,filtered,query,invoice,status,groups}=search
  const change=values=>changeSupplySearch('#/purchases',params,values)
  return <section className="panel" aria-label="Закупочные листы" data-register="">
    <h2 className="px-5 pt-3 font-[650]">Закупочные листы</h2>
    <RegisterTools label="Найти закупку" placeholder="Номер закупки или поставщик" query={query} onSearch={batch_q=>change({batch_q})}
      values={{batch_status:status,batch_invoice:invoice}} groups={groups} onApply={change}>
      <span data-register-columns="" className="empty:hidden"/>
    </RegisterTools>
    <Result state={filtered?result:{data:data.batches}}>{rows=>rows.length?<><Table aria-label="Закупочные листы" className="register-table supply-lines min-w-[590px]">
        <TableHeader><TableRow><TableHead>Лист</TableHead><TableHead>Поставщик</TableHead>{!receiving&&<TableHead>Сумма</TableHead>}
          <TableHead>Этап</TableHead><TableHead>Дата</TableHead></TableRow></TableHeader>
        <TableBody>{rows.map(batch=><TableRow key={batch.id}>
          <TableCell><a className="table-link" href={supplyRoute('#/purchases/'+batch.id,params)}>Закупка № {batch.number}</a></TableCell>
          <TableCell data-label="Поставщик">{batch.supplier_name}</TableCell>{!receiving&&<TableCell data-label="Сумма" className="fin-value">{requestAmount(batch)}</TableCell>}
          <TableCell data-label="Этап"><PurchaseProgress batch={batch} small/>
            {batch.status==='prepared'&&batch.mail_state&&<span className="mt-1 block text-xs text-muted-foreground">
              {data.mail_issues?.some(row=>row.id===batch.id)?mailIssue(batch.mail_state):mailStates[batch.mail_state]}
            </span>}
            {batch.has_incoming_invoice&&<span className="mt-1 block text-xs text-muted-foreground">Счёт из почты · проверить</span>}
          </TableCell><TableCell data-label="Дата" className="text-sm text-muted-foreground">{date(batch.created_at)}</TableCell>
        </TableRow>)}</TableBody>
      </Table>
      {rows.length===100&&<p className="p-3 text-sm text-muted-foreground">Показаны последние 100 закупок. Уточните поиск или выберите фильтры.</p>}
    </>:<Empty icon={ClipboardList} title={filtered?'Закупки не найдены':receiving?'Листов к приёмке пока нет':'Закупочных листов пока нет'} />}</Result>
  </section>
}

function ReceiptForm({batch,mutation,role,refresh}) {
  const pending=batch.items.filter(row=>Number(row.quantity)>Number(row.received))
  const [lotsById,setLots]=useState({})
  const [reviewed,setReviewed]=useState(false)
  const [checked,setChecked]=useState(false)
  function invalidate() {
    setChecked(false)
    setReviewed(false)
    mutation.setError('')
  }
  const price=row=>Number(row.invoice_unit_cost??row.item.unit_price)
  const entries=pending.map(row=>[row,receiptLine(lotsById[row.id]??[blankLot(price(row))],row.quantity-row.received)])
  const invalid=entries.some(([,line])=>line.error||line.total==null)
  const short=entries.filter(([,line])=>line.total<line.expected)
  const diffs=entries.flatMap(([row,line])=>line.parts.flatMap((part,index)=>{
    const actual=Number(part.quantity.replace(',','.'))
    const raw=part.unit_cost.trim()
    if (!(actual>0)||!raw||!/^\d{1,8}([.,]\d{1,2})?$/.test(raw)) return []
    const cost=Math.round(Number(raw.replace(',','.'))*100)
    return cost===price(row)?[]:[{...row,cost,index,lot:part.lot.trim()||String(index+1)}]
  }))
  const review=batch.review_invoice||diffs.length>0
  function submit(event) {
    event.preventDefault()
    if (invalid||!checked||(review&&!reviewed)) return
    const {waybill_number,waybill_date,cost_review,note}=fields(event.currentTarget)
    const byId=prop=>Object.fromEntries(entries.map(([row,line])=>[row.id,line[prop]]))
    mutation.send('purchase-check',{id:batch.id,checked,quantities:byId('quantity'),lots:byId('details'),expected:byId('expected'),note,
      waybill_number,waybill_date,reviewed:review&&reviewed,cost_review},refresh)
  }
  return <form className="space-y-4" onSubmit={submit} onChange={event=>{
    if (event.target.name.startsWith('waybill_')) invalidate()
    if (event.target.name==='cost_review') setReviewed(false)
  }}>
    <WaybillFields onDateChange={invalidate} />
    <div className="form-grid items-start">{entries.map(([row,line])=><div key={row.id}
      className={'min-w-0 space-y-2 rounded-lg border p-3'+(entries.length===1||line.parts.length>1?' col-span-full':'')}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="font-medium [overflow-wrap:anywhere]">{row.item.name}</h3>
        {line.parts.length===1&&!line.parts[0].quantity&&<Button type="button" size="sm" variant="outline"
          disabled={mutation.pending} onClick={()=>{
            setLots({...lotsById,[row.id]:[{...line.parts[0],quantity:String(line.expected/1000).replace('.',',')}]})
            invalidate()
          }}>Ввести {qty(line.expected)} {row.item.unit}</Button>}
      </div>
      <p className="text-sm text-muted-foreground">Ожидается {qty(row.quantity-row.received)} {row.item.unit} ·
        {row.invoice_unit_cost==null?' По листу ':' По счёту '}{rub(price(row))} за {row.item.unit}</p>
      <ReceiptLots line={line} unit={row.item.unit} id={row.id} price={price(row)}
        onChange={parts=>{setLots({...lotsById,[row.id]:parts});invalidate()}} />
    </div>)}</div>
    {review&&<section className="space-y-3 rounded-lg border border-amber-300 p-4 text-sm" role="status">
      <h3 className="font-semibold">Расхождение стоимости</h3>
      {batch.review_invoice&&<p>Итог счёта отличается от закупочного листа. Цены позиций счёта не указаны.</p>}
      {diffs.map(row=><p key={row.id+'-'+row.index} className="break-words">{row.item.name} · Партия {row.lot} · {row.invoice_unit_cost==null?'по листу':'по счёту'} {rub(price(row))}
        {' · по факту '}{rub(row.cost)} · Разница {rub(row.cost-price(row))} за {row.item.unit}</p>)}
      {role==='owner'?<>
        <Field label="Основание принятой цены" name="cost_review" maxLength={500} required />
        <Label className="gap-2"><Checkbox checked={reviewed} onCheckedChange={v=>setReviewed(v===true)} />
          Сверил документы и подтверждаю фактические цены</Label>
      </>:<p>Передайте накладную владельцу для сверки. До подтверждения цены приход не проведён.</p>}
    </section>}
    <Field label="Комментарий к приёмке" name="note" maxLength={500}/>
    {!invalid&&short.length>0&&<div role="status" className="space-y-1 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
      <p className="flex items-center gap-2 font-semibold"><TriangleAlert aria-hidden className="size-4 shrink-0"/>Поступило не всё</p>
      {short.map(([row,line])=><p key={row.id} className="[overflow-wrap:anywhere]">{row.item.name} · не хватает {qty(line.expected-line.total)} {row.item.unit}</p>)}
      <p>На склад попадёт только полученное количество. Закупка останется открытой.</p>
    </div>}
    <Label className="gap-2"><Checkbox checked={checked} onCheckedChange={v=>setChecked(v===true)} name="checked" required />Фактические количества проверены</Label>
    <Problem>{mutation.error}</Problem>
    <Button type="submit" disabled={mutation.pending||invalid||!checked||(review&&!reviewed)}>Подтвердить приёмку</Button>
  </form>
}

function PurchaseMailHistory({batch}) {
  if (!batch.mail_history?.length) return null
  return <details className="panel p-4 text-sm">
    <HistorySummary count={batch.mail_history.length}>История отправки</HistorySummary>
    <ol className="mt-2 max-h-80 divide-y overflow-y-auto">{batch.mail_history.map((event,i)=>
      <li className="space-y-1 py-2" key={i}>
        <p className="font-medium">{mailEvents[event.kind]}</p>
        {event.reason&&<p>{event.reason}</p>}
        <p className="text-muted-foreground">{date(event.created_at,true)} · {event.actor||'Dental'}
          {event.attempt>0&&' · попытка '+event.attempt}</p>
      </li>)}
    </ol>
  </details>
}

function CancelPrepared({batch,csrf,refresh}) {
  const [open,show]=useState(false)
  const cancel=useMutation(csrf)
  return <Dialog open={open} onOpenChange={show}>
    <DialogTrigger asChild><Button type="button" variant="outline"><Ban/>Отменить закупку</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader><DialogTitle>Отменить закупку № {batch.number}?</DialogTitle>
        <DialogDescription>Письмо из очереди не уйдёт поставщику. Если материалы всё ещё нужны, добавьте их в новую закупку со склада.</DialogDescription>
      </DialogHeader>
      {batch.automatic&&<p className="text-sm">Автоотправка у поставщика останется включённой.</p>}
      <Problem>{cancel.error}</Problem>
      <DialogFooter>
        <DialogClose asChild><Button variant="outline" type="button">Оставить закупку</Button></DialogClose>
        <Button type="button" variant="destructive" disabled={cancel.pending} onClick={()=>cancel.send('purchase-cancel',
          {id:batch.id,return_to_drafts:true,mail_attempt:batch.mail_attempt,mail_state:batch.mail_state},
          ()=>{show(false);refresh()})}><Ban/>Отменить закупку</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
}

function requestAmount(batch) {
  if (batch.invoice_amount!=null) return rub(batch.invoice_amount)
  return batch.price_pending||batch.items?.some(row=>row.item.price_pending)?'По счёту':rub(batch.amount)
}

function PurchaseProgress({batch,small=false}) {
  const {status}=batch
  const exception=['partial','short_closed','canceled'].includes(status)
  const steps=[['prepared','Запрос',ClipboardList],['sent','Отправка',Send],['invoiced','Счёт',FileText],
    ['paid','Оплата',CreditCard],['received',exception?stages[status]:'Приёмка',PackageCheck]]
  const current=exception?4:steps.findIndex(([key])=>key===status)
  if (status==='canceled') return small ? <Badge variant="destructive">{stages[status]}</Badge> : null
  const state=purchaseTone(batch)
  if (small) return <div className="min-w-24">
    <span className="text-sm">{stages[status]}</span>
    <div className="mt-1 flex max-w-36 gap-0.5" aria-hidden="true">
      {steps.map(([key],i)=><span key={key} className={'h-1 grow rounded-sm '+(i>current?'bg-slate-200':
        i<current||state==='done'?'bg-emerald-600':state==='wait'?'bg-amber-500':'bg-primary')}/>)}
    </div>
  </div>
  return <div className="order-flow no-print">
    <ol aria-label="Этапы закупки">
      {steps.map(([key,label,Icon],i)=>{
        const Symbol=i<current||state==='done'?Check:Icon
        return <li key={key} title={label} aria-current={current===i?'step':undefined}
          data-state={current===i?state:i<current?'past':'future'}>
          <Symbol aria-hidden="true"/><span className="flow-label">{label}</span>
        </li>
      })}
    </ol>
    <p className="flow-caption">{stages[status]} · {current+1} из {steps.length}</p>
  </div>
}

function SupplierRequests({batch,mutation,refresh,params}) {
  const requests=batch.requests
  if (!(requests?.length>1)) return null
  const ready=requests.every(r=>r.status==='prepared'&&!r.mail_state&&r.recipient)
  const attempts=Object.fromEntries(requests.map(r=>[r.id,r.mail_attempt]))
  return <section className="panel mb-4 p-4" aria-label="Запросы из корзины">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h2 className="font-semibold">Запросы из корзины · {requests.length}</h2>
      {batch.mail_ready&&ready&&<Button disabled={mutation.pending} onClick={()=>
        mutation.send('purchase-mail-queue',{id:batch.id,attempts},refresh)}><Send/>Отправить всем · {requests.length}</Button>}
    </div>
    <div className="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-[repeat(auto-fit,minmax(280px,1fr))]">
      {requests.map(r=><a href={supplyRoute('#/purchases/'+r.id,params)} key={r.id} aria-current={r.id===batch.id?'page':undefined}
        className="rounded-lg border px-3 py-2 text-sm [overflow-wrap:anywhere] hover:border-primary aria-[current=page]:border-primary aria-[current=page]:bg-blue-50">
        <strong>№ {r.number} · {r.supplier_name}</strong>
        <span className="block text-muted-foreground">{r.recipient||'Почта не указана'}</span>
        <span>{r.status==='prepared'&&r.mail_state?mailStates[r.mail_state]:stages[r.status]}</span>
      </a>)}
    </div>
    </section>
}

function writeEmail(batch) {
  return 'mailto:'+encodeURIComponent(batch.recipient).replace('%40','@')+'?subject='+encodeURIComponent(batch.subject)+'&body='+encodeURIComponent(batch.message)
}

export function PurchaseBatch({ id,csrf,role='owner',params }) {
  const receipt=useRef(null)
  const canReceive=batch=>['owner','storekeeper'].includes(role)&&['paid','partial'].includes(batch.status)
  function goToReceipt() {
    const form=receipt.current
    if (!form) return
    form.scrollIntoView({block:'start'})
    form.focus({preventScroll:true})
  }
  const result=useQuery('purchase-batch',{id})
  const pendingMail=result.data?.status==='prepared'&&!result.data.mail_reconcile_ready&&['queued','sending'].includes(result.data.mail_state)
  // Check only while a newly queued message is in flight. Never resubmit it.
  const checks=useRef(0)
  useEffect(()=>{
    if (!pendingMail||checks.current>=6) return
    const handle=setTimeout(()=>{checks.current++;result.refresh()},5000)
    return ()=>clearTimeout(handle)
  },[pendingMail,result.data])
  const mutation=useMutation(csrf)
  const [copied,setCopied]=useState('')
  const [reading,setReading]=useState(false)
  const [inboxId,setInboxId]=useState('upload')
  const [returnLine,setReturnLine]=useState(null)
  const receiving=role==='storekeeper'
  const canReturn=role!=='purchaser'&&result.data?.items?.some(row=>row.return_lots?.length>0)
  function submit(action,event,extra={}) {
    event.preventDefault()
    mutation.send(action,{id,...fields(event.currentTarget),...extra},result.refresh)
  }
  async function submitInvoice(action,event) {
    event.preventDefault()
    if (reading||mutation.pending) return
    const { invoice_pdf:file,...data }=fields(event.currentTarget)
    if (action==='supplier-invoice') {
      data.invoice_prices={}
      for (const row of result.data.items) {
        const key='price-'+row.id
        data.invoice_prices[row.id]=data[key]
        delete data[key]
      }
    }
    if (!file?.name) {
      await mutation.send(action,{id,...data},result.refresh)
      return
    }
    if (file.size>4*1024*1024) {
      mutation.setError('Максимальный размер PDF — 4 МБ.')
      return
    }
    setReading(true)
    try {
      const base64=await new Promise((resolve,reject)=>{
        const reader=new FileReader()
        reader.onload=()=>resolve(reader.result.split(',')[1])
        reader.onerror=reject
        reader.readAsDataURL(file)
      })
      await mutation.send(action,{id,...data,attachment:{name:file.name,base64}},result.refresh)
    } catch {
      mutation.setError('Не удалось прочитать PDF. Выберите файл ещё раз.')
    } finally {
      setReading(false)
    }
  }
  async function copy(letter,key) {
    try { await navigator.clipboard.writeText(letter.subject+'\n\n'+letter.body);setCopied(key) }
    catch { mutation.setError('Не удалось скопировать. Выделите текст письма вручную.') }
  }
  return <Result state={result}>{batch=><>
    <Heading title={'Закупка № '+batch.number} description={batch.supplier_name} back={supplyRoute('#/purchases',params)}
      besideTitle={<HeadingStatus tone={purchaseTone(batch)}>{stages[batch.status]}</HeadingStatus>}>
      {!receiving&&<Button variant="outline" asChild><a href={'/api.php?action=purchase-pdf&id='+encodeURIComponent(id)}><Download />PDF</a></Button>}
      {canReceive(batch)&&<Button type="button" onClick={goToReceipt}><ClipboardList/>Перейти к приёмке</Button>}
    </Heading>
    <SupplierRequests params={params} batch={batch} mutation={mutation} refresh={result.refresh}/>
    <PurchaseProgress batch={batch}/>
    <div className="space-y-4">
      <section className="panel"><div className="flex items-center justify-between gap-2 px-5 py-3">
        <h2 className="font-[650]">Позиции поставки</h2>{!receiving&&<strong>{requestAmount(batch)}</strong>}</div>
        <Table className="supply-lines min-w-[630px]" aria-label="Позиции закупочного листа">
          <TableHeader><TableRow><TableHead>Материал</TableHead><TableHead>Артикул поставщика</TableHead>
            <TableHead>Заказано</TableHead><TableHead>Принято</TableHead>
            <TableHead>{batch.status==='short_closed'?'Недопоставка':'Осталось'}</TableHead><TableHead>Цена за ед.</TableHead>
            {canReturn&&<TableHead className="text-right">Действия</TableHead>}</TableRow></TableHeader>
          <TableBody>{batch.items.map(row=><TableRow key={row.id}>
            <TableCell><a className="table-link" href={'#/stock/'+row.material_id}>{row.item.name}</a></TableCell>
            <TableCell data-label="Артикул поставщика">{row.item.supplier_sku}</TableCell><TableCell data-label="Заказано">{qty(row.quantity)} {row.item.unit}
              {row.item.pack_quantity&&<small className="block text-muted-foreground">{row.quantity/row.item.pack_quantity} уп. по {qty(row.item.pack_quantity)} {row.item.unit}</small>}
            </TableCell>
            <TableCell data-label="Принято">{qty(row.received)} {row.item.unit}
              {row.returned>0&&<><small className="block text-muted-foreground">Вернули {qty(row.returned)} {row.item.unit}</small>
                <small className="block">За вычетом возвратов {qty(row.received-row.returned)} {row.item.unit}</small></>}
            </TableCell><TableCell data-label={batch.status==='short_closed'?'Недопоставка':'Осталось'} className="font-semibold">{qty(row.quantity-row.received)} {row.item.unit}</TableCell>
            <TableCell data-label="Цена за ед.">{row.item.price_pending?'По счёту':rub(row.item.unit_price)}
              {row.invoice_unit_cost!=null&&<span className="block text-xs text-muted-foreground">По счёту {rub(row.invoice_unit_cost)}</span>}
            </TableCell>
            {canReturn&&<TableCell className="text-right">{row.return_lots?.length>0&&<Actions label={'Действия · '+row.item.name}
              items={[{text:'Оформить возврат',icon:Undo2,onSelect:()=>setReturnLine(row)}]}/>}</TableCell>}
          </TableRow>)}</TableBody>
        </Table>
      </section>
      {returnLine&&<PurchaseReturnDialog material={{...returnLine.item,id:returnLine.material_id}} lots={returnLine.return_lots}
        csrf={csrf} refresh={result.refresh} close={()=>setReturnLine(null)} supplier={batch.supplier_name} number={batch.number}/>}
      {batch.returns?.length>0&&<section className="panel" aria-label="Возвраты поставщику">
        <h2 className="px-5 py-3 font-[650]">Возвраты поставщику</h2>
        {batch.returns.map(row=><article key={row.id} className="space-y-2 border-t px-5 py-4 text-sm [overflow-wrap:anywhere]">
          <div className="flex flex-wrap items-center gap-2">
            <strong>{row.name} · {qty(row.quantity)} {row.unit}</strong>
            <Badge variant="outline">{{pending:'На сверке',settled:'Согласован',reversed:'Исправлен'}[row.status]}</Badge>
          </div>
          <p>{row.return_number?'Возвратная накладная № '+row.return_number:'Возврат № '+row.id} · {date(row.created_at,true)} · {row.author}</p>
          <p className="text-muted-foreground">Партия {row.label} · {lotTag(row.lot_id)}
            {row.waybill_number&&<> · Приход № {row.waybill_number} от {date(row.waybill_date)}</>}
            {row.cost!=null&&<> · По учёту {rub(row.cost)}</>}</p>
          <p>{row.reason}</p>
          {row.status==='reversed'&&<p className="text-muted-foreground">Обратное движение · {date(row.reversed_at,true)} · {row.reversed_by} · {row.reversal_reason}</p>}
          {row.settlement&&<div className="space-y-1">
            <p className="font-medium">{settlementMethods[row.settlement.method]}{row.settlement.amount>0?' · '+rub(row.settlement.amount):''}</p>
            <p>{date(row.settlement.settled_on)} · {row.settlement.reference} · {row.settlement.settled_by}</p>
            {row.settlement.note&&<p className="text-muted-foreground">{row.settlement.note}</p>}
          </div>}
          {row.letter&&<details className="space-y-2">
            <summary className="cursor-pointer font-medium text-primary">Письмо поставщику</summary>
            <pre className="whitespace-pre-wrap rounded-lg border bg-background p-3 font-sans">{row.letter.subject}{'\n\n'}{row.letter.body}</pre>
            <Button size="sm" variant="outline" type="button" onClick={()=>copy(row.letter,'return-'+row.id)}><ClipboardCopy />
              {copied==='return-'+row.id?'Скопировано':'Скопировать письмо'}</Button>
          </details>}
          {role==='owner'&&row.status==='pending'&&<SupplierSettlement batch={batch} csrf={csrf} refresh={result.refresh} returned={row}/>}
        </article>)}
      </section>}
      {batch.waiting_orders.length>0&&<Card className="shadow-none"><CardHeader><CardTitle>Заказы, ожидающие материалы</CardTitle></CardHeader>
        <CardContent><ul className="space-y-2 text-sm">{batch.waiting_orders.map(row=><li key={row.number+'-'+row.material_id}>
          {row.id?<a className="table-link" href={'#/orders/'+row.id+'?tab=stock'}>Заказ № {row.number} · {row.title}</a>:
            <span>Заказ № {row.number}</span>}
          <span className="text-muted-foreground"> · {row.name}, не хватает {qty(row.missing)} {row.unit}</span>
        </li>)}</ul></CardContent></Card>}
      {['sent','invoiced','paid','partial'].includes(batch.status)&&<details>
        <summary>Срок поставки · {batch.expected_on?date(batch.expected_on):'не подтверждён'}</summary>
        <div className="space-y-3 border bg-white p-4">
          <p className="text-sm">{batch.expected_on?'Поставщик подтвердил поставку к '+date(batch.expected_on):'Поставщик пока не подтвердил срок.'}</p>
          {!receiving&&<form key={batch.arrival_revision} className="flex flex-wrap items-end gap-3"
            onSubmit={event=>submit('purchase-arrival',event,{revision:Number(batch.arrival_revision)})}>
            <Field label="Ожидаемая дата" type="date" name="expected_on" defaultValue={batch.expected_on||''} required={!batch.expected_on} />
            <div className="min-w-0 grow"><Field label="Основание" name="note" maxLength={240} placeholder="Ответ поставщика" required /></div>
            <Button disabled={mutation.pending} variant="outline">Сохранить срок</Button>
          </form>}
          {!receiving&&batch.expected_on&&<p className="text-xs text-muted-foreground">Чтобы снять подтверждение, очистите дату, укажите причину и сохраните срок.</p>}
          {batch.arrival_history?.length>0&&<details className="text-sm"><HistorySummary>История сроков</HistorySummary>
            <ul className="mt-2 space-y-2">{batch.arrival_history.map(row=><li key={row.revision}>
              {row.expected_on?date(row.expected_on):'Подтверждение снято'} · {row.note}
              <span className="block text-xs text-muted-foreground">{row.author} · {date(row.created_at,true)}</span>
            </li>)}</ul>
          </details>}
        </div>
      </details>}
      {(role==='purchaser'||!['paid','partial'].includes(batch.status))&&<Problem>{mutation.error}</Problem>}
      {batch.status==='prepared'&&<Card className="min-w-0 shadow-none" aria-label="Запрос счёта">
        <CardHeader><CardTitle>Запрос счёта</CardTitle></CardHeader>
        <CardContent className="space-y-3">
          {batch.mail_from&&<p className="text-sm break-all">Отправитель · {batch.mail_from}</p>}
          {!batch.mail_ready&&role==='owner'&&<a href="#/settings" className="table-link">Подключить почту лаборатории</a>}
          <p className="text-sm break-all">Поставщику · {batch.recipient||'Почта в карточке не указана'}</p>
          <pre className="whitespace-pre-wrap rounded-lg border bg-background p-3 font-sans text-sm [overflow-wrap:anywhere]">{batch.subject}{'\n\n'}{batch.message}</pre>
          {batch.mail_state&&<p className="text-sm text-muted-foreground">
            {batch.mail_reconcile_ready?mailIssue(batch.mail_state):mailStates[batch.mail_state]}
            {batch.mail_attempt>0&&' · попытка '+batch.mail_attempt}
            {batch.mail_handled_at&&' · '+date(batch.mail_handled_at,true)}
          </p>}
          <Problem>{batch.mail_problem||batch.mail_error}</Problem>
          {batch.mail_state==='sending'&&<p className="text-sm">Проверьте папку «Отправленные» и уточните у поставщика, получил ли он запрос. Повтор заблокирован до сверки.
            {!batch.mail_reconcile_ready&&' Сверка откроется через 15 минут после начала отправки.'}</p>}
          {(batch.mail_state||batch.mail_problem)&&<Button variant="outline" onClick={result.refresh}>Обновить статус</Button>}
          {(!batch.mail_ready||!batch.recipient)&&<p className="text-sm text-muted-foreground">
            {!batch.recipient?'Укажите адрес получателя в своей почте.':'Почта Dental не подключена.'} Отправьте письмо в своей почте, затем отметьте отправку здесь.
          </p>}
          <div className="flex flex-wrap gap-2">
            {!['queued','sending'].includes(batch.mail_state)&&!batch.mail_problem&&<>
              {batch.mail_ready&&batch.recipient?<Button disabled={mutation.pending}
                onClick={()=>{checks.current=0;mutation.send('purchase-mail-queue',{id,mail_attempt:batch.mail_attempt},result.refresh)}}>
                <Send/>{batch.mail_state==='failed'?'Повторить отправку':'Отправить'}</Button>:
                <Button asChild><a href={writeEmail(batch)}><Mail/>Открыть в почте</a></Button>}
              <Button type="button" variant="outline" onClick={()=>copy({subject:batch.subject,body:batch.message},'purchase')}><ClipboardCopy />
                {copied==='purchase'?'Скопировано':'Скопировать письмо'}</Button>
              <Button variant="outline" disabled={mutation.pending}
                onClick={()=>mutation.send('purchase-sent',{id,mail_attempt:batch.mail_attempt},result.refresh)}>Отметить отправку</Button>
            </>}
            {batch.mail_state!=='sending'&&<CancelPrepared batch={batch} csrf={csrf} refresh={result.refresh}/>}
          </div>
          {batch.mail_reconcile_ready&&<form className="flex flex-wrap items-end gap-2" onSubmit={event=>{
            const value=fields(event.currentTarget).result
            submit('purchase-mail-reconcile',event,{sent:value==='sent',mail_attempt:batch.mail_attempt})
          }}>
            <Choice label="Результат сверки с почтой" name="result" required options={[[ 'sent','Письмо отправлено' ],[ 'failed','Письмо точно не отправлено' ]]} />
            <Button type="submit" variant="outline" disabled={mutation.pending}>Сохранить результат</Button>
          </form>}
        </CardContent>
      </Card>}
      {!receiving&&<PurchaseMailHistory batch={batch}/>}
      {batch.invoice_number&&<Card className="gap-3 py-4 shadow-none">
        <CardHeader><CardTitle className="flex items-center gap-2"><FileText className="size-4 text-primary"/>Входящий счёт и оплата</CardTitle></CardHeader>
        <CardContent className="grid gap-4 text-sm lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
          <dl className="grid min-w-0 grid-cols-2 gap-3 [overflow-wrap:anywhere]">
            <div className="min-w-0 rounded-lg bg-muted/45 p-3">
              <dt className="text-xs text-muted-foreground">Счёт № {batch.invoice_number} · {date(batch.invoice_date)}</dt>
              <dd className="mt-1 text-lg font-semibold">{rub(batch.invoice_amount)}</dd>
              {Number(batch.invoice_extra)>0&&<dd className="mt-1 text-xs text-muted-foreground">Доп. расходы {rub(batch.invoice_extra)}</dd>}
            </div>
            <div className="min-w-0 rounded-lg bg-muted/45 p-3">
              <dt className="flex items-center gap-1.5 text-xs text-muted-foreground"><CreditCard className="size-3.5 shrink-0"/>Оплата</dt>
              <dd className="mt-1 font-semibold">{batch.paid_on?date(batch.paid_on):'Ожидает оплаты'}</dd>
              {batch.paid_on&&batch.payment_reference&&<dd className="mt-1 text-xs text-muted-foreground">{batch.payment_reference}</dd>}
            </div>
            {batch.invoice_source&&<div className="col-span-full flex flex-wrap gap-x-2 gap-y-1">
              <dt className="text-muted-foreground">Источник</dt><dd className="min-w-0">{batch.invoice_source}</dd>
            </div>}
          </dl>
          {batch.invoice_file?<div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" asChild><a href={'/api.php?action=supplier-invoice-pdf&id='+encodeURIComponent(id)}>
              <Download />Скачать оригинал PDF</a></Button>
            <span className="min-w-0 break-all text-muted-foreground">{batch.invoice_file.original_name}</span>
          </div>:<form className="flex min-w-0 flex-wrap items-end gap-2" onSubmit={event=>submitInvoice('supplier-invoice-attachment',event)}>
            <Field className="min-w-0 flex-1 basis-44" label="Оригинал счёта, PDF до 4 МБ" name="invoice_pdf" type="file" accept=".pdf,application/pdf" required />
            <Button type="submit" variant="outline" disabled={reading||mutation.pending}>Приложить PDF</Button>
          </form>}
        </CardContent></Card>}
      {batch.status==='sent'&&<Card className="shadow-none"><CardHeader><CardTitle>Зарегистрировать входящий счёт</CardTitle></CardHeader>
        <CardContent><form className="space-y-4" onSubmit={event=>submitInvoice('supplier-invoice',event)}>
          {batch.invoice_inbox?.length>0&&<div className="space-y-2">
            <Choice label="Оригинал счёта" value={inboxId} onValueChange={setInboxId}
              options={[[ 'upload','Загрузить вручную' ],...batch.invoice_inbox.map(file=>
                [file.id,file.original_name+' · '+date(file.received_at,true)])]} />
            {inboxId!=='upload'&&<><input type="hidden" name="inbox_id" value={inboxId} />
              <Button variant="outline" asChild><a href={'/api.php?action=supplier-invoice-inbox-pdf&id='+encodeURIComponent(inboxId)}>
                <Download />Скачать PDF из письма</a></Button>
              <p className="text-sm text-muted-foreground">
                Сверьте отправителя {batch.invoice_inbox.find(file=>file.id===inboxId)?.sender} и реквизиты в PDF.
              </p></>}
          </div>}
          <div className="form-grid">
            <Field label="Номер входящего счёта" name="invoice_number" required maxLength={80} />
            <Field label="Дата счёта" name="invoice_date" type="date" required />
            <Field key={inboxId} label="Сумма счёта, ₽" name="invoice_amount" required inputMode="decimal"
              defaultValue={inboxId==='upload'&&!batch.items.some(r=>r.item.price_pending)?(batch.amount/100).toFixed(2):''} />
            {inboxId==='upload'&&<Field label="Источник счёта" name="invoice_source"
              placeholder="Например, письмо поставщика от 12.12" maxLength={240} />}
          </div>
          <div className="space-y-3 rounded-lg border p-3">
            <h3 className="font-medium">Цены по входящему счёту</h3>
            <p className="text-sm text-muted-foreground">Сверьте цены из закупочного листа со счётом. Доставка и другие расходы входят в итог счёта отдельно от стоимости партий.</p>
            <div className="form-grid">{batch.items.map(row=><Field key={row.id}
              label={row.item.name+' · '+qty(row.quantity)+' '+row.item.unit+' · цена за '+row.item.unit+', ₽'}
              name={'price-'+row.id} required inputMode="decimal" defaultValue={row.item.price_pending?'':(row.item.unit_price/100).toFixed(2)} />)}
              <Field label="Дополнительные расходы, ₽" name="invoice_extra" required inputMode="decimal" defaultValue="0" />
            </div>
          </div>
          {inboxId==='upload'&&<Field label="Оригинал счёта, PDF до 4 МБ" name="invoice_pdf" type="file" accept=".pdf,application/pdf" />}
          <Button type="submit" disabled={reading||mutation.pending}>Сохранить входящий счёт</Button>
        </form></CardContent></Card>}
      {role==='owner'&&batch.status==='invoiced'&&<Card className="shadow-none"><CardHeader><CardTitle>Зарегистрировать оплату</CardTitle></CardHeader>
        <CardContent><form className="space-y-4" onSubmit={event=>submit('purchase-paid',event)}>
          <div className="form-grid"><Field label="Дата оплаты" name="paid_on" type="date" defaultValue={labDay()} required />
            <Field label="Платёжное поручение" name="payment_reference" required maxLength={100} /></div>
          <Button type="submit" disabled={mutation.pending}><CreditCard/>Отметить оплату</Button>
        </form></CardContent></Card>}
      {canReceive(batch)&&<Card ref={receipt} role="region" tabIndex={-1} aria-label="Проверка поставки" className="scroll-mt-14 shadow-none focus-visible:outline-primary">
        <CardHeader><CardTitle>Проверка поставки</CardTitle></CardHeader>
        <CardContent><ReceiptForm key={batch.id+'-'+batch.receipts.length} batch={batch} role={role} mutation={mutation} refresh={result.refresh} /></CardContent>
      </Card>}
      {batch.discrepancy&&<Card className="shadow-none">
        <CardHeader><CardTitle>Письмо о недопоставке</CardTitle></CardHeader>
        <CardContent className="space-y-3">
          <pre className="whitespace-pre-wrap rounded-lg border bg-background p-3 font-sans text-sm">{batch.discrepancy.subject}{'\n\n'}{batch.discrepancy.body}</pre>
          <Button variant="outline" type="button" onClick={()=>copy(batch.discrepancy,'discrepancy')}><ClipboardCopy />
            {copied==='discrepancy'?'Скопировано':'Скопировать письмо'}</Button>
        </CardContent>
      </Card>}
      {role==='owner'&&batch.status==='partial'&&<SupplierSettlement batch={batch} csrf={csrf} refresh={result.refresh} />}
      {(batch.settlement||batch.receipts.length>0)&&<div className={'grid min-w-0 items-start gap-4 '+(batch.settlement&&batch.receipts.length?'lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]':'')}>
      {batch.settlement&&<Card className="min-w-0 gap-3 py-4 shadow-none">
        <CardHeader><CardTitle className="flex items-center gap-2"><Check className="size-4 text-emerald-700"/>Итог сверки</CardTitle></CardHeader>
        <CardContent className="space-y-2 text-sm [overflow-wrap:anywhere]">
          <div className="flex flex-wrap items-baseline justify-between gap-1.5 rounded-lg border border-emerald-100 bg-[#f1f8f5] p-3">
            <div><p className="font-semibold">{settlementMethods[batch.settlement.method]}</p>
              <p className="text-xs text-muted-foreground">{date(batch.settlement.settled_on)}</p></div>
            {Number(batch.settlement.amount)>0&&<strong className="text-lg text-emerald-900">{rub(batch.settlement.amount)}</strong>}
          </div>
          {batch.settlement.reference&&<p>{batch.settlement.reference}</p>}
          {batch.settlement.note&&<p className="whitespace-pre-wrap text-muted-foreground">{batch.settlement.note}</p>}
          <p className="border-t pt-2 text-xs text-muted-foreground">{batch.settlement.author} · {date(batch.settlement.created_at,true)}</p>
        </CardContent>
      </Card>}
      {batch.receipts.length>0&&<Card className="min-w-0 gap-3 py-4 shadow-none">
        <CardHeader><CardTitle className="flex items-center gap-2"><PackageCheck className="size-4 text-primary"/>История приёмки</CardTitle></CardHeader>
        <CardContent className="space-y-3">{batch.receipts.map(receipt=><article key={receipt.id} className="rounded-lg border p-3 text-sm [overflow-wrap:anywhere]">
          <header className="flex flex-wrap items-baseline justify-between gap-1.5 border-b pb-2">
            <p className="font-semibold">{receipt.waybill_number?'Накладная № '+receipt.waybill_number+' от '+date(receipt.waybill_date):'Приёмка'}</p>
            <p className="text-xs text-muted-foreground">{date(receipt.created_at,true)} · {receipt.author}</p>
          </header>
          {receipt.lines.map((line,index)=><div key={index} className="border-b py-2 last:border-b-0 last:pb-0">
            <div className="flex flex-wrap items-center justify-between gap-1.5">
              <p className="min-w-0 font-medium">{line.name}</p>
              <Badge variant="outline" className={Number(line.actual)<Number(line.expected)?
                'border-amber-200 bg-amber-50 text-amber-900':'border-emerald-200 bg-emerald-50 text-emerald-900'}>
                Принято {qty(line.actual)} из {qty(line.expected)} {line.unit}
              </Badge>
            </div>
            <p className="text-xs text-muted-foreground">
              {[line.lot,line.expires_on&&'Годен до '+date(line.expires_on),
                line.unit_cost!=null&&rub(line.unit_cost)+' за '+line.unit].filter(Boolean).join(' · ')}
            </p>
            {line.parts&&<div className="my-2 space-y-1 border-l-2 pl-3">
              {line.parts.map(part=><p key={part.lot} className="break-words">
                Партия {part.lot} · {qty(part.quantity)} {line.unit}{part.expires_on&&' · Годен до '+date(part.expires_on)}
                {' · '+rub(part.unit_cost)+' за '+line.unit+' · '+rub(part.cost)}
              </p>)}
              <p className="font-medium">Стоимость партий {rub(line.cost)} · {line.cost_source==='invoice'?'По счёту':'По листу'} {rub(line.agreed_cost)} за {line.unit}</p>
            </div>}
            {line.agreed_cost!=null&&line.unit_cost!=null&&line.agreed_cost!==line.unit_cost&&<p className="font-medium">
              {line.cost_source==='invoice'?'По счёту':'По листу'} {rub(line.agreed_cost)} · Фактически {rub(line.unit_cost)}</p>}
            {line.allocations?.length>0&&<ul className="ml-4 list-disc text-muted-foreground">
              {line.allocations.map(allocation=><li key={allocation.number}>
                {allocation.id?<a className="table-link" href={'#/orders/'+allocation.id+'?tab=work'}>Заказ № {allocation.number}</a>:
                  <span>Заказ № {allocation.number}</span>}
                {' · В резерв '+qty(allocation.quantity)+' '+line.unit}
              </li>)}
            </ul>}
          </div>)}
          {receipt.cost_review&&<p className="mt-2">Основание принятой цены · {receipt.cost_review}</p>}
          {receipt.note&&<p className="text-muted-foreground">{receipt.note}</p>}
        </article>)}</CardContent></Card>}
      </div>}
    </div>
  </>}</Result>
}

export function PurchaseReturnDialog({ material,lots,supplier,number,csrf,close,refresh }) {
  const mutation=useMutation(csrf)
  const [selected,select]=useState(lots.length===1?String(lots[0].id):'')
  const lot=lots.find(row=>String(row.id)===selected)
  return <Dialog open onOpenChange={v=>{if(!v&&!mutation.pending)close()}}>
    <DialogContent className="max-h-[92dvh] overflow-y-auto [overflow-wrap:anywhere]">
      <DialogHeader><DialogTitle>Возврат поставщику</DialogTitle>
        <DialogDescription>{material.name} · Закупка № {number} · {supplier}</DialogDescription>
      </DialogHeader>
      {lots.length>1&&<Choice className="min-w-0 grid-cols-1" label="Партия и приход"
        value={selected} disabled={mutation.pending} onValueChange={v=>{select(v);mutation.setError('')}}
        options={lots.map(row=>[String(row.id),[lotTag(row.id),row.label,row.waybill_number&&'№ '+row.waybill_number,
          qty(row.remaining)+' '+material.unit].filter(Boolean).join(' · ')])} />}
      {lot&&<form key={lot.id} className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send('stock-lot-audit',{
          ...fields(event.currentTarget),kind:'supplier_return',material:material.id,lot_id:lot.id,
          expected_remaining:lot.remaining,expected_movement:lot.last_movement,
        },()=>{close();refresh()})
      }}>
        <div className="text-sm">
          <p>{[lot.label,lotTag(lot.id),'Остаток '+qty(lot.remaining)+' '+material.unit].filter(Boolean).join(' · ')}</p>
          {lot.waybill_number&&<p className="text-muted-foreground">Накладная № {lot.waybill_number} от {date(lot.waybill_date)}</p>}
        </div>
        <Field label="Номер возвратной накладной" name="return_number" maxLength={80} required />
        <Field label={'Количество, '+material.unit} name="quantity" required inputMode="decimal"/>
        <Field label="Основание" name="reason" maxLength={240} required />
        <p className="text-sm text-muted-foreground">Подтвердите после передачи поставщику. Остаток партии уменьшится, а в закупке появится возврат для сверки.</p>
        <Problem>{mutation.error}</Problem>
        <DialogFooter><DialogClose asChild><Button type="button" variant="outline" disabled={mutation.pending}>Отмена</Button></DialogClose>
          <Button type="submit" disabled={mutation.pending}>Подтвердить возврат</Button></DialogFooter>
      </form>}
    </DialogContent>
  </Dialog>
}

function SupplierSettlement({ batch,csrf,refresh,returned }) {
  const [open,setOpen]=useState(false)
  const [method,setMethod]=useState('')
  const mutation=useMutation(csrf)
  const today=labDay(new Date())
  return <div className="flex justify-end"><Dialog open={open} onOpenChange={value=>{
    setOpen(value)
    if (!value) {
      setMethod('')
      mutation.setError('')
    }
  }}>
    <DialogTrigger asChild><Button variant="outline">{returned?'Сверить возврат':'Закрыть недопоставку'}</Button></DialogTrigger>
    <DialogContent className="max-h-[92dvh] overflow-y-auto">
      <DialogHeader>
        <DialogTitle>{returned?'Сверка возврата':'Закрытие недопоставки'}</DialogTitle>
        <DialogDescription className="[overflow-wrap:anywhere]">{returned?
          <>{returned.name} · {qty(returned.quantity)} {returned.unit} · № {returned.return_number||returned.id}. Запишите подтверждённый результат. Остатки уже обновлены при возврате.</>:
          'Укажите согласованный с поставщиком результат. Dental перестанет ждать остаток по этому листу.'}</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        const info=returned?{audit_id:returned.id,expected_limit:batch.compensation_limit}:{}
        mutation.send(returned?'purchase-return-close':'purchase-short-close',{id:batch.id,...info,...fields(event.currentTarget)},()=>{
          setOpen(false)
          refresh()
        })
      }}>
        <Choice label="Результат сверки" name="method" options={Object.entries(settlementMethods)}
          value={method} onValueChange={setMethod} required />
        {method&&method!=='no_compensation'&&<>
          <Field label="Сумма, ₽" name="amount" inputMode="decimal" required />
          {batch.compensation_limit!=null&&<p className="text-sm text-muted-foreground">Остаток оплаты за вычетом компенсаций · {rub(batch.compensation_limit)}</p>}
        </>}
        <Field label="Дата сверки" name="settled_on" type="date" defaultValue={today} min={returned?
          labDay(new Date(returned.created_at)):batch.paid_on} max={today} required />
        <Field label="Основание" name="reference" placeholder="Например, номер письма или подтверждения возврата" maxLength={150} required />
        <Field label="Комментарий" name="note" maxLength={500} />
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <DialogClose asChild><Button variant="outline">Отмена</Button></DialogClose>
          <Button type="submit" disabled={mutation.pending}>Зафиксировать и закрыть</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog></div>
}
