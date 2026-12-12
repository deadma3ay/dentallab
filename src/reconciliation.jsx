import { useRef, useState } from 'react'
import { Download } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useQuery } from './api'
import { clinicPath } from './clinic-sections'
import { FinancePeriod } from './finance-period'
import { Receivables } from './receivables'
import { Choice, Empty, Field, Heading, Result, date, fields, rub } from './ui'

const route='#/finance/reconciliation'
const today=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Yekaterinburg'}).format(new Date())

export function Reconciliation({ params, csrf, financeOnly=false }) {
  const clinics=useQuery('finance-clinics')
  const selected=params.get('clinic')??''
  const from=params.get('from')??''
  const to=params.get('to')??''
  const end=today()
  const start=end.slice(0,7)+'-01'
  const form=useRef(null)
  const [revision,setRevision]=useState(0)
  const works=params.get('view')==='items'
  function show(items) {
    if (!form.current.reportValidity()) return
    const values=fields(form.current)
    if(items) values.view='items'
    const target=route+'?'+new URLSearchParams(values)
    if(target===window.location.hash) setRevision(n=>n+1)
    else window.location.hash=target
  }
  return <>
    <Heading title="Сверка расчётов" description="Начисления, корректировки и движения оплат"
      back={selected&&!financeOnly?clinicPath(selected,'finance'):'#/finance'} />
    <Result state={clinics}>{rows=>rows.length?
      <section className="panel mb-4">
      {rows[0].journal_enabled&&<Tabs value={works?'items':'statement'} onValueChange={v=>show(v==='items')}>
        <TabsList className="line-tabs !h-12" aria-label="Вид расчётов">
          <TabsTrigger value="statement">Сверка клиники</TabsTrigger>
          <TabsTrigger value="items">По работам</TabsTrigger>
        </TabsList>
      </Tabs>}
      <form ref={form} className="flex flex-wrap items-end gap-3 px-5 py-4" onSubmit={event=>{
        event.preventDefault()
        show(works&&rows[0].journal_enabled)
      }}>
        <Choice label="Клиника" name="clinic" className="min-w-0 max-w-full" defaultValue={selected||rows[0].id} required
          options={rows.map(clinic=>[clinic.id,clinic.name])} />
        <Field label={works?'Начисления с':'С'} name="from" type="date" defaultValue={from||start} max={end} required />
        <Field label="По" name="to" type="date" defaultValue={to||end} max={end} required />
        <Button type="submit">Сформировать</Button>
      </form></section>:<Empty title="Добавьте клинику для сверки расчётов" />}</Result>
    {selected&&from&&to&&works&&<Receivables key={revision} params={params} csrf={csrf} />}
    {selected&&from&&to&&!works&&<ReconciliationReport key={revision} selected={selected} from={from} to={to} csrf={csrf}
      page={Math.max(1,Number(params.get('page'))||1)} />}
  </>
}

function ReconciliationReport({ selected,from,to,page,csrf }) {
  const result=useQuery('reconciliation',{clinic:selected,from,to,page})
  const link=value=>route+'?'+new URLSearchParams({clinic:selected,from,to,page:value})
  const download='/api.php?'+new URLSearchParams({action:'reconciliation-pdf',clinic:selected,from,to})
  return <Result state={result}>{report=><section className="panel" aria-label="Акт сверки">
    <div className="flex flex-wrap items-center justify-between gap-2 px-5 py-4">
      <div>
        <h2 className="font-semibold">{report.clinic.legal_name||report.clinic.name}</h2>
        <p className="text-sm text-muted-foreground">{date(report.from)} – {date(report.to)}</p>
      </div>
      <div className="flex flex-wrap gap-2">
        <Button variant="outline" asChild><a href={download.replace('reconciliation-pdf','reconciliation-csv')}><Download />CSV</a></Button>
        <Button variant="outline" asChild><a href={download}><Download />Скачать акт сверки</a></Button>
      </div>
    </div>
    <dl className="grid gap-3 border-t px-5 py-4 sm:grid-cols-2 lg:grid-cols-5">
      {[['Сальдо на начало',report.opening],['Начислено',report.charged],
        ['Оплачено',report.paid],['Возвращено',report.refunded],['Сальдо на конец',report.closing]].map(([label,amount])=><div key={label}>
        <dt className="text-sm text-muted-foreground">{label}</dt>
        <dd className="fin-value font-semibold">{rub(amount)}</dd>
      </div>)}
    </dl>
    {report.seed&&<section aria-label="Начальные расчёты" className="space-y-2 border-t px-5 py-4 text-sm">
      <p className="font-medium">Остаток на конец {date(report.cutover)} · {rub(report.seed.balance)}</p>
      <p className="text-muted-foreground">{report.cutover>=report.from?
        'Входит в сальдо на конец периода отдельно от оборотов. Более ранние операции хранятся в архиве.':
        'Уже учтён в начальном сальдо вместе с последующими движениями.'} Пакет № {report.seed.batch_number} · {report.seed.author}</p>
      {report.seed.lines.length>0&&<details>
        <summary className="cursor-pointer font-medium text-primary">Долги и авансы при переносе</summary>
        <ul className="mt-2 divide-y">{report.seed.lines.map((l,i)=><li className="flex flex-wrap justify-between gap-2 py-2" key={i}>
          <span>{l.legacy_number&&'Наряд № '+l.legacy_number+' · '}{l.title}</span>
          <span>{l.balance>0?'Долг '+rub(l.balance)+' · осталось на '+date(report.to)+' '+rub(l.outstanding):'Аванс '+rub(-l.balance)}</span>
        </li>)}</ul>
      </details>}
      <a className="table-link inline-block" href={'#/finance/advances?clinic='+selected}>Платежи и авансы клиники</a>
    </section>}
    {report.cutover&&!report.seed&&<p className="border-t px-5 py-4 text-sm">Период до переноса. Операции до конца {date(report.cutover)} хранятся в архиве.</p>}
    {report.period&&<FinancePeriod key={report.period.version} csrf={csrf} clinic={selected} report={report} refresh={result.refresh} />}
    {report.rows.length?<Table aria-label="Операции за период" className="min-w-[590px]">
      <TableHeader><TableRow><TableHead>Дата</TableHead><TableHead>Операция</TableHead>
        <TableHead className="text-right">Начислено</TableHead><TableHead className="text-right">Оплаты и возвраты</TableHead>
      </TableRow></TableHeader>
      <TableBody>{report.rows.map(entry=><TableRow key={[entry.invoice_id,entry.kind,entry.sequence,entry.reference].join('-')}>
        <TableCell>{date(entry.day)}</TableCell>
        <TableCell>
          {entry.kind==='handoff'&&<>Сдача наряда <OrderNumber entry={entry} report={report} /> · {entry.reference}</>}
          {entry.kind==='readiness'&&<>ОТК полного наряда <OrderNumber entry={entry} report={report} /> · {entry.reference}</>}
          {entry.kind==='order_payment'&&<>Оплата {entry.reference} по наряду <OrderNumber entry={entry} report={report} /></>}
          {entry.kind==='payment'&&('Оплата '+entry.reference+' по счёту ')}
          {entry.kind==='refund'&&('Возврат '+entry.reference+' по счёту ')}
          {entry.kind==='revision'&&('Редакция '+entry.reference+' счёта ')}
          {entry.kind==='correction'&&('Корректировка № '+entry.reference+' по счёту ')}
          {entry.kind==='invoice_cancel'&&'Отмена счёта '}
          {entry.kind==='transfer'&&('Перенос '+rub(entry.transferred)+' со счёта ')}
          {entry.kind==='transfer_reversal'&&('Сторно переноса '+rub(entry.transferred)+' со счёта ')}
          {entry.kind==='advance_receive'&&('Аванс '+entry.reference)}
          {entry.kind==='receipt'&&('Поступление '+entry.reference)}
          {entry.kind==='receipt_void'&&('Сторно поступления '+entry.reference)}
          {['opening_allocate','opening_reverse'].includes(entry.kind)&&
            <>{entry.kind==='opening_allocate'?'Зачёт':'Сторно зачёта'} в начальный долг · {rub(entry.transferred)} · {entry.reference}</>}
          {['order_allocate','order_reverse'].includes(entry.kind)&&
            <>{entry.kind==='order_allocate'?'Зачёт ':'Сторно зачёта '}{rub(entry.transferred)} по наряду <OrderNumber entry={entry} report={report} /> · {entry.reference}</>}
          {entry.kind==='advance_allocate'&&('Зачёт аванса '+entry.reference+' · '+rub(entry.transferred)+' по счёту ')}
          {entry.kind==='advance_release'&&('Снятие зачёта аванса '+entry.reference+' · '+rub(entry.transferred)+' со счёта ')}
          {entry.kind==='advance_refund'&&('Возврат аванса '+entry.reference)}
          {entry.invoice_id&&<a className="table-link" href={'#/documents/'+entry.invoice_id}>
            {entry.kind==='invoice'?'Счёт № ':'№ '}{entry.number}</a>}
          {['transfer','transfer_reversal'].includes(entry.kind)&&(' на счёт № '+entry.reference)}
          {entry.kind==='invoice_cancel'&&' · '+entry.reference}
          {entry.entered_at&&<div className="mt-1 text-xs text-muted-foreground">
            Внесено {date(entry.entered_at,true)}{entry.author&&' · '+entry.author}
          </div>}
        </TableCell>
        <TableCell className="text-right">{['invoice','correction','revision','handoff','readiness'].includes(entry.kind)?rub(entry.charged):'—'}</TableCell>
        <TableCell className="text-right">{entry.paid?rub(entry.paid):entry.refunded?rub(-entry.refunded):'—'}</TableCell>
      </TableRow>)}</TableBody>
    </Table>:<Empty title={page>1?'На этой странице нет операций':'За период операций не было'} />}
    {(page>1||report.count>report.page_size)&&<nav className="flex items-center justify-between gap-2 border-t p-4 text-sm">
      <Button variant="outline" asChild><a href={link(Math.max(1,page-1))}>{page>1?'Назад':'В начало'}</a></Button>
      <span>Страница {page} · всего операций {report.count}</span>
      {page*report.page_size<report.count&&<Button variant="outline" asChild><a href={link(page+1)}>Далее</a></Button>}
    </nav>}
  </section>}</Result>
}

function OrderNumber({entry,report}) {
  const label='№ '+entry.number
  return entry.order_id&&report.period?.can_open_order?
    <a className="table-link" href={'#/journal/'+entry.order_id}>{label}</a>:label
}
