import { DeliveryChoice, useDelivery } from './delivery-point'
import { useEffect, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { WorkFields, checkWorks, draftWork, hasWork, makeWork, quantity } from './journal-works'
import { ReceivedFiles } from './incoming-scans'
import { DirectScan } from './direct-scan'
import { DentalIntake } from './dental-projects'
import { LeadChoice } from './order-leads'
import { Readiness } from './readiness'
import { api, useMutation, useQuery } from './api'
import { Choice, Field, Heading, Problem, Result, date, fields, rub } from './ui'
import { SamplePlan, samplePayload, mappedSamples } from './samples'
import { OneTimePrice } from './one-time-price'
import { estimate, percentText, percentValue, ruleText } from './journal-amounts'

export const priceSources={doctor:'Тариф врача',contract:'Договор клиники',discount:'Скидка клиники',catalog:'Общий прайс',manual:'Вручную',override:'Особая цена'}
const choices=rows=>rows.map(row=>[row.id,rows.some(other=>other.id!==row.id&&other.name===row.name)
  ?[row.name,row.specialty||row.address||row.inn,row.id.slice(0,6)].filter(Boolean).join(' · '):row.name])

function DoctorStart({recent,pick}) {
  const [term,setTerm]=useState('')
  const [query,setQuery]=useState('')
  useEffect(()=>{
    const timer=setTimeout(()=>setQuery(term.trim()),180)
    return ()=>clearTimeout(timer)
  },[term])
  const search=useRef(null)
  function navigate(event) {
    if (event.nativeEvent.isComposing||event.altKey||event.metaKey||event.ctrlKey||!term.trim()) return
    const input=search.current
    if (event.key==='Escape') {
      event.preventDefault()
      setTerm('')
      input.focus()
      return
    }
    // Only the results mounted for the current text can be selected. A new
    // keystroke removes the previous query, including during the debounce.
    const options=Array.from(event.currentTarget.querySelectorAll('[data-doctor-result]'))
    if (event.key==='Enter'&&event.repeat) { event.preventDefault();return }
    if (event.key==='Enter'&&event.target===input) {
      event.preventDefault()
      if (options.length===1) options[0].click()
      else options[0]?.focus()
      return
    }
    if (!options.length||!['ArrowDown','ArrowUp'].includes(event.key)) return
    event.preventDefault()
    const index=options.indexOf(event.target)
    const next=index<0?(event.key==='ArrowDown'?0:options.length-1):index+(event.key==='ArrowDown'?1:-1)
    const target=options[next]||input
    target.focus()
  }
  return <div className="space-y-2 border-t pt-4" onKeyDown={navigate}>
    <Label htmlFor="doctor-lookup">Найти врача</Label>
    <Input ref={search} id="doctor-lookup" type="search" autoComplete="off" maxLength={100} value={term}
      placeholder="Фамилия врача, клиника или ИНН" onChange={event=>setTerm(event.target.value)} />
    {term.trim()?query===term.trim()&&<DoctorMatches key={query} query={query} pick={pick} />:<DoctorOptions results={recent} pick={pick} />}
  </div>
}

function DoctorMatches({query,pick}) {
  const found=useQuery('journal-suggestions',{q:query})
  return <DoctorOptions results={found} pick={pick} searching />
}

function DoctorOptions({results,pick,searching=false}) {
  return <Result state={results}>{data=><div className="flex flex-wrap gap-2">
      {!searching&&data.clinics?.length>0&&<>
        <p className="w-full text-sm text-muted-foreground">Недавние клиники</p>
        {data.clinics.map(c=><Button variant="outline" type="button" className="h-auto min-h-11 max-w-full whitespace-normal text-left [overflow-wrap:anywhere]"
          key={c.id} onClick={()=>pick({clinic_id:c.id,id:''})}>
          {[c.name,c.inn&&'ИНН '+c.inn,data.clinics.some(x=>x.id!==c.id&&x.name===c.name)&&c.id.slice(0,6)].filter(Boolean).join(' · ')}
        </Button>)}
      </>}
      {!searching&&data.doctors.length>0&&<p className="w-full text-sm text-muted-foreground">Недавние врачи</p>}
      {searching&&!data.doctors.length&&<p className="text-sm text-muted-foreground">Врач не найден. Уточните фамилию или выберите клинику.</p>}
      {searching&&data.doctors.length>1&&<p role="status" className="w-full text-sm text-muted-foreground">Выберите врача и проверьте клинику. Стрелки перемещают фокус, Enter подтверждает выбор.</p>}
      {data.doctors.map(d=><Button data-doctor-result={searching?d.id:undefined} variant="outline" type="button" className="h-auto min-h-11 max-w-full whitespace-normal text-left [overflow-wrap:anywhere]" key={d.id} onClick={()=>pick(d)}>
        {[d.name,d.specialty,d.clinic,d.inn&&'ИНН '+d.inn,data.doctors.some(x=>x.id!==d.id&&x.name===d.name&&x.clinic===d.clinic)&&d.id.slice(0,6)].filter(Boolean).join(' · ')}
      </Button>)}
    </div>}</Result>
}

export function NewJournalOrder({owner,csrf,draft,params,controls,priceItem,incoming}) {
  const clinics=useQuery('clinics')
  const recent=useQuery('journal-suggestions')
  const clinicField=useRef(null)
  const [pickup,setPickup]=useState(()=>incoming?null:params.get('pickup')||draft.current.pickup||null)
  const [clinic,setClinic]=useState(incoming?.clinic_id||draft.current.clinic||((pickup||priceItem)&&params.get('clinic'))||'')
  const focusClinic=useRef(false)
  useEffect(()=>{
    if (focusClinic.current&&clinicField.current) {
      focusClinic.current=false
      clinicField.current.focus()
    }
  },[clinic,clinics.data])
  const [fromPrice,setFromPrice]=useState(priceItem)
  const [scan,setScan]=useState(null)
  const canAttach=!incoming&&!pickup&&!draft.current.project_id&&(!fromPrice||!!clinic)
  const disabled=draft.busy||!!draft.error||!!clinic&&!draft.ready()
  function dropFiles(e) {
    if (!e.dataTransfer.files.length) return
    e.preventDefault()
    if (canAttach&&!scan&&!draft.busy&&!draft.error) setScan({files:Array.from(e.dataTransfer.files)})
  }
  const [next,setNext]=useState('')
  function changeClinic(value,keep=false) {
    if (pickup&&clinic&&value!==clinic) {
      setPickup(null)
      if (!draft.id) window.history.replaceState(window.history.state,'','#/journal/new?fresh=1')
    }
    const works=(draft.current.works||[]).filter(row=>row.item).map(({item,kind,teeth,quantity})=>makeWork({item,kind,teeth,quantity}))
    draft.current=keep&&works.length?{clinic:value,works}:{clinic:value}
    if (clinic) setFromPrice(null)
    setNext('')
    setClinic(value)
  }
  const clinicSelect=<Result state={clinics}>{rows=>rows.length?
        <Choice disabled={!!incoming} triggerRef={clinicField} label="Клиника" options={choices(rows)} value={clinic} onValueChange={value=>{
          if (clinic&&value!==clinic) setNext(value)
          else if (!clinic) changeClinic(value)
        }} />:
        <a className="table-link" href="#/clinics">Добавить клинику</a>}</Result>
  return <>
    <Heading title="Новый наряд" back={incoming?'#/messages/incoming?scan='+incoming.id:pickup?'#/logistics/'+pickup:'#/'} description="Работа, исходники и выдача">
      {canAttach&&<DirectScan draft={draft} csrf={csrf} selection={scan} select={setScan} disabled={disabled}/>}
    </Heading>
    <fieldset disabled={draft.busy} className="order-entry panel min-w-0 space-y-4 p-4 sm:p-5"
      onDragOver={e=>{if (e.dataTransfer.types.includes('Files')) e.preventDefault()}} onDrop={dropFiles}>
      {controls}
      {!clinic&&fromPrice&&<p className="text-sm">Из прайса · <strong>{fromPrice.name}</strong></p>}
      {!clinic&&clinicSelect}
      {!clinic&&<DoctorStart recent={recent} pick={row=>{
        draft.current={clinic:row.clinic_id,doctor:row.id}
        focusClinic.current=true
        setClinic(row.clinic_id)
      }} />}
      {clinic&&<ClinicFields clinicSelect={clinicSelect} incoming={incoming} key={clinic} priceItem={fromPrice} clinic={clinic} owner={owner} csrf={csrf} draft={draft} recent={recent.data?.works}
        pickup={pickup} presetBranch={pickup?params.get('branch')||draft.current.branch:null}
        presetDoctor={pickup?params.get('doctor')||draft.current.doctor:null} />}
      <Dialog open={!!next} onOpenChange={open=>{if(!open)setNext('')}}>
        <DialogContent>
          <DialogHeader><DialogTitle>Сменить клинику?</DialogTitle>
            <DialogDescription>Номер клиники, врач, филиал, забор, контакты, описание работ, комментарии, исходники, оттенок и срок будут очищены. Можно оставить только работы, количество и номера зубов. Разовые цены сбросятся. Тариф пересчитается для новой клиники.</DialogDescription>
          </DialogHeader>
          <DialogFooter className="flex-wrap">
            <Button variant="ghost" onClick={()=>setNext('')}>Отмена</Button>
            {!draft.current.project_id&&!draft.current.works?.some(w=>w.fdi_entry)&&draft.current.works?.some(w=>w.item)&&<Button variant="outline" onClick={()=>changeClinic(next,true)}>Оставить состав без описаний</Button>}
            <Button onClick={()=>changeClinic(next)}>Очистить форму</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </fieldset>
  </>
}

function useClinicReference(clinic,initial) {
  const [reference,setReference]=useState(initial||'')
  const [result,setResult]=useState(null)
  const [confirmed,confirm]=useState(false)
  const [version,refresh]=useState(0)
  const input=useRef(null)
  const value=reference.trim()
  useEffect(()=>{
    if (!value) return
    const controller=new AbortController()
    const {signal}=controller
    const timer=setTimeout(async()=>{
      try {
        const data=await api('journal-reference',{clinic,reference:value},{signal})
        if (!signal.aborted) setResult(data)
      } catch (error) {
        if (!signal.aborted) setResult({error:error.message})
      }
    },220)
    return ()=>{clearTimeout(timer);controller.abort()}
  },[clinic,value,version])
  function reset() {
    setResult(null)
    confirm(false)
    refresh(n=>n+1)
  }
  return {input,reference,result,confirmed,confirm,
    change:next=>{setReference(next);reset()},
    retry:()=>{reset();input.current?.scrollIntoView({block:'center'});input.current?.focus()},
    ready:!value||!!result?.matches&&(!result.matches.length||confirmed),
    payload:{reference,reference_confirmation:confirmed?result?.confirmation:null}}
}

function ReferenceField({check}) {
  const {input,reference,change,result,confirmed,confirm,retry}=check
  return <div className="min-w-0 space-y-2">
    <div className="field sm:max-w-sm">
      <Label htmlFor="clinic-reference">Номер клиники</Label>
      <Input id="clinic-reference" ref={input} value={reference} autoComplete="off" maxLength={80}
        placeholder="Если есть · без ФИО пациента" onChange={event=>change(event.target.value)} />
    </div>
    <div className="text-sm" aria-live="polite">
      {reference.trim()&&!result&&<p className="text-muted-foreground">Проверяем номер…</p>}
      {result?.error&&<><Problem>{result.error}</Problem><Button variant="outline" type="button" onClick={retry}>Повторить проверку</Button></>}
      {!!result?.matches?.length&&<div className="space-y-3 rounded-lg border bg-muted/40 p-3">
        <p className="font-medium">В этой клинике уже есть наряд с таким номером</p>
        <ul className="space-y-2">{result.matches.map(row=><li key={row.id}>
          <a className="table-link" href={'#/journal/'+row.id}>Открыть наряд № {row.number}</a>
          <span className="text-muted-foreground"> · {row.doctor} · срок {date(row.due_on)} · {row.case_code}</span>
        </li>)}</ul>
        <Label className="flex items-center gap-2"><Checkbox checked={confirmed} onCheckedChange={v=>confirm(v===true)} />
          Это отдельный случай</Label>
      </div>}
    </div>
  </div>
}

function ClinicFields({clinicSelect,incoming,priceItem,clinic,owner,csrf,draft,pickup,presetBranch,presetDoctor,recent}) {
  const branches=useQuery('clinic-branches',{clinic,suggest_handover:1})
  const doctors=useQuery('clinic-doctors',{clinic})
  const saved=pickup&&draft.current.pickup!==pickup?{}:draft.current
  const [approval,setApproval]=useState(null)
  const [doctor,setDoctor]=useState(incoming?.doctor_id||saved.doctor||(pickup&&presetDoctor)||'')
  const [branch,setBranch]=useState(incoming?.branch_id||saved.branch||(pickup&&presetBranch)||'')
  // Seed the editable form only once. Never reapply parsed text over saved edits.
  const proposal=incoming&&!saved.incoming_id?incoming.proposal:null
  const [works,setWorks]=useState(()=>saved.works?.map(row=>makeWork(row))||
    (proposal?.works.length?proposal.works.map(row=>makeWork(row)):[makeWork(priceItem?{item:priceItem}:saved,!!pickup)]))
  const [current,select]=useState(works[0].key)
  const [project,setProject]=useState(saved.project_id||null)
  function applyProject(row) {
    const next=row?row.mapping.map(entry=>makeWork({...entry,material:entry.item.material||entry.material})):[makeWork()]
    setWorks(next)
    select(next[0].key)
    setPlan({})
    setProject(row?.id||null)
  }
  const [due,setDue]=useState(saved.due||proposal?.due||'')
  const [available,setAvailable]=useState(saved.available_at||'')
  const [lead,setLead]=useState(saved.lead_id||null)
  const [title,setTitle]=useState(saved.title||'')
  const [priority,setPriority]=useState(saved.priority||'normal')
  const [more,setMore]=useState(!!title||priority==='urgent')
  const extra={...(title.trim()&&{title:title.trim()}),...(priority==='urgent'&&{priority})}
  const check=useClinicReference(clinic,saved.reference)
  const {reference}=check
  const delivery=useDelivery(saved,'self')
  const {mode,to}=delivery
  const [plan,setPlan]=useState(()=>{
    if (!saved.plan) return pickup?{mode:'existing'}:{}
    if (saved.works||!saved.plan.mapping) return saved.plan
    const mapping=Object.fromEntries(Object.entries(saved.plan.mapping).map(([label,ids])=>[works[0].key+'-'+label,ids]))
    return {...saved.plan,mapping}
  })
  const lastQuote=useRef(null)
  useEffect(()=>{
    if (!branch&&branches.data?.length===1) setBranch(branches.data[0].id)
  },[branch,branches.data])
  useEffect(()=>{
    draft.update({clinic,doctor,branch,works:works.map(draftWork),due,mode,...extra,...delivery.payload,plan,pickup,reference,...(lead&&{lead_id:lead}),...(available&&{available_at:available}),
      ...(project&&{project_id:project}),...(incoming&&{incoming_id:incoming.id,incoming_revision:incoming.revision})})
  },[draft,clinic,doctor,branch,works,due,mode,to,plan,pickup,reference,lead,available,project,incoming,title,priority])
  const unavailable=!!(branch&&branches.data&&!branches.data.some(row=>row.id===branch))
  const archived=!!(doctor&&doctors.data&&!doctors.data.some(row=>row.id===doctor))
  const site=unavailable?'':branch
  const [quoted,setQuoted]=useState(null)
  const checked=checkWorks(works,quoted)
  const {units,rows}=checked
  const selectedWorks=works.filter(w=>w.item)
  function changePrice(index,prices) {
    setWorks(works.map(w=>w===selectedWorks[index]?{...w,one_time:prices.length?prices:undefined}:w))
  }
  const pricedRows=rows.map((row,i)=>selectedWorks[i].one_time?{...row,one_time:selectedWorks[i].one_time}:row)
  const kinds=units.map(u=>u.kind)
  const unitKeys=units.map(u=>u.key)
  const physical=kinds.some(k=>k==='physical'||k==='both')||works.some(w=>['physical','both'].includes(w.input))
  const hasScan=kinds.some(k=>k==='digital'||k==='both')
  const sourceKey=incoming?JSON.stringify([incoming.revision,doctor,branch,due,works]):null
  useEffect(()=>{
    if (approval&&approval!==sourceKey) setApproval('')
  },[approval,sourceKey])
  const reviewed=!!sourceKey&&approval===sourceKey
  const unresolved=incoming&&works.length>1&&works.some(row=>!hasWork(row))
  const ready=(!incoming||reviewed&&hasScan&&!unresolved)&&!!branches.data&&!unavailable&&(!branches.data.length||site)&&delivery.ready(site,branches.data)&&(!physical||mappedSamples(plan,unitKeys,kinds))&&
    due&&!checked.invalidWork&&!checked.invalidFdi&&rows.length>0
  const ids=[...new Set(rows.map(row=>row.catalog_id))].join(',')
  return <>
    <div className="entry-layout">
    <div className="entry-details grid content-start gap-4 sm:grid-cols-2">
      <div className="col-span-full min-w-0">{clinicSelect}</div>
      <Result state={doctors}>{rows=>rows.length?
        <Choice disabled={!!incoming?.doctor_id} label="Врач" value={archived?'':doctor} onValueChange={v=>{
          setDoctor(v)
          if (plan.mode==='existing') setPlan({mode:'existing'})
        }} options={choices(rows)} />:
        <a className="table-link" href={'#/clinics/'+clinic+'?mode=doctors'}>Добавить врача</a>}</Result>
      <Result state={branches}>{rows=>rows.length?
        <Choice disabled={!!incoming?.branch_id} label="Филиал" value={site} onValueChange={v=>{setBranch(v);setPlan({});if (to) delivery.setTo({...to,confirmed:false})}} options={choices(rows)} />:
        <p className="self-end text-muted-foreground">Без филиала</p>}</Result>
      {archived&&<div className="sm:col-span-2"><Problem>Врач из черновика недоступен. Выберите действующего врача для расчёта.</Problem></div>}
      {unavailable&&<div className="space-y-2 sm:col-span-2">
        <Problem>Сохранённый филиал недоступен. Проверьте адрес и условия получения образцов.</Problem>
        {!branches.data.length&&<Button variant="outline" onClick={()=>{setBranch('');delivery.change('self');setPlan({})}}>Убрать филиал и данные забора</Button>}
      </div>}
      <div className="entry-pair contents">
      <DeliveryChoice state={delivery} clinic={clinic} origin={branches.data?.find(b=>b.id===site)} rows={branches.data||[]} />
      <Field label="Срок" type="date" value={due} onChange={e=>setDue(e.target.value)} />
      </div>
      <ReferenceField check={check} />
      <LeadChoice value={lead} onChange={setLead}/>
      <div className="col-span-full space-y-3">
        <Button type="button" size="sm" variant="outline" aria-expanded={more} aria-controls="journal-extra"
          onClick={()=>setMore(!more)}>Дополнительно</Button>
        <div id="journal-extra" hidden={!more}>
          <div className="space-y-3">
            <Field label="Название заказа" placeholder="По названию работы" value={title} onChange={event=>setTitle(event.target.value)} maxLength={160}/>
            <Choice label="Приоритет" value={priority} onValueChange={setPriority} options={[[ 'normal','Обычный' ],[ 'urgent','Срочный' ]]}/>
          </div>
        </div>
      </div>
    </div>
    <div className="entry-work space-y-4">
    {incoming&&<section className="space-y-3 border-y py-4">
      <h2 className="font-semibold">Задание врача</h2>
      <p className="whitespace-pre-wrap text-sm [overflow-wrap:anywhere]">{incoming.assignment}</p>
      {!!incoming.proposal?.warnings.length&&<ul className="space-y-1 text-sm text-amber-800">{incoming.proposal.warnings.map((w,i)=><li key={i}>{w}</li>)}</ul>}
      <ReceivedFiles row={incoming}/>
      {unresolved&&<Problem>Выберите работу для каждой строки или уберите лишние строки.</Problem>}
      {!!units.length&&!hasScan&&<Problem>Выберите скан как исходник хотя бы одной работы.</Problem>}
    </section>}
    <WorkFields works={works} update={setWorks} current={current} select={select} checked={checked} rates={quoted} locked={!!project}
      owner={owner} clinic={clinic} doctor={doctor} csrf={csrf} pickup={pickup} recent={recent} />
    </div>
    </div>
    {!pickup&&!incoming&&<DentalIntake clinic={clinic} csrf={csrf} projectId={project} filled={works.some(hasWork)}
      onAttach={applyProject} onRemove={()=>applyProject(null)}/>}
    {physical&&branches.data?.length>0&&!site&&<p className="text-sm text-muted-foreground">
      Выберите филиал, чтобы указать, как получить слепки и модели.</p>}
    {physical&&branches.data&&!unavailable&&(!branches.data.length||site)&&<SamplePlan key={site} clinic={clinic} doctor={doctor} allowPending
      branch={branches.data.find(b=>b.id===site)} plan={plan} change={setPlan} units={units.map(u=>u.title)} unitKeys={unitKeys} kinds={kinds}
      pickup={pickup&&site===presetBranch?pickup:null} />}
    {ids&&!checked.invalidFdi&&branches.data&&!unavailable&&<Readiness owner={owner} csrf={csrf} clinic={clinic} branch={site} rows={rows}
      plan={plan} mode={mode} to={to} due={due} setDue={setDue} available={available} setAvailable={setAvailable}/>}
    {ids&&doctor&&!archived?<Quote key={doctor+ids} owner={owner} csrf={csrf} invalidFdi={checked.invalidFdi} ready={ready&&check.ready} draft={draft} lastQuote={lastQuote} onQuote={setQuoted}
      review={incoming&&<div className="space-y-2 border-t pt-3">
        <Label className="flex items-center gap-2"><Checkbox checked={reviewed} onCheckedChange={v=>setApproval(v===true?sourceKey:null)}/>Скан, задание и состав наряда проверены</Label>
        <p className="text-sm text-muted-foreground">Вы подтверждаете состав заявки. Перед началом работ владелец отдельно согласует версию скана.</p>
        {approval!==null&&!reviewed&&<p className="text-sm text-amber-800">Данные наряда изменились. Сверьте их с заданием ещё раз.</p>}
      </div>}
      recheck={check.retry} changePrice={changePrice} missing={checked.missing}
      scope={{clinic,doctor_id:doctor,catalog_ids:ids}}
      details={{...extra,...(incoming&&{incoming_id:incoming.id,incoming_revision:incoming.revision,incoming_reviewed:reviewed}),
        branch:site,...delivery.payload,works:pricedRows,due_on:due,lead_id:lead,...check.payload,...(project&&{project_id:project}),
        ...(physical?{samples:samplePayload(plan,unitKeys,kinds)}:{}),handover_mode:mode}} />:
      <p className="text-sm text-muted-foreground">Для расчёта выберите врача и работу из каталога.</p>}
  </>
}

function Quote({owner,csrf,scope,details,ready,invalidFdi,draft,lastQuote,recheck,onQuote,changePrice,review,missing}) {
  const quote=useQuery('journal-quote',scope)
  const breakdown=useRef(null)
  const notice=useRef(null)
  const save=useMutation(csrf)
  const change=useMutation(csrf)
  const [previous]=useState(()=>lastQuote.current)
  const [outdated,setOutdated]=useState(null)
  const [proposal,setProposal]=useState(null)
  useEffect(()=>{
    if (quote.data) lastQuote.current=quote.data
    onQuote(quote.data)
  },[lastQuote,quote.data,onQuote])
  const [selected,setSelected]=useState(details.works[0].catalog_id)
  // An owner decision belongs only to the current composition and quote.
  const [waivers,setWaivers]=useState({})
  const composition=JSON.stringify(details.works.map(w=>[w.catalog_id,w.kind,w.teeth,w.quantity,w.work_content]))
  useEffect(()=>setWaivers({}),[composition,quote.data])
  const [direction,setDirection]=useState('default')
  const [percent,setPercent]=useState('')
  const [reason,setReason]=useState('')
  useEffect(()=>{
    setDirection('default')
    setReason('')
    setPercent('')
  },[composition,quote.data])
  const total=rates=>estimate(details.works,rates).amount
  const oldRates=previous&&details.works.every(w=>previous[w.catalog_id]&&previous[w.catalog_id].doctor_id!==scope.doctor_id)?previous:null
  function compare(failure,rates,values=null,amount=null) {
    if (values) setProposal(values)
    if (failure.status!==409) return
    setOutdated({rates,rate:!!values,amount})
    quote.refresh()
  }
  useEffect(()=>{
    if (save.error||change.error||outdated) notice.current?.scrollIntoView({block:'center'})
  },[save.error,change.error,outdated,quote.data])
  function resolve(keep) {
    if (!keep) setProposal(null)
    setOutdated(null)
    change.setError('')
    save.setError('')
  }
  return <section className="entry-prices space-y-3 border-t pt-4">
    <Result state={quote}>{rates=>{
      if (invalidFdi) return <div className="flex flex-wrap items-center justify-between gap-3">
        <p role="status" className="text-sm text-muted-foreground">Для расчёта проверьте состав работ.</p>
        {details.works.length>1&&<Button type="button" size="sm" variant="ghost"
          onClick={quote.refresh}>Сверить работы с каталогом</Button>}
        <Button type="button" disabled>Принять наряд</Button>
      </div>
      const q=rates[selected]
      const free=index=>owner&&rates[details.works[index].catalog_id].can_waive&&waivers[index]!==undefined
      const manual=direction!=='default'
      const value=direction==='none'?0:percentValue(percent)
      const bp=manual&&value!=null?(direction==='discount'?-value:value):null
      const calc=estimate(details.works,rates,free,bp)
      const canChange=owner||(q.max_discount>0&&q.clinic_bp<=0&&q.max_discount>-q.clinic_bp)
      const problem=manual&&(!canChange||!calc.eligible)?'Нет работ, на которые можно применить корректировку.':
        manual&&value==null?'Укажите процент с точностью до двух знаков.':
        bp<=-10000?'Для бесплатной работы укажите основание по каждой позиции.':
        manual&&bp===q.clinic_bp?'Процент совпадает с правилом клиники. Выберите «По прайсу».':
        manual&&!owner&&(value>q.max_discount||bp>=q.clinic_bp)?'Укажите скидку больше действующей в пределах лимита.':
        calc.invalid
      const needsPrice=(w,i)=>rates[w.catalog_id].reason&&(!rates[w.catalog_id].can_override||
        !calc.lines[i].units.length||calc.lines[i].units.some(row=>!row.custom))
      const blocked=!!problem||manual&&!/\p{L}/u.test(reason)||details.works.some((w,i)=>free(i)&&!/[\p{L}]/u.test(waivers[i]))
      const unresolved=details.works.filter((w,i)=>!free(i)&&needsPrice(w,i))
      const request=!!(unresolved.length||missing.length)
      const unknown=unresolved.some(w=>!rates[w.catalog_id].base_price)
      const before=oldRates?total(oldRates):null
      const amount=calc.amount
      const multiple=details.works.length>1
      return <>
      <div ref={breakdown} tabIndex={-1} className="divide-y rounded-lg border px-3 text-sm" aria-label="Расчёт по работам">
        {multiple&&<div className="py-2 text-right"><Button type="button" size="sm" variant="ghost"
          onClick={quote.refresh}>Сверить работы с каталогом</Button></div>}
        {details.works.map((work,index)=>{
          const rate=rates[work.catalog_id]
          return <div key={index} className="py-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div><p className="font-medium">{index+1}. {rate.name}{work.teeth.length?' · '+work.teeth.join(', '):''}</p>
                <span className="text-muted-foreground">{rate.eligible?'Общий прайс':priceSources[rate.source]} · {work.one_time?.length?'тариф '+rub(rate.base_price):quantity(work)+' '+rate.unit+' × '+rub(rate.base_price)}</span>
                {work.work_content&&<small className="block break-words text-muted-foreground">{work.work_content}</small>}
                {work.kind==='bridge'&&<small className="block text-muted-foreground">Один мост · звеньев {work.teeth.length}</small>}
              </div>
              <strong>{free(index)?'Без оплаты':needsPrice(work,index)&&!rate.base_price?'Нужна оценка':problem?'—':rub(calc.lines[index].amount)}</strong>
            </div>
            {!problem&&(!!work.one_time?.length||!!calc.bp&&rate.eligible)&&!free(index)&&work.kind==='single'&&work.teeth.length>1&&
              <p className="mt-1 text-xs text-muted-foreground">{calc.lines[index].units.map(row=>row.tooth+' · '+rub(row.base+row.change)+(row.custom?' разово':'')).join('  /  ')}</p>}
            {owner&&!free(index)&&(rate.can_override||work.one_time?.length>0)&&<div className="mt-2 space-y-2">
              <OneTimePrice work={work} rate={rate} disabled={save.pending||change.pending||!!outdated||!!proposal}
                onChange={prices=>changePrice(index,prices)}/>
            </div>}
            {owner&&rate.can_waive&&!work.one_time?.length&&<div className="mt-2 space-y-2">
              <Label className="flex items-center gap-2 font-normal">
                <Checkbox checked={free(index)} disabled={save.pending||!!outdated} onCheckedChange={v=>
                  setWaivers(prev=>({...prev,[index]:v===true?'':undefined}))} />
                Без оплаты по этой работе{work.kind==='single'&&work.teeth.length>1?' · все выбранные зубы':''}
              </Label>
              {free(index)&&<>
                <Field label="Основание бесплатной работы" value={waivers[index]} maxLength={300} required
                  onChange={e=>setWaivers({...waivers,[index]:e.target.value})} />
                <p className="text-xs text-muted-foreground">Причину увидит только владелец в истории цен. Тариф останется прежним.</p>
              </>}
            </div>}
            {!free(index)&&needsPrice(work,index)&&<p className="mt-1 text-muted-foreground">{rate.reason}</p>}
          </div>
        })}
      </div>
      {(manual||!!calc.eligible&&(canChange||!!q.clinic_bp))&&<section aria-label="Скидка и надбавка" className="space-y-3 rounded-lg border p-3 text-sm">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <p className="font-medium">Общий прайс · {rub(calc.eligible)}</p>
            <p className="text-muted-foreground">{ruleText(q.clinic_bp)} по правилу клиники</p>
          </div>
          {canChange&&<Choice label="Условия наряда" value={direction} disabled={save.pending||!!outdated} onValueChange={setDirection}
            options={[['default','По прайсу'],['discount','Скидка'],...(owner?[['markup','Надбавка'],['none','Без корректировки']]:[])]} />}
        </div>
        {manual&&<div className="space-y-3">
          {direction!=='none'&&<Field label={direction==='discount'?'Скидка, %':'Надбавка, %'} inputMode="decimal" value={percent}
            onChange={event=>setPercent(event.target.value)} disabled={save.pending} />}
          {!owner&&<p className="text-muted-foreground">Максимальная скидка {percentText(q.max_discount)}.</p>}
          <Field label="Основание корректировки" value={reason} onChange={event=>setReason(event.target.value)} maxLength={300} disabled={save.pending} required />
          <p className="text-xs text-muted-foreground">Заменяет правило только для этого наряда. При изменении состава или тарифа укажите условия заново.</p>
        </div>}
        {(!!q.clinic_bp||manual)&&!problem&&<div className="space-y-1 border-t pt-2" aria-live="polite">
          <p className="flex justify-between gap-2">До корректировки <span>{rub(calc.subtotal)}</span></p>
          <p className="flex justify-between gap-2">{ruleText(calc.bp)} <span>{calc.change>0?'+':''}{rub(calc.change)}</span></p>
          {calc.eligible!==calc.subtotal&&<p className="text-xs text-muted-foreground">По индивидуальным ценам без корректировки · {rub(calc.subtotal-calc.eligible)}</p>}
        </div>}
      </section>}
      <Problem>{problem}</Problem>
      {review}
      {request&&!blocked&&<div role="status" className="space-y-1 rounded-lg bg-muted p-3 text-sm">
        <p className="font-medium">Заявка появится в журнале. Производство пока не начнётся.</p>
        {!!missing.length&&<p>Уточните у врача {missing.join(', ')}. Ответ можно внести позже в эту же заявку.</p>}
      </div>}
      <div className="entry-confirm flex flex-wrap items-center gap-3">
        <div aria-live="polite">
          <p className="text-sm text-muted-foreground">Итого · изделий {details.works.reduce((n,w)=>n+w.input_kinds.length,0)}</p>
          <strong className="text-xl">{blocked?'Расчёт не завершён':unknown?'Нужна оценка':rub(amount)}</strong>
          {before!==null&&before!==amount&&<p className="text-sm text-muted-foreground">До смены врача {rub(before)} · Разница {rub(amount-before)}</p>}
        </div>
        <Button type="button" variant="outline" className="ml-auto hidden lg:inline-flex"
          onClick={()=>{breakdown.current?.focus({preventScroll:true});breakdown.current?.scrollIntoView({block:'center'})}}>К расчёту</Button>
        <Button type="button" className="ml-auto lg:ml-0" disabled={!ready||!draft.ready()||blocked||save.pending||change.pending||!!outdated||!!proposal}
          onClick={()=>{
            if (!draft.ready()) return
            draft.lock(true)
            const works=details.works.map((w,i)=>({...w,version:rates[w.catalog_id].version,
              ...(free(i)?{no_charge_reason:waivers[i]}:{})}))
            save.send('journal-create',{clinic:scope.clinic,doctor_id:scope.doctor_id,...details,works,draft_id:draft.id,draft_revision:draft.revision,
              ...(request?{save_request:true}:{}),
              expected_changes:calc.units.map(unit=>unit.change),
              expected_totals:calc.units.map(unit=>unit.base+unit.change),
              ...(manual?{adjustment:{direction,percent,reason,revision:q.discount_revision}}:{})},created=>{
              window.location.hash='#/journal/'+created.id
            },failure=>{
              draft.lock(false)
              if (failure.status===409&&failure.message.startsWith('Черновик')) {
                draft.conflict=true
                draft.error=failure.message
              } else if (failure.status===409&&failure.message.startsWith('Номер клиники')) {
                recheck()
              } else if (failure.status===403) quote.refresh()
              else compare(failure,rates,null,amount)
            })
          }}>{request?'Сохранить заявку':'Принять наряд'}</Button>
      </div>
      {outdated&&<section ref={notice} className="space-y-3 rounded-lg border p-4 text-sm" role="status">
        <h3 className="font-semibold">Сравнение расчётов</h3>
        <p>Прежний расчёт · {rub(outdated.amount??total(outdated.rates))}</p>
        <p>Сейчас · {rub(amount)}</p>
        {Object.values(rates).map(rate=>{
          const old=outdated.rates[rate.catalog_id]
          if (old.version===rate.version) return null
          return <p key={rate.catalog_id}>{rate.name} · {priceSources[old.source]} {rub(old.price)} → {priceSources[rate.source]} {rub(rate.price)}</p>
        })}
        {outdated.rates[selected].allow_partial_handoff!==q.allow_partial_handoff&&<p>Изменилось правило выдачи клиники.</p>}
        {outdated.rates[selected].accrual_revision!==q.accrual_revision&&<p>Изменились условия начисления по договору.</p>}
        {outdated.rates[selected].pricing_revision!==q.pricing_revision&&<p>Правило клиники · {ruleText(outdated.rates[selected].clinic_bp)} → {ruleText(q.clinic_bp)}</p>}
        {outdated.rate&&proposal&&<>
          <p>Сохранённый тариф врача · {q.rate?rub(q.rate.price)+' с '+q.rate.valid_from+(q.rate.valid_to?' по '+q.rate.valid_to:''):'нет'}</p>
          <p>Моя правка · {proposal.price} ₽ с {proposal.valid_from}{proposal.valid_to?' по '+proposal.valid_to:''}</p>
        </>}
        <div className="flex flex-wrap gap-2">
          <Button type="button" onClick={()=>resolve(false)}>{details.works.some(w=>w.one_time?.some(entry=>entry.version!==rates[w.catalog_id].version))?'Сверить разовые цены':'Принять текущий расчёт'}</Button>
          {outdated.rate&&<Button type="button" variant="outline" onClick={()=>resolve(true)}>Вернуть мою правку в форму</Button>}
        </div>
      </section>}
      <p className="text-sm text-muted-foreground">{q.allow_partial_handoff?
        'Клиника принимает готовые изделия по отдельности. Мост выдаётся целиком.':
        'Выдача только полным комплектом.'}</p>
      {q.accrual_basis!=='review'&&<p className="text-sm text-muted-foreground">Начисление {q.accrual_basis==='ready'?'после ОТК всего наряда':'при получении изделий'}{q.accrual_revision>0&&' · версия '+q.accrual_revision}</p>}
      {owner&&<details className="text-sm">
        <summary className="cursor-pointer font-medium text-primary">Правило выдачи клиники</summary>
        <p className="my-2 text-muted-foreground">Изменение применяется ко всем новым нарядам этой клиники. Условия принятых нарядов сохранятся.</p>
        <Button type="button" variant="outline" disabled={change.pending||save.pending||!!outdated||!!proposal}
          onClick={()=>change.send('journal-policy',{clinic:scope.clinic,allow_partial_handoff:!q.allow_partial_handoff},quote.refresh,failure=>compare(failure,rates))}>
          {q.allow_partial_handoff?'Выдавать только полным комплектом':'Разрешить частичную выдачу'}
        </Button>
      </details>}
      {owner&&!outdated&&<details className="text-sm" open={!!proposal||undefined}><summary className="cursor-pointer font-medium text-primary">Индивидуальный тариф врача</summary>
        {multiple&&<Choice label="Работа" value={selected} disabled={!!proposal||change.pending}
          options={Object.values(rates).map(rate=>[rate.catalog_id,rate.name+' · '+rate.sku])} onValueChange={setSelected} />}
        <form key={selected} className="mt-3 flex flex-wrap items-end gap-3" onSubmit={event=>{
          event.preventDefault()
          const values=fields(event.currentTarget)
          change.send('journal-rate',{clinic:scope.clinic,doctor_id:scope.doctor_id,catalog_id:selected,revision:q.revision,...values},()=>{
            resolve(false)
            quote.refresh()
          },failure=>compare(failure,rates,values))
        }}>
          <Field label="Цена, ₽" name="price" inputMode="decimal" defaultValue={proposal?.price??(q.rate?q.rate.price/100:'')} required />
          <Field label="Действует с" type="date" name="valid_from" defaultValue={proposal?.valid_from??q.rate?.valid_from??q.as_of} required />
          <Field label="По" type="date" name="valid_to" defaultValue={proposal?.valid_to??q.rate?.valid_to??''} />
          <Button type="submit" variant="outline" disabled={change.pending||save.pending}>Сохранить тариф</Button>
          {proposal&&<Button type="button" variant="ghost" disabled={change.pending} onClick={()=>{resolve(false);quote.refresh()}}>Отменить правку</Button>}
        </form>
      </details>}
    </>}}</Result>
    {(change.error||save.error)&&<div ref={outdated?undefined:notice}><Problem>{change.error||save.error}</Problem></div>}
    {!outdated&&(save.error||change.error)&&<Button variant="outline" onClick={()=>{save.setError('');change.setError('');quote.refresh()}}>Обновить расчёт</Button>}
  </section>
}
