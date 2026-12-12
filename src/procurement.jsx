import { useState } from 'react'
import { Bell, Building2, ClipboardCopy, ClipboardList, Download, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { PartyEditor } from './party-editor'
import { StockLotFields } from './stock-lot-fields'
import { Choice, Empty, Field, Heading, Problem, Result, date, fields, rub } from './ui'

const stages={prepared:'Лист готов',sent:'Отправлен',invoiced:'Счёт получен',paid:'Оплачен',partial:'Недопоставка',
  received:'Приёмка завершена',canceled:'Отменён',short_closed:'Недопоставка закрыта'}
const settlementMethods={refund:'Возврат денег',credit:'Зачёт поставщиком',no_compensation:'Без компенсации'}
const mailStates={queued:'В очереди',sending:'Передаётся почте',submitted:'Передан почте',failed:'Ошибка отправки'}
const mailIssue=state=>state==='sending'?'Результат отправки неизвестен':mailStates[state]
const qtyFormatter=new Intl.NumberFormat('ru-RU',{maximumFractionDigits:3})
const qty=milli=>qtyFormatter.format(Number(milli)/1000)

export function SupplierRegister() {
  const result=useQuery('suppliers')
  return <>
    <Heading title="Контрагенты лаборатории" description="Поставщики материалов и их реквизиты">
      <Button size="lg" asChild><a href="#/suppliers/new"><Plus />Добавить контрагента</a></Button>
    </Heading>
    <section className="panel">
      <Result state={result}>{rows=>rows.length?<Table className="min-w-[590px]" aria-label="Контрагенты лаборатории">
        <TableHeader><TableRow><TableHead>Поставщик</TableHead><TableHead>Почта закупок</TableHead><TableHead>Контакт</TableHead>
          <TableHead>Автоотправка</TableHead></TableRow></TableHeader>
        <TableBody>{rows.map(supplier=><TableRow key={supplier.id}>
          <TableCell><a className="table-link" href={'#/suppliers/'+supplier.id}>{supplier.name}</a>
            {supplier.inn&&<div className="text-xs text-muted-foreground">ИНН {supplier.inn}</div>}</TableCell>
          <TableCell>{supplier.email||'—'}</TableCell><TableCell>{[supplier.phone,supplier.contact].filter(Boolean).join(' · ')||'—'}</TableCell>
          <TableCell><Badge variant="outline">{supplier.auto_email?'Разрешена':'Выключена'}</Badge></TableCell>
        </TableRow>)}</TableBody>
      </Table>:<Empty icon={Building2} title="Поставщиков пока нет" message="Добавьте контрагента и назначьте его в карточке материала." />}</Result>
    </section>
  </>
}

export function Supplier({ id,csrf,role='owner' }) {
  const result=useQuery(id?'supplier':'session',id?{id}:{})
  const mutation=useMutation(csrf)
  const auto=useMutation(csrf)
  return <>
    <Heading title={id?'Реквизиты поставщика':'Новый контрагент'} back="#/suppliers" />
    <Result state={result}>{source=><>
      <Card className="mb-4 shadow-none">
        <CardHeader><CardTitle>Контрагент</CardTitle></CardHeader>
        <CardContent><PartyEditor party={id?source:{}} supplier mutation={mutation} onSave={saved=>{
          if (id) result.refresh()
          else window.location.hash='/suppliers/'+saved.id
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
  return <Card className="mt-4 shadow-none">
    <CardHeader><CardTitle>Поставщики материала</CardTitle></CardHeader>
    <CardContent className="space-y-4">
      {material.suppliers.length>0&&<ul className="divide-y rounded-lg border">
        {material.suppliers.map(row=><li className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm" key={row.supplier_id}>
          <div><a className="table-link" href={'#/suppliers/'+row.supplier_id}>{row.name}</a>
            <p className="mt-1 text-xs text-muted-foreground">{row.supplier_sku} · {rub(row.unit_price)} / {material.unit}</p></div>
          {row.preferred&&<Badge variant="outline">Основной</Badge>}
        </li>)}
      </ul>}
      <Result state={result}>{rows=>rows.length?<form key={selected} className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        const values=fields(event.currentTarget)
        mutation.send('supplier-material',{...values,material_id:material.id,preferred:values.preferred==='on'},refresh)
      }}>
        <Choice label="Поставщик" name="supplier_id" options={rows.map(row=>[row.id,row.name])} required value={selected} onValueChange={setSelected} />
        <div className="form-grid">
          <Field label="Артикул поставщика" name="supplier_sku" maxLength={64} required defaultValue={linked?.supplier_sku} />
          <Field label={'Цена за '+material.unit+', ₽'} name="unit_price" defaultValue={linked?(linked.unit_price/100).toFixed(2):''} inputMode="decimal" required />
          {role==='owner'&&<Field label={'Лимит одной автозакупки, '+material.unit} name="auto_limit"
            defaultValue={linked?String(linked.auto_limit/1000):'0'} inputMode="decimal" required />}
        </div>
        <Label className="gap-2"><Checkbox defaultChecked={linked?.preferred??material.suppliers.length===0} name="preferred" />Основной поставщик материала</Label>
        <Problem>{mutation.error}</Problem><Button type="submit" disabled={mutation.pending}>Сохранить привязку</Button>
      </form>:<Button asChild variant="outline"><a href="#/suppliers/new"><Plus />Добавить поставщика</a></Button>}</Result>
    </CardContent>
  </Card>
}

export function ProcurementOverview({ role='owner' }) {
  const overview=useQuery('purchase-workspace')
  const receiving=role==='storekeeper'
  return <Result state={overview}>{data=><div className="mb-4 space-y-4">
    {data.mail_issues?.length>0&&<section className="panel" aria-label="Проблемы с отправкой поставщикам">
      <h2 className="px-5 py-3 font-[650]">Проблемы с отправкой поставщикам</h2>
      <Table>
        <TableHeader><TableRow><TableHead>Лист</TableHead><TableHead>Поставщик</TableHead>
          <TableHead>Состояние</TableHead><TableHead>Последняя попытка</TableHead></TableRow></TableHeader>
        <TableBody>{data.mail_issues.map(issue=><TableRow key={issue.id}>
          <TableCell><a className="table-link" href={'#/purchases/'+issue.id}>Закупка № {issue.number}</a></TableCell>
          <TableCell>{issue.supplier_name}</TableCell><TableCell>{mailIssue(issue.state)}</TableCell>
          <TableCell>{date(issue.handled_at,true)}</TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </section>}
    {data.alerts.length>0&&<Card className="gap-3 shadow-none">
      <CardHeader><CardTitle className="flex items-center gap-2"><Bell size={16}/>Остатки и дефицит</CardTitle></CardHeader>
      <CardContent><ul className="grid gap-2 text-sm sm:grid-cols-2">
        {data.alerts.map(item=><li className="flex justify-between gap-2 rounded-lg border px-3 py-2" key={item.id}>
          <a className="table-link" href={'#/stock/'+item.id}>{item.name}</a>
          <div className="text-right text-muted-foreground">
            <div>Доступно {qty(item.available)} {item.unit} · минимум {qty(item.minimum)} {item.unit}</div>
            {Number(item.production_deficit)>0&&<div>Не хватает заданиям {qty(item.production_deficit)} {item.unit}</div>}
          </div>
        </li>)}
      </ul></CardContent>
    </Card>}
    <section className="panel" aria-label="Закупочные листы">
      <h2 className="px-5 py-3 font-[650]">Закупочные листы</h2>
      {data.batches.length?<Table className="min-w-[590px]">
        <TableHeader><TableRow><TableHead>Лист</TableHead><TableHead>Поставщик</TableHead>{!receiving&&<TableHead>Сумма</TableHead>}
          <TableHead>Этап</TableHead><TableHead>Дата</TableHead></TableRow></TableHeader>
        <TableBody>{data.batches.map(batch=><TableRow key={batch.id}>
          <TableCell><a className="table-link" href={'#/purchases/'+batch.id}>Закупка № {batch.number}</a></TableCell>
          <TableCell>{batch.supplier_name}</TableCell>{!receiving&&<TableCell className="fin-value">{rub(batch.amount)}</TableCell>}
          <TableCell><Badge variant="outline">{stages[batch.status]}</Badge>
            {['sending','failed'].includes(batch.mail_state)&&<span className="mt-1 block text-xs text-muted-foreground">{mailStates[batch.mail_state]}</span>}
            {batch.has_incoming_invoice&&<span className="mt-1 block text-xs text-muted-foreground">Счёт из почты · проверить</span>}
          </TableCell><TableCell className="text-sm text-muted-foreground">{date(batch.created_at)}</TableCell>
        </TableRow>)}</TableBody>
      </Table>:<Empty icon={ClipboardList} title={receiving?'Листов к приёмке пока нет':'Закупочных листов пока нет'} />}
    </section>
  </div>}</Result>
}

export function PurchaseBatch({ id,csrf,role='owner' }) {
  const result=useQuery('purchase-batch',{id})
  const mutation=useMutation(csrf)
  const [copied,setCopied]=useState('')
  const [reading,setReading]=useState(false)
  const [inboxId,setInboxId]=useState('upload')
  const receiving=role==='storekeeper'
  function submit(action,event,extra={}) {
    event.preventDefault()
    mutation.send(action,{id,...fields(event.currentTarget),...extra},result.refresh)
  }
  async function submitInvoice(action,event) {
    event.preventDefault()
    if (reading||mutation.pending) return
    const { invoice_pdf:file,...data }=fields(event.currentTarget)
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
    <Heading title={'Закупочный лист № '+batch.number} description={batch.supplier_name} back="#/purchases">
      <Badge variant="outline">{stages[batch.status]}</Badge>
      {!receiving&&<Button variant="outline" asChild><a href={'/api.php?action=purchase-pdf&id='+encodeURIComponent(id)}><Download />PDF</a></Button>}
    </Heading>
    <div className="space-y-4">
      <section className="panel"><div className="flex items-center justify-between gap-2 px-5 py-3">
        <h2 className="font-[650]">Позиции поставки</h2>{!receiving&&<strong>{rub(batch.amount)}</strong>}</div>
        <Table className="min-w-[630px]" aria-label="Позиции закупочного листа">
          <TableHeader><TableRow><TableHead>Материал</TableHead><TableHead>Артикул поставщика</TableHead>
            <TableHead>Заказано</TableHead><TableHead>Принято</TableHead>
            <TableHead>{batch.status==='short_closed'?'Недопоставка':'Осталось'}</TableHead><TableHead>Цена за ед.</TableHead></TableRow></TableHeader>
          <TableBody>{batch.items.map(row=><TableRow key={row.id}>
            <TableCell><a className="table-link" href={'#/stock/'+row.material_id}>{row.item.name}</a></TableCell>
            <TableCell>{row.item.supplier_sku}</TableCell><TableCell>{qty(row.quantity)} {row.item.unit}</TableCell>
            <TableCell>{qty(row.received)} {row.item.unit}</TableCell><TableCell>{qty(row.quantity-row.received)} {row.item.unit}</TableCell>
            <TableCell>{rub(row.item.unit_price)}</TableCell>
          </TableRow>)}</TableBody>
        </Table>
      </section>
      {batch.waiting_orders.length>0&&<Card className="shadow-none"><CardHeader><CardTitle>Заказы, ожидающие материалы</CardTitle></CardHeader>
        <CardContent><ul className="space-y-2 text-sm">{batch.waiting_orders.map(row=><li key={row.number+'-'+row.material_id}>
          {row.id?<a className="table-link" href={'#/orders/'+row.id+'?tab=work'}>Заказ № {row.number} · {row.title}</a>:
            <span>Заказ № {row.number}</span>}
          <span className="text-muted-foreground"> · {row.name}, не хватает {qty(row.missing)} {row.unit}</span>
        </li>)}</ul></CardContent></Card>}
      <Problem>{mutation.error}</Problem>
      {batch.status==='prepared'&&<Card className="shadow-none">
        <CardHeader><CardTitle>Запрос счёта</CardTitle></CardHeader>
        <CardContent className="space-y-3">
          <p className="text-sm">Поставщику · {batch.recipient||'Почта в карточке не указана'}</p>
          <pre className="whitespace-pre-wrap rounded-lg border bg-background p-3 font-sans text-sm">{batch.subject}{'\n\n'}{batch.message}</pre>
          {batch.mail_state&&<p className="text-sm text-muted-foreground">
            {batch.mail_reconcile_ready?mailIssue(batch.mail_state):mailStates[batch.mail_state]}
          </p>}
          {batch.mail_state==='sending'&&!batch.mail_reconcile_ready&&
            <Button variant="outline" onClick={result.refresh}>Обновить статус</Button>}
          {!batch.mail_ready&&<p className="text-sm text-muted-foreground">Для отправки из Dental нужен подключённый почтовый отправитель.</p>}
          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="outline" onClick={()=>copy({subject:batch.subject,body:batch.message},'purchase')}><ClipboardCopy />
              {copied==='purchase'?'Скопировано':'Скопировать письмо'}</Button>
            {batch.mail_ready&&(!batch.mail_state||batch.mail_state==='failed')&&<Button disabled={mutation.pending||!batch.recipient}
              onClick={()=>mutation.send('purchase-mail-queue',{id},result.refresh)}>{batch.mail_state==='failed'?'Повторить отправку':'Поставить в очередь'}</Button>}
            {!['queued','sending'].includes(batch.mail_state)&&<Button disabled={mutation.pending}
              onClick={()=>mutation.send('purchase-sent',{id},result.refresh)}>Отметить отправку</Button>}
          </div>
          {batch.mail_reconcile_ready&&<form className="flex flex-wrap items-end gap-2" onSubmit={event=>{
            const value=fields(event.currentTarget).result
            submit('purchase-mail-reconcile',event,{sent:value==='sent'})
          }}>
            <Choice label="Результат сверки с почтой" name="result" required options={[[ 'sent','Письмо отправлено' ],[ 'failed','Письмо точно не отправлено' ]]} />
            <Button type="submit" variant="outline" disabled={mutation.pending}>Сохранить результат</Button>
          </form>}
        </CardContent>
      </Card>}
      {batch.invoice_number&&<Card className="shadow-none"><CardHeader><CardTitle>Входящий счёт и оплата</CardTitle></CardHeader>
        <CardContent className="space-y-2 text-sm"><p>Счёт № {batch.invoice_number} от {date(batch.invoice_date)} · {rub(batch.invoice_amount)}</p>
          {batch.invoice_source&&<p>Источник · {batch.invoice_source}</p>}
          {batch.paid_on&&<p>Оплата {date(batch.paid_on)} · {batch.payment_reference}</p>}
          {batch.invoice_file?<div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" asChild><a href={'/api.php?action=supplier-invoice-pdf&id='+encodeURIComponent(id)}>
              <Download />Скачать оригинал PDF</a></Button>
            <span className="min-w-0 break-all text-muted-foreground">{batch.invoice_file.original_name}</span>
          </div>:<form className="flex flex-wrap items-end gap-2" onSubmit={event=>submitInvoice('supplier-invoice-attachment',event)}>
            <Field label="Оригинал счёта, PDF до 4 МБ" name="invoice_pdf" type="file" accept=".pdf,application/pdf" required />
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
              defaultValue={inboxId==='upload'?(batch.amount/100).toFixed(2):''} />
            {inboxId==='upload'&&<Field label="Источник счёта" name="invoice_source"
              placeholder="Например, письмо поставщика от 12.12" maxLength={240} />}
          </div>
          {inboxId==='upload'&&<Field label="Оригинал счёта, PDF до 4 МБ" name="invoice_pdf" type="file" accept=".pdf,application/pdf" />}
          <Button type="submit" disabled={reading||mutation.pending}>Сохранить входящий счёт</Button>
        </form></CardContent></Card>}
      {role==='owner'&&batch.status==='invoiced'&&<Card className="shadow-none"><CardHeader><CardTitle>Зарегистрировать оплату</CardTitle></CardHeader>
        <CardContent><form className="space-y-4" onSubmit={event=>submit('purchase-paid',event)}>
          <div className="form-grid"><Field label="Дата оплаты" name="paid_on" type="date" required />
            <Field label="Платёжное поручение" name="payment_reference" required maxLength={100} /></div>
          <Button type="submit" disabled={mutation.pending}>Отметить оплату</Button>
        </form></CardContent></Card>}
      {role!=='purchaser'&&['paid','partial'].includes(batch.status)&&<Card className="shadow-none">
        <CardHeader><CardTitle>Проверка поставки</CardTitle></CardHeader>
        <CardContent><form key={batch.receipts.length} className="space-y-4" onSubmit={event=>{
          const values=fields(event.currentTarget)
          const pending=batch.items.filter(row=>Number(row.quantity)>Number(row.received))
          const quantities=Object.fromEntries(pending.map(row=>[row.id,values['actual-'+row.id]]))
          const lots=Object.fromEntries(pending.map(row=>[row.id,{
            lot:values['lot-'+row.id],expires_on:values['expires_on-'+row.id],unit_cost:values['unit_cost-'+row.id],
          }]))
          event.preventDefault()
          mutation.send('purchase-check',{id,checked:values.checked==='on',quantities,lots,note:values.note},result.refresh)
        }}>
          <div className="form-grid">{batch.items.filter(row=>Number(row.quantity)>Number(row.received)).map(row=><div key={row.id} className="rounded-lg border p-3">
            <h3 className="font-medium">{row.item.name}</h3>
            <p className="my-1 text-sm text-muted-foreground">Ожидается {qty(row.quantity-row.received)} {row.item.unit}</p>
            <Field label={'Проверено по факту, '+row.item.unit} name={'actual-'+row.id} inputMode="decimal" required />
            <div className="mt-2"><StockLotFields suffix={'-'+row.id} unit={row.item.unit}
              unitCost={(Number(row.item.unit_price)/100).toFixed(2)} /></div>
          </div>)}</div>
          <Field label="Комментарий к приёмке" name="note" maxLength={500}/>
          <Label className="gap-2"><Checkbox name="checked" required />Фактические количества проверены</Label>
          <Button type="submit" disabled={mutation.pending}>Подтвердить приёмку</Button>
        </form></CardContent>
      </Card>}
      {batch.discrepancy&&<Card className="shadow-none">
        <CardHeader><CardTitle>Письмо о недопоставке</CardTitle></CardHeader>
        <CardContent className="space-y-3">
          <pre className="whitespace-pre-wrap rounded-lg border bg-background p-3 font-sans text-sm">{batch.discrepancy.subject}{'\n\n'}{batch.discrepancy.body}</pre>
          <Button variant="outline" type="button" onClick={()=>copy(batch.discrepancy,'discrepancy')}><ClipboardCopy />
            {copied==='discrepancy'?'Скопировано':'Скопировать письмо'}</Button>
        </CardContent>
      </Card>}
      {role==='owner'&&batch.status==='partial'&&<CloseShortage batch={batch} csrf={csrf} refresh={result.refresh} />}
      {batch.settlement&&<Card className="shadow-none">
        <CardHeader><CardTitle>Итог сверки</CardTitle></CardHeader>
        <CardContent className="space-y-2 text-sm">
          <p>{settlementMethods[batch.settlement.method]}{Number(batch.settlement.amount)>0?' · '+rub(batch.settlement.amount):''}
            {' · '}{date(batch.settlement.settled_on)}</p>
          <p>{batch.settlement.reference}</p>
          {batch.settlement.note&&<p className="whitespace-pre-wrap">{batch.settlement.note}</p>}
          <p className="text-muted-foreground">{batch.settlement.author} · {date(batch.settlement.created_at,true)}</p>
        </CardContent>
      </Card>}
      {batch.receipts.length>0&&<Card className="shadow-none"><CardHeader><CardTitle>История приёмки</CardTitle></CardHeader>
        <CardContent className="space-y-3">{batch.receipts.map(receipt=><div key={receipt.id} className="rounded-lg border p-3 text-sm">
          <p className="font-medium">{date(receipt.created_at,true)}</p>
          {receipt.lines.map((line,index)=><div key={index} className="mt-1">
            <p>{line.name} · Принято {qty(line.actual)} из {qty(line.expected)} {line.unit}
              {line.lot&&' · '+line.lot}{line.expires_on&&' · Годен до '+date(line.expires_on)}
            </p>
            {line.allocations?.length>0&&<ul className="ml-4 list-disc text-muted-foreground">
              {line.allocations.map(allocation=><li key={allocation.number}>
                {allocation.id?<a className="table-link" href={'#/orders/'+allocation.id+'?tab=work'}>Заказ № {allocation.number}</a>:
                  <span>Заказ № {allocation.number}</span>}
                {' · В резерв '+qty(allocation.quantity)+' '+line.unit}
              </li>)}
            </ul>}
          </div>)}
          {receipt.note&&<p className="text-muted-foreground">{receipt.note}</p>}
        </div>)}</CardContent></Card>}
    </div>
  </>}</Result>
}

function CloseShortage({ batch,csrf,refresh }) {
  const [open,setOpen]=useState(false)
  const [method,setMethod]=useState('')
  const mutation=useMutation(csrf)
  const today=new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Yekaterinburg'}).format(new Date())
  return <div className="flex justify-end"><Dialog open={open} onOpenChange={value=>{
    setOpen(value)
    if (!value) {
      setMethod('')
      mutation.setError('')
    }
  }}>
    <DialogTrigger asChild><Button variant="outline">Закрыть недопоставку</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>Закрытие недопоставки</DialogTitle>
        <DialogDescription>Укажите согласованный с поставщиком результат. Dental перестанет ждать остаток по этому листу.</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send('purchase-short-close',{id:batch.id,...fields(event.currentTarget)},()=>{
          setOpen(false)
          refresh()
        })
      }}>
        <Choice label="Результат сверки" name="method" options={Object.entries(settlementMethods)}
          value={method} onValueChange={setMethod} required />
        {method&&method!=='no_compensation'&&<Field label="Сумма, ₽" name="amount" inputMode="decimal" required />}
        <Field label="Дата сверки" name="settled_on" type="date" defaultValue={today} min={batch.paid_on} max={today} required />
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
