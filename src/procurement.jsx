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
import { blankLot, receiptLine, ReceiptLots, WaybillFields } from './stock-lot-fields'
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
            <p className="mt-1 text-xs text-muted-foreground">{row.supplier_sku} · {rub(row.unit_price)} / {material.unit}
              {row.pack_quantity&&' · упаковка '+qty(row.pack_quantity)+' '+material.unit}</p></div>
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
          <Field label={'В упаковке, '+material.unit} name="pack_quantity" placeholder="Без округления"
            defaultValue={linked?.pack_quantity?String(linked.pack_quantity/1000):''} inputMode="decimal" />
          {role==='owner'&&<Field label={'Лимит одной автозакупки, '+material.unit} name="auto_limit"
            defaultValue={linked?String(linked.auto_limit/1000):'0'} inputMode="decimal" required />}
        </div>
        <p className="text-sm text-muted-foreground">При заданной фасовке пополняем до минимального остатка целыми упаковками. Без фасовки пополняем до целевого остатка.</p>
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
        {data.alerts.map(item=><li className="min-w-0 space-y-2 rounded-lg border p-3" key={item.id}>
          <div className="flex flex-wrap justify-between gap-2">
            <a className="table-link" href={'#/stock/'+item.id}>{item.name}</a>
            <span className="text-muted-foreground">К {date(item.need_by)}</span>
          </div>
          <p>Задания {qty(item.demand)} {item.unit} · минимум {qty(item.minimum)} {item.unit} · свободно {qty(item.available)} {item.unit}</p>
          <p>Подтверждено в срок {qty(item.confirmed)} {item.unit} · не хватает {qty(item.shortage)} {item.unit}</p>
          {item.required>0&&item.pack_quantity&&<p>С учётом фасовки {item.required/item.pack_quantity} уп. по {qty(item.pack_quantity)} {item.unit}</p>}
          {item.additional>0&&<p className="font-medium">К новому заказу {qty(item.additional)} {item.unit}</p>}
          {item.review>0&&<p className="text-amber-800">Уточните поставку {qty(item.review)} {item.unit}. Повторный заказ на это количество не создан.</p>}
          {item.requests.map((line,i)=><div className="text-muted-foreground" key={line.id||i}>
            {line.id?<a className="table-link" href={'#/purchases/'+line.id}>Лист № {line.number}</a>:'Закупка '+(line.reference||'')}
            {' · '}{qty(line.remaining)} {item.unit} · {!line.expected_on?'срок не подтверждён':
              (line.expected_on<item.today?'срок прошёл ':line.expected_on>item.need_by?'после срока ':'к ')+date(line.expected_on)}
          </div>)}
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
  const invalid=entries.some(([,line])=>line.error)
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
    <WaybillFields />
    <div className="form-grid items-start">{entries.map(([row,line])=><div key={row.id}
      className={'min-w-0 space-y-2 rounded-lg border p-3'+(entries.length===1||line.parts.length>1?' col-span-full':'')}>
      <h3 className="font-medium">{row.item.name}</h3>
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
    <Label className="gap-2"><Checkbox checked={checked} onCheckedChange={v=>setChecked(v===true)} name="checked" required />Фактические количества проверены</Label>
    <Problem>{mutation.error}</Problem>
    <Button type="submit" disabled={mutation.pending||invalid||!checked||(review&&!reviewed)}>Подтвердить приёмку</Button>
  </form>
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
            <TableCell>{row.item.supplier_sku}</TableCell><TableCell>{qty(row.quantity)} {row.item.unit}
              {row.item.pack_quantity&&<small className="block text-muted-foreground">{row.quantity/row.item.pack_quantity} уп. по {qty(row.item.pack_quantity)} {row.item.unit}</small>}
            </TableCell>
            <TableCell>{qty(row.received)} {row.item.unit}</TableCell><TableCell>{qty(row.quantity-row.received)} {row.item.unit}</TableCell>
            <TableCell>{rub(row.item.unit_price)}
              {row.invoice_unit_cost!=null&&<span className="block text-xs text-muted-foreground">По счёту {rub(row.invoice_unit_cost)}</span>}
            </TableCell>
          </TableRow>)}</TableBody>
        </Table>
      </section>
      {batch.waiting_orders.length>0&&<Card className="shadow-none"><CardHeader><CardTitle>Заказы, ожидающие материалы</CardTitle></CardHeader>
        <CardContent><ul className="space-y-2 text-sm">{batch.waiting_orders.map(row=><li key={row.number+'-'+row.material_id}>
          {row.id?<a className="table-link" href={'#/orders/'+row.id+'?tab=work'}>Заказ № {row.number} · {row.title}</a>:
            <span>Заказ № {row.number}</span>}
          <span className="text-muted-foreground"> · {row.name}, не хватает {qty(row.missing)} {row.unit}</span>
        </li>)}</ul></CardContent></Card>}
      {['sent','invoiced','paid','partial'].includes(batch.status)&&<Card className="gap-3 shadow-none">
        <CardHeader><CardTitle>Срок поставки</CardTitle></CardHeader>
        <CardContent className="space-y-3">
          <p className="text-sm">{batch.expected_on?'Поставщик подтвердил поставку к '+date(batch.expected_on):'Поставщик пока не подтвердил срок.'}</p>
          {!receiving&&<form key={batch.arrival_revision} className="flex flex-wrap items-end gap-3"
            onSubmit={event=>submit('purchase-arrival',event,{revision:Number(batch.arrival_revision)})}>
            <Field label="Ожидаемая дата" type="date" name="expected_on" defaultValue={batch.expected_on||''} required={!batch.expected_on} />
            <div className="min-w-0 grow"><Field label="Основание" name="note" maxLength={240} placeholder="Ответ поставщика" required /></div>
            <Button disabled={mutation.pending} variant="outline">Сохранить срок</Button>
          </form>}
          {!receiving&&batch.expected_on&&<p className="text-xs text-muted-foreground">Чтобы снять подтверждение, очистите дату, укажите причину и сохраните срок.</p>}
          {batch.arrival_history?.length>0&&<details className="text-sm"><summary className="cursor-pointer">История сроков</summary>
            <ul className="mt-2 space-y-2">{batch.arrival_history.map(row=><li key={row.revision}>
              {row.expected_on?date(row.expected_on):'Подтверждение снято'} · {row.note}
              <span className="block text-xs text-muted-foreground">{row.author} · {date(row.created_at,true)}</span>
            </li>)}</ul>
          </details>}
        </CardContent>
      </Card>}
      {(role==='purchaser'||!['paid','partial'].includes(batch.status))&&<Problem>{mutation.error}</Problem>}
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
          {Number(batch.invoice_extra)>0&&<p>Дополнительные расходы · {rub(batch.invoice_extra)}</p>}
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
          <div className="space-y-3 rounded-lg border p-3">
            <h3 className="font-medium">Цены по входящему счёту</h3>
            <p className="text-sm text-muted-foreground">Сверьте цены из закупочного листа со счётом. Доставка и другие расходы входят в итог счёта отдельно от стоимости партий.</p>
            <div className="form-grid">{batch.items.map(row=><Field key={row.id}
              label={row.item.name+' · '+qty(row.quantity)+' '+row.item.unit+' · цена за '+row.item.unit+', ₽'}
              name={'price-'+row.id} required inputMode="decimal" defaultValue={(row.item.unit_price/100).toFixed(2)} />)}
              <Field label="Дополнительные расходы, ₽" name="invoice_extra" required inputMode="decimal" defaultValue="0" />
            </div>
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
          <p className="font-medium">{receipt.waybill_number?'Накладная № '+receipt.waybill_number+' от '+date(receipt.waybill_date):'Приёмка'}</p>
          <p className="text-muted-foreground">{date(receipt.created_at,true)} · {receipt.author}</p>
          {receipt.lines.map((line,index)=><div key={index} className="mt-1">
            <p>{line.name} · Принято {qty(line.actual)} из {qty(line.expected)} {line.unit}
              {line.lot&&' · '+line.lot}{line.expires_on&&' · Годен до '+date(line.expires_on)}
              {line.unit_cost!=null&&' · '+rub(line.unit_cost)+' за '+line.unit}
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
