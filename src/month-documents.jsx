import { zonedFormatter } from './lab-time'
import { useEffect, useRef, useState } from 'react'
import { Download, Files } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api, useMutation, useQuery } from './api'
import { Choice, Empty, Field, Heading, Problem, Result, date, docLabels, journalReturn, rub } from './ui'
import { DocumentPaper } from './document-preview'
import { InvoiceBank } from './invoice-bank'

const states={
  partial:'Ждём полного начисления',free:'Без оплаты',other_period:'Начисление за другой месяц',
  later:'Последняя часть начислена позже',included:'В подборке',issued:'Счёт выпущен'
}

function ArchiveDownload({batch,refresh}) {
  const [busy,setBusy]=useState(false)
  const [error,setError]=useState('')
  const active=useRef(null)
  useEffect(()=>()=>active.current?.abort(),[])
  const edition=batch.updated_zip
  const params={id:batch.id,...(edition&&{edition})}
  const href='/api.php?'+new URLSearchParams({action:'journal-month-zip',...params})
  async function download(event) {
    event.preventDefault()
    if (active.current) return
    const request=new AbortController()
    active.current=request
    setBusy(true)
    setError('')
    try {
      const archive=await api('journal-month-zip',params,{signal:request.signal})
      if (request.signal.aborted) return
      const file=document.createElement('a')
      file.href=URL.createObjectURL(archive)
      file.download='dental-'+batch.id.slice(0,8)+(edition?'-'+edition.slice(0,8):'')+'.zip'
      document.body.append(file)
      file.click()
      file.remove()
      setTimeout(()=>URL.revokeObjectURL(file.href),60000)
    } catch (e) {
      if (!request.signal.aborted) setError(e.status?e.message:'Не удалось скачать архив. Проверьте соединение и повторите.')
    } finally {
      active.current=null
      if (!request.signal.aborted) setBusy(false)
    }
  }
  if (error) return <div className="space-y-2">
    <Problem>{error}</Problem>
    <Button size="sm" variant="outline" type="button" onClick={()=>{setError('');refresh()}}>Обновить список</Button>
  </div>
  return <Button asChild size="sm" variant="outline">
    <a download href={href} onClick={download} aria-disabled={busy} aria-busy={busy}>
      <Download/>{busy?'Скачиваем…':edition?'Скачать обновлённый ZIP':'Скачать ZIP'}
    </a>
  </Button>
}

function documentLink(id,back) {
  return '#/documents/'+id+'?from='+encodeURIComponent(back)
}

function DocumentList({batch,refresh,returnTo,focus}) {
  const group=useRef(null)
  useEffect(()=>{
    if (focus) {
      group.current.focus({preventScroll:true})
      group.current.scrollIntoView({block:'center'})
    }
  },[focus])
  const valid=batch.files.every(file=>file.current)
  const sources=new Map(batch.files.filter(f=>f.source_invoice_id).map(f=>[f.source_invoice_id,f]))
  const label=file=>file.source_invoice_id&&['cancelled','corrected'].includes(file.state)?'':file.state==='cancelled'?' · отменён':file.state==='corrected'?' · есть корректировка':
    file.state==='revised'?' · редакция '+file.latest_revision:!file.current?' · проверить':''
  return <div ref={group} tabIndex={-1} className="space-y-3 rounded-lg outline-offset-4" role="group" aria-label="Выпущенный комплект">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <strong>{batch.created_at?date(batch.created_at,true):'Комплект выпущен'}</strong>
      {(valid||batch.updated_zip)&&<ArchiveDownload key={batch.updated_zip||batch.id} batch={batch} refresh={refresh}/>}
    </div>
    {!valid&&(batch.updated_zip?
      <p className="text-sm text-muted-foreground">В архив войдут последние редакции этих документов. Повторно выпускать их не нужно.</p>:
      <p className="text-sm text-amber-800">{batch.files.some(file=>file.state==='cancelled')?
        (sources.size?'Счёт к этим детализациям отменён. Проверьте его в списке ниже.':'В комплекте есть отменённый счёт. Проверьте его в списке ниже.'):
        'Сумму счёта изменили. Откройте счёт и проверьте корректировку перед отправкой.'}</p>)}
    {!!sources.size&&<div className="flex flex-wrap gap-2 text-sm text-muted-foreground">
      Детализации к счетам
      {[...sources.values()].map(file=><a key={file.source_invoice_id} className="table-link"
        href={documentLink(file.source_invoice_id,returnTo+'&batch='+batch.id)}>№ {file.source_invoice_number}
        {file.state==='cancelled'?' · отменён':file.state==='corrected'?' · есть корректировка':''}</a>)}
    </div>}
    <div className="flex flex-wrap gap-2">
      {batch.files.map(file=><a key={file.id} className="rounded-md border px-3 py-1.5 text-sm text-primary hover:underline"
        href={documentLink(file.id,returnTo+'&batch='+batch.id)}>{docLabels[file.kind]} № {file.number}{label(file)}</a>)}
    </div>
  </div>
}

function OrderReview({draft,withActs,withDetails,excluded,toggle,busy,inspect,returnTo}) {
  const jump=(label,content,kind,id)=><Button type="button" variant="link" aria-label={label}
    className="h-auto whitespace-normal p-0 text-left leading-5" disabled={!inspect}
    onClick={()=>inspect(kind,id)}>{content}</Button>
  const skipping=new Set(excluded)
  const eligible=row=>draft.details_only||row.state==='included'||(withActs&&row.handoffs.some(h=>!h.act_id))
  const available=draft.rows.filter(eligible)
  const count=available.filter(row=>!skipping.has(row.id)).length
  return <section className="panel month-orders min-w-0" aria-label="Наряды за месяц">
    <div className="space-y-1 border-b px-4 py-3">
      <h2 className="font-semibold">Наряды · {draft.rows.length}</h2>
      {!!available.length&&<p className="text-sm text-muted-foreground" aria-live="polite">
        В комплекте {count} из {available.length}. Снимите отметку, чтобы отложить {draft.details_only?'детализацию.':'все новые документы наряда.'}
      </p>}
    </div>
    <Table aria-label="Наряды в комплекте документов">
      <TableHeader><TableRow><TableHead>Наряд</TableHead><TableHead>Счёт</TableHead>
        <TableHead>{draft.details_only?'Детализация':'Акты выдачи'}</TableHead></TableRow></TableHeader>
      <TableBody>{draft.rows.map(row=>{
        const skip=skipping.has(row.id)
        return <TableRow key={row.id} className={skip?'bg-muted/40':''}>
          <TableCell>
            <div className="flex items-start gap-2">
              {(eligible(row)||skip)&&<Label className="-m-2 cursor-pointer p-2 max-sm:min-h-11 max-sm:min-w-11 max-sm:justify-center">
                <Checkbox aria-label={'Включить наряд № '+row.number} checked={!skip} disabled={busy}
                  onCheckedChange={v=>toggle(row.id,v===true)}/>
              </Label>}
              <div>
                <a className="table-link font-semibold" href={'#/journal/'+row.id}>№ {row.number}</a>
                <div className="text-xs text-muted-foreground">{row.doctor}</div>
                {skip&&<div className="text-xs font-medium text-amber-800">Отложен</div>}
              </div>
            </div>
          </TableCell>
          <TableCell data-label="Счёт">
            {row.invoice_id?<a className="table-link" href={documentLink(row.invoice_id,returnTo)}>Счёт № {row.invoice_number}</a>:
              row.state==='included'?skip?<span className="text-muted-foreground line-through">{rub(row.amount)}</span>:
                jump('Счёт по наряду № '+row.number,rub(row.amount),'invoice',row.id):
              <span className={['later','partial'].includes(row.state)?'text-amber-800':''}>{states[row.state]}</span>}
            {row.last_charge&&<div className="text-xs text-muted-foreground">
              {row.basis==='ready'?'ОТК':'Выдача'} · {date(row.last_charge)}
              {row.first_charge?.slice(0,7)!==row.last_charge.slice(0,7)&&' · с '+date(row.first_charge)}
            </div>}
            {row.detail_id?<a className="table-link block text-xs" href={documentLink(row.detail_id,returnTo)}>Детализация № {row.detail_number}</a>:
              withDetails&&!skip&&row.state==='included'&&<div>{jump('Детализация наряда № '+row.number,'Детализация','detail',row.id)}</div>}
            {row.detail_blocked&&<div className="text-xs text-amber-800">В счёте есть корректировка. Сверьте сумму перед детализацией.</div>}
          </TableCell>
          {draft.details_only?<TableCell data-label="Детализация">{skip?'Отложена':
            jump('Детализация наряда № '+row.number,'Посмотреть','detail',row.id)}</TableCell>:
          <TableCell data-label="Акты выдачи">{!row.handoffs.length?'Нет выдач':row.handoffs.map(h=>
            <div key={h.id}>{h.act_id?<a className="table-link" href={documentLink(h.act_id,returnTo)}>Акт № {h.act_number}</a>:
              (withActs&&!skip?jump('Акт по наряду № '+row.number+' от '+date(h.day),'Акт','act',h.id):'Пропущен')} <span className="text-xs text-muted-foreground">{date(h.day)}</span></div>)}</TableCell>}
        </TableRow>
      })}</TableBody>
    </Table>
  </section>
}

function paperLabel(paper,index) {
  const s=paper.snapshot
  if (paper.kind==='detail') return 'Детализация · наряд № '+s.order_number+' · '+rub(paper.total)
  if (paper.kind==='act') return 'Акт · № '+s.order_number+' · '+date(s.handoff.handed_on)+' · '+s.handoff.recipient
  return 'Счёт '+(index+1)+' · '+(s.accrual_basis==='ready'?'после ОТК':'при выдаче')+' · '+rub(paper.total)
}

function Papers({draft,index,show,panel,due}) {
  const paper=draft.papers[index]
  return <section ref={panel} tabIndex={-1} className="panel min-w-0 scroll-mt-12 space-y-3 p-4 focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none xl:sticky xl:top-12 xl:max-h-[calc(100dvh-4rem)] xl:overflow-y-auto" aria-label="Предпросмотр комплекта">
    <h2 className="font-semibold">Предпросмотр</h2>
    <Choice label="Документ" value={index} onValueChange={show}
      options={draft.papers.map((p,i)=>[String(i),(i+1)+'. '+paperLabel(p,i)])}/>
    {paper.apply?.length>0&&<p className="text-sm text-muted-foreground">Зачёт аванса · {paper.apply.map(c=>c.reference+' — '+rub(c.amount)).join(', ')}</p>}
    {paper.kind==='invoice'&&due&&<p className="text-sm">Оплатить до {date(due)}</p>}
    <div className="min-w-0 overflow-auto bg-muted/40 p-1 sm:p-3">
      <DocumentPaper snapshot={paper.snapshot} total={paper.total} kind={paper.kind}
        title={paper.kind==='act'?'Акт выдачи':paper.kind==='detail'?'Детализация':'Счёт за '+paper.snapshot.period}/>
    </div>
  </section>
}

function MonthReview({clinic,period,doctor,owner,csrf,mutation,onIssue,progress,setProgress,returnTo,focusBatch}) {
  const [credit,setCredit]=useState(owner&&doctor==='all')
  const [withActs,setActs]=useState(true)
  const [due,setDue]=useState('')
  const [withDetails,setDetails]=useState(false)
  const [supplement,setSupplement]=useState(false)
  const regularExclusions=useState([])
  const detailExclusions=useState([])
  const [excluded,setExcluded]=supplement?detailExclusions:regularExclusions
  const [previous,keep]=useState(null)
  const [selection,selectPaper]=useState(null)
  const panel=useRef(null)
  const params={clinic,period,doctor,...(supplement?{details_only:'1'}:{
    use_credit:credit?'1':'0',with_acts:withActs?'1':'0',...(withDetails&&{with_details:'1'})}),
    ...(excluded.length&&{exclude:excluded})}
  const preview=useQuery('journal-month-documents',params,0,excluded.length?csrf:null)
  const current=preview.dataKey===JSON.stringify(params)
  // Keep the list in place while recalculating. Only the matching server
  // response can enable issue, never the previous totals or selection.
  const updating=!current&&!preview.error
  const display=updating&&previous&&!!previous.details_only===supplement?{data:previous}:
    preview.data&&!!preview.data.details_only!==supplement?{loading:true}:preview
  function show(index) {
    selectPaper({index,version:preview.data.preview_hash})
    if (panel.current) panel.current.scrollTop=0
  }
  function inspect(kind,id) {
    const index=preview.data.papers.findIndex(paper=>paper.kind===kind&&(
      kind==='invoice'?paper.snapshot.orders.some(order=>order.id===id):
      kind==='act'?paper.handoff_id===id:paper.order_id===id))
    if (index<0) return
    show(String(index))
    const node=panel.current
    if (!node) return
    node.focus({preventScroll:true})
    if (node.getBoundingClientRect().top<40||node.getBoundingClientRect().top>window.innerHeight/3)
      node.scrollIntoView({block:'start'})
  }
  function revise(set,value) {
    mutation.setError('')
    if (preview.data) keep(preview.data)
    set(value)
  }
  const toggle=(id,included)=>revise(setExcluded,list=>included?list.filter(x=>x!==id):[...list,id])
  const refresh=()=>{mutation.setError('');preview.refresh()}
  const task=useRef(null)
  useEffect(()=>()=>{task.current=null},[])
  const busy=mutation.pending||progress!==null
  async function issue(draft) {
    if (!current||busy||task.current||draft.bank_check) return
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
    {supplement?<div className="flex flex-wrap items-center justify-between gap-3">
      <div className="min-w-0 flex-1 basis-64"><h2 className="font-semibold">Детализации к выпущенным счетам</h2>
        <p className="mt-1 text-sm text-muted-foreground">По одному документу на наряд. Счета, акты и оплаты останутся прежними.</p></div>
      <Button variant="outline" disabled={busy} onClick={()=>revise(setSupplement,false)}>К счетам и актам</Button>
    </div>:
    <div className="flex flex-wrap gap-x-6 gap-y-3">
      <Label className="leading-normal"><Checkbox checked={withActs} disabled={busy}
        onCheckedChange={v=>revise(setActs,v===true)}/>Включить недостающие акты</Label>
      <Label className="leading-normal"><Checkbox checked={withDetails} disabled={busy}
        onCheckedChange={v=>revise(setDetails,v===true)}/>Добавить детализации к новым счетам</Label>
      {owner&&doctor==='all'?<Label className="leading-normal"><Checkbox checked={credit} disabled={busy}
        onCheckedChange={v=>revise(setCredit,v===true)}/>Зачесть свободный аванс клиники</Label>:
        <p className="text-sm text-muted-foreground">Без зачёта общего аванса клиники</p>}
    </div>}
    {excluded.length>0&&<div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
      <span>Отложено нарядов · {excluded.length}</span>
      <Button variant="link" className="h-auto p-0" disabled={busy} onClick={()=>revise(setExcluded,[])}>Вернуть все</Button>
    </div>}
    <Result state={display}>{draft=><>
      {!supplement&&draft.pending_details>0&&<div className="panel flex flex-wrap items-center justify-between gap-3 p-4 text-sm">
        <span className="min-w-0 flex-1 basis-60">К уже выставленным счетам можно выпустить недостающие детализации.</span>
        <Button variant="outline" disabled={busy||!current} onClick={()=>revise(setSupplement,true)}>
          Подготовить детализации · {draft.pending_details}</Button>
      </div>}
      <div className="grid min-w-0 items-start gap-4 xl:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
        <div className="min-w-0 space-y-4">
          {draft.papers.length?<section className="panel space-y-4 p-4 sm:p-5" aria-label="Состав комплекта">
            <h2 className="flex flex-wrap gap-x-4 gap-y-1 font-semibold" aria-live="polite">
              {updating?'Пересчитываем комплект…':<>
                {!supplement&&<><span>Счета · {draft.invoices}</span><span>Акты · {draft.acts}</span></>}
                {(supplement||withDetails)&&<span>Детализации · {draft.details}</span>}
              </>}
            </h2>
            <InvoiceBank check={draft.bank_check} seller={draft.papers[0].snapshot.seller} csrf={csrf} refresh={refresh}/>
            {draft.invoices>0&&<>
              <dl aria-busy={updating} className={updating?"space-y-2 text-sm opacity-50":"space-y-2 text-sm"}>{[['Сумма счетов',draft.total],['Уже оплачено',draft.paid],['Зачёт аванса',draft.advance],
                ['К оплате',draft.balance]].map(([label,amount])=><div key={label} className="flex flex-wrap justify-between gap-2 last:border-t last:pt-3 last:text-base last:font-semibold">
                  <dt>{label}</dt><dd className="proportional-nums">{rub(amount)}</dd></div>)}</dl>
              <Field label="Оплатить до" type="date" disabled={busy} value={due} onChange={event=>setDue(event.target.value)} />
            </>}
            <Problem>{mutation.error}</Problem>
            <div className="flex flex-wrap gap-2">
              <Button disabled={!current||busy||!!draft.bank_check} onClick={()=>issue(draft)}>
                <Files/><span aria-live="polite">{progress??(supplement?'Выпустить детализации':'Выпустить комплект')}</span></Button>
              <Button variant="outline" disabled={busy||updating} onClick={refresh}>Обновить подборку</Button>
            </div>
          </section>:<div className="panel p-5 text-sm" role="status">{updating?'Пересчитываем комплект…':excluded.length?'В подборке нет документов. Верните наряд, чтобы продолжить.':
            supplement?'Нет недостающих детализаций.':draft.pending_details?'Новых счетов и актов к выпуску нет.':'За этот месяц нет новых документов к выпуску.'}</div>}
          {!!draft.rows.length&&<OrderReview {...{draft,withActs,withDetails,excluded,toggle,busy,returnTo}} inspect={current?inspect:null}/>}
        </div>
        {current&&!!draft.papers.length&&<Papers key={draft.preview_hash} {...{draft,show,panel,due}}
          index={selection?.version===draft.preview_hash?selection.index:'0'}/>}
      </div>
      {!!draft.sets.length&&<section className="panel space-y-4 p-4 sm:p-5"><h2 className="font-semibold">Выпущенные комплекты</h2>
        {draft.sets.map(batch=><DocumentList key={batch.id} batch={batch} refresh={refresh} returnTo={returnTo}
          focus={focusBatch===batch.id}/>)}</section>}
    </>}</Result>
  </div>
}

export function MonthlyDocuments({csrf,owner,params}) {
  const clinics=useQuery('clinics')
  const [clinic,select]=useState(params.get('clinic')||'')
  const [period,choose]=useState(params.get('period')||zonedFormatter('sv-SE',{year:'numeric',month:'2-digit'}).format(new Date()))
  const [doctor,filter]=useState(params.get('doctor')||'all')
  const from=journalReturn(params.get('from'))
  const returnTo='#/documents/preparation?'+new URLSearchParams({mode:'month',clinic,period,doctor,...(from&&{from})})
  const [batch,setBatch]=useState(null)
  const [progress,setProgress]=useState(null)
  const doctors=useQuery(clinic?'clinic-doctors':null,clinic?{clinic,all:'1'}:{})
  const mutation=useMutation(csrf)
  const busy=mutation.pending||progress!==null
  const reset=()=>{mutation.setError('');setBatch(null)}
  return <>
    <Heading title="Документы за месяц" description="Счета по дате начисления и акты по дате выдачи"
      back={from||'#/documents/preparation'} />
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
      {batch?<section className="panel space-y-4 p-5"><DocumentList batch={batch} refresh={reset} returnTo={returnTo}/>
        <Button variant="outline" onClick={reset}>Вернуться к подборке</Button></section>:
        clinic&&period?<MonthReview key={[clinic,period,doctor].join('/')} {...{clinic,period,doctor,owner,csrf,mutation,progress,setProgress,returnTo}}
          focusBatch={params.get('batch')} onIssue={setBatch}/>:
          <p className="text-sm text-muted-foreground">Выберите клинику и месяц. Наряды подберутся автоматически.</p>}
    </div>:<Empty title="Добавьте клинику для подготовки документов"/>}</Result>
  </>
}
