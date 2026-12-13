import { useEffect, useRef, useState } from 'react'
import { Download, Files } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { Choice, Empty, Field, Heading, Problem, Result, date, docLabels, rub } from './ui'
import { DocumentPaper } from './document-preview'
import { InvoiceBank } from './invoice-bank'

const states={
  partial:'Ждём полного начисления',free:'Без оплаты',other_period:'Начисление за другой месяц',
  later:'Последняя часть начислена позже',included:'В подборке',issued:'Счёт выпущен'
}

function DocumentList({batch}) {
  const valid=batch.files.every(file=>file.current)
  return <div className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <strong>{batch.created_at?date(batch.created_at,true):'Комплект выпущен'}</strong>
      {valid?<Button asChild size="sm" variant="outline"><a download href={'/api.php?action=journal-month-zip&id='+batch.id}>
        <Download/>Скачать ZIP</a></Button>:
        <span className="text-sm text-amber-800">Состав изменился. Проверьте версии в реестре.</span>}
    </div>
    <div className="flex flex-wrap gap-2">
      {batch.files.map(file=><a key={file.id} className="rounded-md border px-3 py-1.5 text-sm text-primary hover:underline"
        href={'#/documents/'+file.id}>{docLabels[file.kind]} № {file.number}{!file.current?' · проверить':''}</a>)}
    </div>
  </div>
}

function OrderReview({draft,withActs}) {
  return <section className="panel min-w-0" aria-label="Наряды за месяц">
    <h2 className="border-b px-4 py-3 font-semibold">Наряды · {draft.rows.length}</h2>
    <Table>
      <TableHeader><TableRow><TableHead>Наряд</TableHead><TableHead>Счёт</TableHead><TableHead>Акты выдачи</TableHead></TableRow></TableHeader>
      <TableBody>{draft.rows.map(row=><TableRow key={row.id}>
        <TableCell><a className="table-link font-semibold" href={'#/journal/'+row.id}>№ {row.number}</a>
          <div className="text-xs text-muted-foreground">{row.doctor}</div></TableCell>
        <TableCell data-label="Счёт">
          {row.invoice_id?<a className="table-link" href={'#/documents/'+row.invoice_id}>Счёт № {row.invoice_number}</a>:
            <span className={['later','partial'].includes(row.state)?'text-amber-800':''}>{states[row.state]}</span>}
          {row.last_charge&&<div className="text-xs text-muted-foreground">
            {row.basis==='ready'?'ОТК':'Выдача'} · {date(row.last_charge)}
            {row.first_charge?.slice(0,7)!==row.last_charge.slice(0,7)&&' · с '+date(row.first_charge)}
          </div>}
        </TableCell>
        <TableCell data-label="Акты выдачи">{!row.handoffs.length?'Нет выдач':row.handoffs.map(h=>
          <div key={h.id}>{h.act_id?<a className="table-link" href={'#/documents/'+h.act_id}>Акт № {h.act_number}</a>:
            (withActs?'В подборке':'Пропущен')} <span className="text-xs text-muted-foreground">{date(h.day)}</span></div>)}</TableCell>
      </TableRow>)}</TableBody>
    </Table>
  </section>
}

function paperLabel(paper,index) {
  const s=paper.snapshot
  if (paper.kind==='act') return 'Акт · № '+s.order_number+' · '+date(s.handoff.handed_on)+' · '+s.handoff.recipient
  return 'Счёт '+(index+1)+' · '+(s.accrual_basis==='ready'?'после ОТК':'при выдаче')+' · '+rub(paper.total)
}

function Papers({draft}) {
  const [index,show]=useState('0')
  const paper=draft.papers[index]
  return <section className="panel min-w-0 space-y-3 p-4" aria-label="Предпросмотр комплекта">
    <h2 className="font-semibold">Предпросмотр</h2>
    <Choice label="Документ" value={index} onValueChange={show}
      options={draft.papers.map((p,i)=>[String(i),(i+1)+'. '+paperLabel(p,i)])}/>
    {paper.apply?.length>0&&<p className="text-sm text-muted-foreground">Зачёт аванса · {paper.apply.map(c=>c.reference+' — '+rub(c.amount)).join(', ')}</p>}
    <div className="min-w-0 overflow-auto bg-muted/40 p-1 sm:p-3">
      <DocumentPaper snapshot={paper.snapshot} total={paper.total} kind={paper.kind}
        title={paper.kind==='act'?'Акт выдачи':'Счёт за '+paper.snapshot.period}/>
    </div>
  </section>
}

function MonthReview({clinic,period,doctor,owner,csrf,mutation,onIssue,progress,setProgress}) {
  const [credit,setCredit]=useState(owner&&doctor==='all')
  const [withActs,setActs]=useState(true)
  const [due,setDue]=useState('')
  const params={clinic,period,doctor,use_credit:credit?'1':'0',with_acts:withActs?'1':'0'}
  const preview=useQuery('journal-month-documents',params)
  const refresh=()=>{mutation.setError('');preview.refresh()}
  const task=useRef(null)
  useEffect(()=>()=>{task.current=null},[])
  const busy=mutation.pending||progress!==null
  async function issue(draft) {
    if (busy||task.current||draft.bank_check) return
    const token=Symbol()
    task.current=token
    const command={...params,pay_due_on:draft.invoices?due:'',preview_hash:draft.preview_hash}
    try {
      const count=draft.papers.length
      if (count>draft.step) {
        for (let offset=0;offset<count;offset+=draft.step) {
          setProgress('Подготовка PDF · '+offset+' из '+count)
          const part=await mutation.send('journal-month-prepare',{...command,offset})
          if (!part||task.current!==token) return
          if (part.offset!==Math.min(offset+draft.step,count)||part.count!==count) {
            mutation.setError('Обновите подборку перед выпуском.')
            return
          }
          command.preparation=part.preparation
        }
      }
      setProgress('Выпускаем комплект…')
      await mutation.send('journal-month-issue',command,onIssue)
    } finally {
      task.current=null
      setProgress(null)
    }
  }
  return <div className="space-y-4">
    <div className="flex flex-wrap gap-x-6 gap-y-3">
      <Label className="leading-normal"><Checkbox checked={withActs} disabled={busy}
        onCheckedChange={v=>{mutation.setError('');setActs(v===true)}}/>Включить недостающие акты</Label>
      {owner&&doctor==='all'?<Label className="leading-normal"><Checkbox checked={credit} disabled={busy}
        onCheckedChange={v=>{mutation.setError('');setCredit(v===true)}}/>Зачесть свободный аванс клиники</Label>:
        <p className="text-sm text-muted-foreground">Без зачёта общего аванса клиники</p>}
    </div>
    <Result state={preview}>{draft=>preview.dataKey!==JSON.stringify(params)?null:<>
      <div className="grid min-w-0 items-start gap-4 xl:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
        <div className="min-w-0 space-y-4">
          {draft.papers.length?<section className="panel space-y-4 p-4 sm:p-5" aria-label="Состав комплекта">
            <h2 className="font-semibold">Счета · {draft.invoices} · Акты · {draft.acts}</h2>
            <InvoiceBank check={draft.bank_check} seller={draft.papers[0].snapshot.seller} csrf={csrf} refresh={refresh}/>
            {draft.invoices>0&&<>
              <dl className="space-y-2 text-sm">{[['Сумма счетов',draft.total],['Уже оплачено',draft.paid],['Зачёт аванса',draft.advance],
                ['К оплате',draft.balance]].map(([label,amount])=><div key={label} className="flex flex-wrap justify-between gap-2 last:border-t last:pt-3 last:text-base last:font-semibold">
                  <dt>{label}</dt><dd className="tabular-nums">{rub(amount)}</dd></div>)}</dl>
              <Field label="Оплатить до" type="date" disabled={busy} value={due} onChange={event=>setDue(event.target.value)} />
            </>}
            <Problem>{mutation.error}</Problem>
            <div className="flex flex-wrap gap-2">
              <Button disabled={busy||!!draft.bank_check} onClick={()=>issue(draft)}>
                <Files/><span aria-live="polite">{progress??'Выпустить комплект'}</span></Button>
              <Button variant="outline" disabled={busy} onClick={refresh}>Обновить подборку</Button>
            </div>
          </section>:<div className="panel p-5 text-sm" role="status">За этот месяц нет новых документов к выпуску.</div>}
          {!!draft.rows.length&&<OrderReview draft={draft} withActs={withActs}/>}
        </div>
        {!!draft.papers.length&&<Papers key={draft.preview_hash} draft={draft}/>}
      </div>
      {!!draft.sets.length&&<section className="panel space-y-4 p-4 sm:p-5"><h2 className="font-semibold">Выпущенные комплекты</h2>
        {draft.sets.map(batch=><DocumentList key={batch.id} batch={batch}/>)}</section>}
    </>}</Result>
  </div>
}

export function MonthlyDocuments({csrf,owner,params}) {
  const clinics=useQuery('clinics')
  const [clinic,select]=useState(params.get('clinic')||'')
  const [period,choose]=useState(params.get('period')||new Intl.DateTimeFormat('sv-SE',{
    timeZone:'Asia/Yekaterinburg',year:'numeric',month:'2-digit'}).format(new Date()))
  const [doctor,filter]=useState('all')
  const [batch,setBatch]=useState(null)
  const [progress,setProgress]=useState(null)
  const doctors=useQuery(clinic?'clinic-doctors':'session',clinic?{clinic,all:'1'}:{})
  const mutation=useMutation(csrf)
  const busy=mutation.pending||progress!==null
  const reset=()=>{mutation.setError('');setBatch(null)}
  return <>
    <Heading title="Документы за месяц" description="Счета по дате начисления и акты по дате выдачи" back="#/documents/preparation" />
    <Result state={clinics}>{rows=>rows.length?<div className="space-y-4">
      <section className="panel grid gap-4 p-4 sm:grid-cols-2 sm:p-5 lg:grid-cols-[1.25fr_0.8fr_1fr]">
        <Choice label="Клиника" value={clinic} disabled={busy} options={rows.map(c=>[c.id,c.name])}
          onValueChange={v=>{reset();select(v);filter('all')}}/>
        <Field label="Месяц" type="month" min="2000-01" max="2099-12" value={period} disabled={busy}
          onChange={event=>{reset();choose(event.target.value)}}/>
        {clinic&&<Result state={doctors}>{list=><Choice label="Врач" value={doctor} disabled={busy}
          options={[[ 'all','Все врачи' ],...(Array.isArray(list)?list:[]).map(d=>[d.id,d.name+(d.active===false?' · архив':'')])]}
          onValueChange={v=>{reset();filter(v)}}/>}</Result>}
      </section>
      {batch?<section className="panel space-y-4 p-5"><DocumentList batch={batch}/>
        <Button variant="outline" onClick={reset}>Вернуться к подборке</Button></section>:
        clinic&&period?<MonthReview key={[clinic,period,doctor].join('/')} {...{clinic,period,doctor,owner,csrf,mutation,progress,setProgress}} onIssue={setBatch}/>:
          <p className="text-sm text-muted-foreground">Выберите клинику и месяц. Наряды подберутся автоматически.</p>}
    </div>:<Empty title="Добавьте клинику для подготовки документов"/>}</Result>
  </>
}
