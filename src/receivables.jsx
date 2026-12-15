import { useState } from 'react'
import { Download, History, Search } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Textarea } from '@/components/ui/textarea'
import { useMutation, useQuery } from './api'
import { Actions, Choice, Empty, Field, Problem, Result, date, fields, rub } from './ui'
import { ReceiptForm } from './receipt-allocation'

const states=[['all','Все работы'],['open','Есть долг'],['overdue','Срок оплаты прошёл'],['paid','Погашено'],
  ['unbilled','Без счёта'],['disputed','Есть спор'],['promised','Обещана оплата'],['transit','Перевод в пути'],['review','Сверить ожидание']]
const promises={none:'Нет ожидания',promised:'Обещана оплата',transit:'Перевод в пути'}
const workName=r=>[r.name,r.teeth].filter(Boolean).join(' · ')
const paymentState=r=>!r.outstanding?'Погашено':r.settled?'Частично оплачено':'Не оплачено'
const basis=r=>r.charge_kind==='readiness'?'ОТК':'Вручение'
const link=values=>'#/finance/reconciliation?'+new URLSearchParams({...values,view:'items'})
const hasExpectation=r=>Boolean(r.outstanding)&&r.expectation!=='none'

export function Receivables({ params,csrf }) {
  const values=Object.fromEntries(['clinic','from','to','doctor','state','q','page'].filter(k=>params.has(k)).map(k=>[k,params.get(k)]))
  const result=useQuery('receivables',values)
  const [picked,setPicked]=useState(null)
  const {clinic,from,to}=values
  const filter=change=>{window.location.hash=link({...values,...change,page:1})}
  const download='/api.php?'+new URLSearchParams({...values,action:'receivables-csv'})
  return <Result state={result}>{report=><section className="panel" aria-label="Расчёты по работам">
    <div className="flex flex-wrap items-center justify-between gap-3 px-5 pt-4">
      <div>
        <h2 className="font-semibold">{report.clinic} · {date(from)} – {date(to)}</h2>
        <p className="text-sm text-muted-foreground">Начисления журнала за период. Оплата на {date(report.today)}.</p>
      </div>
      <Button variant="outline" asChild><a href={download}><Download />CSV</a></Button>
    </div>
    <div className="flex flex-wrap items-end gap-3 px-5 py-4">
      <Choice label="Врач" className="w-full sm:w-56" value={values.doctor||'all'} onValueChange={doctor=>filter({doctor})}
        options={[['all','Все врачи'],...report.doctors.map(d=>[d.key,d.label])]} />
      <Choice label="Состояние" className="w-full sm:w-56" value={values.state||'all'} onValueChange={state=>filter({state})} options={states} />
      <form className="flex flex-1 items-end gap-2" onSubmit={e=>{e.preventDefault();filter({q:fields(e.currentTarget).q.trim()})}}>
        <Field label="Поиск" name="q" className="min-w-36 flex-1" defaultValue={values.q} placeholder="№ наряда, счёт или работа" maxLength={100} />
        <Button type="submit" variant="outline" size="icon" aria-label="Найти"><Search /></Button>
      </form>
      {(values.q||values.state&&values.state!=='all'||values.doctor&&values.doctor!=='all')&&
        <Button asChild variant="ghost"><a href={link({clinic,from,to})}>Сбросить</a></Button>}
    </div>
    <dl className="grid gap-3 border-t px-5 pt-4 sm:grid-cols-2 lg:grid-cols-4">
      {[['Начислено',report.charged],['Корректировки',report.correction],['Погашено',report.settled],['Осталось',report.outstanding]].map(([label,value])=>
        <div key={label}><dt className="text-sm text-muted-foreground">{label}</dt>
          <dd className="fin-value font-semibold">{rub(value)}</dd></div>)}
    </dl>
    <div className="space-y-1 px-5 py-4 text-sm text-muted-foreground">
      <p>Работ {report.count} · со спором {report.disputed} · обещано {rub(report.promised)} · в пути {rub(report.transit)}</p>
      <p>Обещания и переводы в пути долг не уменьшают. Свободные авансы и начальные остатки учтены в сверке клиники.</p>
    </div>
    {report.rows.length?<Table className="receivable-table" aria-label="Начисления за работы">
      <TableHeader><TableRow>{['Работа и врач','Начисление','Счёт и срок','Погашено','Осталось','Состояние'].map(label=>
        <TableHead key={label} className={['Погашено','Осталось'].includes(label)?'text-right':''}>{label}</TableHead>)}</TableRow></TableHeader>
      <TableBody>{report.rows.map(r=><TableRow key={r.item_id}>
        <TableCell>
          <button type="button" className="table-link text-left font-semibold" onClick={()=>setPicked(r)}>№ {r.number} · {workName(r)}</button>
          <div className="text-xs text-muted-foreground">{r.doctor||'Врач не указан'}</div>
        </TableCell>
        <TableCell data-label="Начисление"><div>{rub(r.effective)}
          <div className="text-xs text-muted-foreground">{basis(r)} · {date(r.charged_on)}</div>
          {r.correction!==0&&<div className="text-xs">Корр. {rub(r.correction)}</div>}</div></TableCell>
        <TableCell data-label="Счёт и срок"><div><InvoiceLink row={r} />
          <div className={'text-xs '+(r.overdue?'text-destructive':'text-muted-foreground')}>{r.pay_due_on?'До '+date(r.pay_due_on):'Срок не задан'}</div></div></TableCell>
        <TableCell data-label="Погашено" className="text-right">{rub(r.settled)}</TableCell>
        <TableCell data-label="Осталось" className="text-right font-semibold">{rub(r.outstanding)}</TableCell>
        <TableCell>
          <div className="flex items-center justify-between gap-2">
            <div className="min-w-0">
              <span className="font-medium">{paymentState(r)}</span>
              {r.disputed&&<p className="text-xs text-destructive">Есть спор</p>}
              {r.review?<p className="text-xs text-destructive">Сверить ожидание</p>:hasExpectation(r)&&
                <p className="text-xs text-muted-foreground">{promises[r.expectation]} · {rub(r.expected_amount)} · {date(r.expected_on)}</p>}
            </div>
            <Actions label={'Действия по работе № '+r.number+' · '+workName(r)}
              items={[{text:'Расчёты по работе',icon:History,onSelect:()=>setPicked(r)}]}/>
          </div>
        </TableCell>
      </TableRow>)}</TableBody>
    </Table>:<Empty title={report.page>1?'На этой странице нет работ':'Подходящих работ нет'} />}
    {(report.page>1||report.count>report.page_size)&&<nav className="flex flex-wrap items-center justify-between gap-2 border-t p-4 text-sm">
      <Button asChild variant="outline"><a href={link({...values,page:Math.max(1,report.page-1)})}>{report.page>1?'Назад':'В начало'}</a></Button>
      <span>Страница {report.page} из {Math.max(1,Math.ceil(report.count/report.page_size))}</span>
      {report.page*report.page_size<report.count&&<Button asChild variant="outline"><a href={link({...values,page:report.page+1})}>Далее</a></Button>}
    </nav>}
    {picked&&<Dialog open onOpenChange={open=>{if(!open)setPicked(null)}}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>Наряд № {picked.number} · {workName(picked)}</DialogTitle>
          <DialogDescription>{report.clinic} · {picked.doctor||'Врач не указан'}</DialogDescription>
        </DialogHeader>
        <ChargeDetails clinic={clinic} item={picked} canOpen={report.can_open_order} csrf={csrf}
          saved={()=>{setPicked(null);result.refresh()}} />
      </DialogContent>
    </Dialog>}
  </section>}</Result>
}

function InvoiceLink({row}) {
  return row.invoice_id?<a className="table-link" href={'#/documents/'+row.invoice_id}>Счёт № {row.invoice_number}</a>:'Без счёта'
}

function ChargeDetails({ clinic,item,canOpen,csrf,saved }) {
  const keys={clinic,item_id:item.item_id,order:item.order_id}
  const result=useQuery('charge-history',keys)
  const [mode,setMode]=useState('history')
  return <Result state={result}>{r=><div className="space-y-4 text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2 border-y py-3">
      <div><p>{basis(r)} · {date(r.charged_on)} · {rub(r.charged)}</p>
        <p className="text-xs text-muted-foreground">Внесено {date(r.entered_at,true)} · {r.author}</p>
        {r.correction!==0&&<p>Корректировка {rub(r.correction)}</p>}</div>
      <div><InvoiceLink row={r} />{r.pay_due_on&&<p>Оплатить до {date(r.pay_due_on)}</p>}</div>
      {canOpen&&<a href={'#/journal/'+r.order_id} className="table-link">Открыть наряд</a>}
    </div>
    <p className="text-base font-semibold">Погашено {rub(r.settled)} · остаток {rub(r.outstanding)}</p>
    {mode!=='history'?<>
      <Button variant="outline" size="sm" onClick={()=>setMode('history')}>К истории</Button>
      {mode==='pay'?<ReceiptForm clinic={clinic} charge={r} csrf={csrf} onSave={saved} />:
        <Followup row={r} keys={keys} csrf={csrf} saved={saved} reload={()=>{setMode('history');result.refresh()}} />}
    </>:<>
      <div className="flex flex-wrap gap-2">
        {r.outstanding>0&&<Button onClick={()=>setMode('pay')}>Учесть оплату</Button>}
        <Button variant="outline" onClick={()=>setMode('followup')}>Ожидание и спор</Button>
        <Button variant="ghost" asChild><a href={'#/finance/advances?clinic='+clinic}>Поступления клиники</a></Button>
      </div>
      {r.review&&<p className="rounded-lg bg-muted p-3">Остаток изменился. Уточните сумму и дату. До уточнения ожидание исключено из итогов.</p>}
      {r.assignments.length>0&&<section><h3 className="font-semibold">Зачёты по этой работе</h3>
        {r.assignments.map((a,i)=><div className="flex justify-between gap-2 border-b py-2" key={i}>
          <div className="min-w-0 break-words">{a.reference} · {date(a.received_on||a.created_at)}
            <p className="text-xs text-muted-foreground">Зачёт {date(a.created_at,true)} · {a.author}</p>
            {a.reversed_at&&<p>Сторно {date(a.reversed_at,true)} · {a.reversal_reason}</p>}</div>
          <span className={a.reversed_at?'line-through':''}>{rub(a.amount)}</span>
        </div>)}</section>}
      {r.share>0&&<p>Из оплат наряда или счёта на эту работу пришлось <strong>{rub(r.share)}</strong>.</p>}
      {r.direct.length>0&&<details>
        <summary className="cursor-pointer font-semibold">Платежи по всему наряду</summary>
        {r.direct.map((a,i)=><div className="flex justify-between gap-2 border-b py-2" key={i}>
          <div className="min-w-0 break-words">{a.reference} · {date(a.received_on||a.created_at)}
            <p className="text-xs text-muted-foreground">Внесено {date(a.created_at,true)} · {a.author}</p></div>
          <span>{rub(a.amount)}</span>
        </div>)}
      </details>}
      <section><h3 className="font-semibold">История ожиданий и споров</h3>
        {r.history.length===0&&<p className="text-muted-foreground">Записей пока нет.</p>}
        {r.history.map(h=><div className="space-y-1 border-t py-3" key={h.revision}>
          <p>{promises[h.expectation]}{h.expected_on&&' · '+rub(h.expected_amount)+' · '+date(h.expected_on)}
            {h.disputed?' · есть спор':' · без спора'}</p>
          <p className="whitespace-pre-wrap break-words">{h.note}</p>
          <p className="text-xs text-muted-foreground">{date(h.created_at,true)} · {h.author} · остаток на момент записи {rub(h.outstanding)}</p>
        </div>)}
      </section>
    </>}
  </div>}</Result>
}

function Followup({ row,keys,csrf,saved,reload }) {
  const mutation=useMutation(csrf)
  const [kind,setKind]=useState(hasExpectation(row)?row.expectation:'none')
  const [disputed,setDisputed]=useState(row.disputed)
  return <form className="space-y-4" onSubmit={e=>{
    e.preventDefault()
    mutation.send('charge-followup',{...keys,version:row.version,expectation:kind,disputed,...fields(e.currentTarget)},saved)
  }}>
    <Label><Checkbox checked={disputed} onCheckedChange={v=>setDisputed(v===true)} />Есть спор по работе</Label>
    {row.outstanding>0&&<Choice label="Ожидание оплаты" value={kind} onValueChange={setKind} options={Object.entries(promises)} />}
    {kind!=='none'&&<div className="grid gap-3 sm:grid-cols-2">
      <Field label="Ожидаемая сумма, ₽" name="expected_amount" inputMode="decimal" required
        defaultValue={(Math.min(row.expected_amount||row.outstanding,row.outstanding)/100).toFixed(2)} />
      <Field label="Когда ожидаем оплату" name="expected_on" type="date" min={row.charged_on} defaultValue={row.expected_on||''} required />
    </div>}
    <div className="field"><Label htmlFor="followup-note">Основание</Label>
      <Textarea id="followup-note" name="note" maxLength={600} required placeholder="Что согласовано с клиникой" /></div>
    <p className="text-sm text-muted-foreground">Внутренняя запись для владельца и бухгалтера. Долг изменится только при учёте фактической оплаты.</p>
    <Problem>{mutation.error}</Problem>
    <DialogFooter className="sm:flex-wrap">
      {mutation.error&&<Button type="button" variant="outline" onClick={reload}>Сверить остаток</Button>}
      <Button type="submit" disabled={mutation.pending}>Сохранить отметку</Button>
    </DialogFooter>
  </form>
}
