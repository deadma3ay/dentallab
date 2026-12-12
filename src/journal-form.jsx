import { useEffect, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { CatalogPicker } from './catalog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Heading, Problem, Result, fields, rub } from './ui'
import { inputLabels, SamplePlan, samplePayload } from './samples'

export const priceSources={doctor:'Тариф врача',contract:'Договор клиники',discount:'Скидка клиники',catalog:'Каталог',manual:'Вручную',override:'Особая цена'}
const arches=['18 17 16 15 14 13 12 11 21 22 23 24 25 26 27 28','48 47 46 45 44 43 42 41 31 32 33 34 35 36 37 38']
const choices=rows=>rows.map(row=>[row.id,row.name])

export function NewJournalOrder({owner,csrf,draft,params,controls}) {
  const clinics=useQuery('clinics')
  const [pickup,setPickup]=useState(()=>params.get('pickup')||draft.current.pickup||null)
  const [clinic,setClinic]=useState(draft.current.clinic||(pickup&&params.get('clinic'))||'')
  const [next,setNext]=useState('')
  function changeClinic(value,keep=false) {
    if (pickup&&clinic&&value!==clinic) {
      setPickup(null)
      window.history.replaceState(window.history.state,'','#/journal/new')
    }
    const {item,kind,teeth}=draft.current
    draft.current=keep?{clinic:value,item,kind,teeth}:{clinic:value}
    setNext('')
    setClinic(value)
  }
  return <>
    <Heading title="Новый наряд" back={pickup?'#/logistics/'+pickup:'#/'} description="Работа, исходники и выдача">
      <Button variant="outline" asChild><a href="#/orders/new">Полная форма заказа</a></Button>
    </Heading>
    <fieldset disabled={draft.busy} className="panel min-w-0 space-y-4 p-4 sm:p-5">
      {controls}
      <Result state={clinics}>{rows=>rows.length?
        <Choice label="Клиника" options={choices(rows)} value={clinic} onValueChange={value=>{
          if (clinic&&value!==clinic) setNext(value)
          else if (!clinic) changeClinic(value)
        }} />:
        <a className="table-link" href="#/clinics">Добавить клинику</a>}</Result>
      {clinic&&<ClinicFields key={clinic} clinic={clinic} owner={owner} csrf={csrf} draft={draft}
        pickup={pickup} presetBranch={pickup?params.get('branch')||draft.current.branch:null}
        presetDoctor={pickup?params.get('doctor')||draft.current.doctor:null} />}
      <Dialog open={!!next} onOpenChange={open=>{if(!open)setNext('')}}>
        <DialogContent>
          <DialogHeader><DialogTitle>Сменить клинику?</DialogTitle>
            <DialogDescription>Врач, филиал, забор, контакты, комментарии, оттенок и срок будут очищены. Тариф пересчитается для новой клиники.</DialogDescription>
          </DialogHeader>
          <DialogFooter className="flex-wrap">
            <Button variant="ghost" onClick={()=>setNext('')}>Отмена</Button>
            {draft.current.item&&<Button variant="outline" onClick={()=>changeClinic(next,true)}>Оставить работу и зубы</Button>}
            <Button onClick={()=>changeClinic(next)}>Очистить форму</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </fieldset>
  </>
}

function ClinicFields({clinic,owner,csrf,draft,pickup,presetBranch,presetDoctor}) {
  const branches=useQuery('clinic-branches',{clinic})
  const doctors=useQuery('clinic-doctors',{clinic})
  const saved=pickup&&draft.current.pickup!==pickup?{}:draft.current
  const [doctor,setDoctor]=useState(saved.doctor||(pickup&&presetDoctor)||'')
  const [branch,setBranch]=useState(saved.branch||(pickup&&presetBranch)||'')
  const [item,setItem]=useState(saved.item||null)
  const [kind,setKind]=useState(saved.kind||'single')
  const [teeth,setTeeth]=useState(saved.teeth||[])
  const [shade,setShade]=useState(saved.shade||'')
  const [due,setDue]=useState(saved.due||'')
  const [note,setNote]=useState(saved.note||'')
  const [mode,setMode]=useState(saved.mode||'self')
  const [input,setInput]=useState(saved.input||(pickup?'physical':'digital'))
  const [custom,setCustom]=useState(saved.custom||{})
  const [plan,setPlan]=useState(saved.plan||(pickup?{mode:'existing'}:{}))
  const lastQuote=useRef(null)
  useEffect(()=>{
    if (!branch&&branches.data?.length===1) setBranch(branches.data[0].id)
  },[branch,branches.data])
  useEffect(()=>{
    draft.update({clinic,doctor,branch,item,kind,teeth,shade,due,note,mode,input,custom,plan,pickup})
  },[draft,clinic,doctor,branch,item,kind,teeth,shade,due,note,mode,input,custom,plan,pickup])
  const unavailable=!!(branch&&branches.data&&!branches.data.some(row=>row.id===branch))
  const site=unavailable?'':branch
  const units=kind==='single'?teeth.map(t=>'Зуб '+t):[kind==='bridge'?'Мост':'Модель']
  const kinds=units.map(u=>input==='custom'?custom[u]||'digital':input)
  const physical=kinds.some(k=>k!=='digital')||['physical','both'].includes(input)
  const ready=!!branches.data&&!unavailable&&(!branches.data.length||site)&&(mode==='self'||site)&&(!physical||plan.mode)&&due&&(kind==='model'||
    (shade.trim()&&teeth.length>=(kind==='bridge'?2:1)&&!(kind==='single'&&teeth.length>20)))
  function toggle(value) {
    setTeeth(current=>current.includes(value)?current.filter(x=>x!==value):[...current,value])
  }
  return <>
    <div className="grid gap-4 sm:grid-cols-2">
      <Result state={doctors}>{rows=>rows.length?
        <Choice label="Врач" value={doctor} onValueChange={v=>{
          setDoctor(v)
          if (plan.mode==='existing') setPlan({mode:'existing'})
        }} options={choices(rows)} />:
        <a className="table-link" href={'#/clinics/'+clinic+'?mode=doctors'}>Добавить врача</a>}</Result>
      <Result state={branches}>{rows=>rows.length?
        <Choice label="Филиал" value={site} onValueChange={v=>{setBranch(v);setPlan({})}} options={choices(rows)} />:
        <p className="self-end text-muted-foreground">Без филиала</p>}</Result>
      {unavailable&&<div className="space-y-2 sm:col-span-2">
        <Problem>Сохранённый филиал недоступен. Проверьте адрес и условия получения образцов.</Problem>
        {!branches.data.length&&<Button variant="outline" onClick={()=>{setBranch('');setMode('self');setPlan({})}}>Убрать филиал и данные забора</Button>}
      </div>}
      <Choice label="Способ выдачи" value={mode} onValueChange={setMode}
        options={[['self','Самовывоз'],['delivery','Доставка в филиал']]} />
      {mode==='delivery'&&!site&&<p className="self-end text-sm text-muted-foreground">Для доставки нужен филиал с адресом.</p>}
    </div>
    <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-4">
      <strong>{item?[item.name,item.sku].filter(Boolean).join(' · '):'Выберите работу'}</strong>
      <CatalogPicker clinic={clinic} owner={owner} csrf={csrf} remaining={()=>1} addLabel="Выбрать"
        onAdd={rows=>{const {id,name,sku}=rows[0];setItem({id,name,sku});setTeeth([]);setShade('');setNote('')}} />
    </div>
    <div className="grid gap-4 sm:grid-cols-3">
      <Choice label="Конструкция" value={kind} onValueChange={v=>{setKind(v);setTeeth([]);setShade('');setCustom({});if(input==='custom')setInput('digital')}}
        options={[['single','Отдельные изделия'],['bridge','Мост'],['model','Модель без зубов']]} />
      {kind!=='model'&&<Field label="Оттенок" placeholder="Например, A2" maxLength={40} value={shade} onChange={e=>setShade(e.target.value)} />}
      <Field label="Срок" type="date" value={due} onChange={e=>setDue(e.target.value)} />
    </div>
    {kind!=='model'&&<fieldset className="min-w-0 space-y-2">
      <legend className="mb-1 text-sm font-semibold">Зубы FDI</legend>
      {arches.map((arch,index)=><div key={arch} className="grid grid-cols-1 gap-2 sm:grid-cols-2 sm:gap-4"
        role="group" aria-label={index?'Нижняя челюсть':'Верхняя челюсть'}>
        {[0,8].map(start=><div className="grid grid-cols-8 gap-1" key={start}>
          {arch.split(' ').slice(start,start+8).map(n=><Button type="button" className="px-0" key={n}
            aria-pressed={teeth.includes(n)} variant={teeth.includes(n)?'default':'outline'} onClick={()=>toggle(n)}>{n}</Button>)}
        </div>)}
      </div>)}
      <p className="text-sm text-muted-foreground">{kind==='bridge'?'Один мост. Оплата по числу звеньев.':'Каждый выбранный зуб создаёт отдельное изделие.'}
        {teeth.length>0&&' Выбрано '+teeth.length}</p>
    </fieldset>}
    <Choice label="Исходник" value={input} onValueChange={setInput}
      options={[...Object.entries(inputLabels),...(kind==='single'?[['custom','Указать по изделиям']]:[])]} />
    {input==='custom'&&<div className="grid gap-3 sm:grid-cols-2">{units.map(u=>
      <Choice key={u} label={u} options={Object.entries(inputLabels)} value={custom[u]||'digital'}
        onValueChange={v=>setCustom({...custom,[u]:v})} />)}</div>}
    {physical&&branches.data?.length>0&&!site&&<p className="text-sm text-muted-foreground">
      Выберите филиал, чтобы указать, как получить слепки и модели.</p>}
    {physical&&branches.data&&!unavailable&&(!branches.data.length||site)&&<SamplePlan key={site} clinic={clinic} doctor={doctor} allowPending
      branch={branches.data.find(b=>b.id===site)} plan={plan} change={setPlan} units={units} kinds={kinds}
      pickup={pickup&&site===presetBranch?pickup:null} />}
    <Field label="Комментарий для техника" maxLength={500} value={note} onChange={event=>setNote(event.target.value)} />
    {item&&doctor?<Quote key={doctor+item.id} owner={owner} csrf={csrf} ready={ready} draft={draft} lastQuote={lastQuote}
      scope={{clinic,doctor_id:doctor,catalog_id:item.id}}
      details={{branch:site,kind,teeth,shade,note,due_on:due,input_kinds:kinds,
        ...(physical?{samples:samplePayload(plan,units,kinds)}:{}),handover_mode:mode}} />:
      <p className="text-sm text-muted-foreground">Для расчёта выберите врача и работу из каталога.</p>}
  </>
}

function Quote({owner,csrf,scope,details,ready,draft,lastQuote}) {
  const quote=useQuery('journal-quote',scope)
  const save=useMutation(csrf)
  const change=useMutation(csrf)
  const [previous]=useState(()=>lastQuote.current)
  const [outdated,setOutdated]=useState(null)
  const [proposal,setProposal]=useState(null)
  useEffect(()=>{
    if (quote.data) lastQuote.current=quote.data
  },[lastQuote,quote.data])
  const quantity=details.kind==='model'?1:details.teeth.length
  function compare(failure,q,values=null) {
    if (values) setProposal(values)
    if (failure.status!==409) return
    setOutdated({q,rate:!!values})
    quote.refresh()
  }
  function resolve(keep) {
    if (!keep) setProposal(null)
    setOutdated(null)
    change.setError('')
    save.setError('')
  }
  return <section className="space-y-3 border-t pt-4">
    <Result state={quote}>{q=><>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div aria-live="polite">
          <p className="text-sm text-muted-foreground">{priceSources[q.source]} · {quantity} × {rub(q.price)}</p>
          <strong className="text-xl">{rub(q.price*quantity)}</strong>
          {!!quantity&&previous?.catalog_id===q.catalog_id&&previous.doctor_id!==q.doctor_id&&previous.price!==q.price&&
            <p className="text-sm text-muted-foreground">До смены врача {rub(previous.price*quantity)} · Разница {rub((q.price-previous.price)*quantity)}</p>}
        </div>
        <Button type="button" disabled={!ready||!draft.ready()||!!q.reason||save.pending||change.pending||!!outdated||!!proposal}
          onClick={()=>{
            if (!draft.ready()) return
            draft.lock(true)
            save.send('journal-create',{...scope,...details,version:q.version,draft_revision:draft.revision},created=>{
              window.location.hash='#/journal/'+created.id
            },failure=>{
              draft.lock(false)
              if (failure.status===409&&failure.message.startsWith('Черновик')) {
                draft.conflict=true
                draft.error=failure.message
              } else compare(failure,q)
            })
          }}>Принять наряд</Button>
      </div>
      {outdated&&<section className="space-y-3 rounded-lg border p-4 text-sm" role="status">
        <h3 className="font-semibold">Сравнение расчётов</h3>
        <p>Прежний расчёт · {priceSources[outdated.q.source]} · {rub(outdated.q.price)} за единицу · {rub(outdated.q.price*quantity)}</p>
        <p>Сейчас · {priceSources[q.source]} · {rub(q.price)} за единицу · {rub(q.price*quantity)}</p>
        {outdated.q.allow_partial_handoff!==q.allow_partial_handoff&&<p>Изменилось правило выдачи клиники.</p>}
        {outdated.rate&&proposal&&<>
          <p>Сохранённый тариф врача · {q.rate?rub(q.rate.price)+' с '+q.rate.valid_from+(q.rate.valid_to?' по '+q.rate.valid_to:''):'нет'}</p>
          <p>Моя правка · {proposal.price} ₽ с {proposal.valid_from}{proposal.valid_to?' по '+proposal.valid_to:''}</p>
        </>}
        <div className="flex flex-wrap gap-2">
          <Button type="button" onClick={()=>resolve(false)}>Принять текущий расчёт</Button>
          {outdated.rate&&<Button type="button" variant="outline" onClick={()=>resolve(true)}>Вернуть мою правку в форму</Button>}
        </div>
      </section>}
      <Problem>{q.reason}</Problem>
      <p className="text-sm text-muted-foreground">{q.allow_partial_handoff?
        'Клиника принимает готовые изделия по отдельности. Мост выдаётся целиком.':
        'Выдача только полным комплектом.'}</p>
      {owner&&<details className="text-sm">
        <summary className="cursor-pointer font-medium text-primary">Правило выдачи клиники</summary>
        <p className="my-2 text-muted-foreground">Изменение применяется ко всем новым нарядам этой клиники. Условия принятых нарядов сохранятся.</p>
        <Button type="button" variant="outline" disabled={change.pending||save.pending||!!outdated||!!proposal}
          onClick={()=>change.send('journal-policy',{clinic:scope.clinic,allow_partial_handoff:!q.allow_partial_handoff},quote.refresh,failure=>compare(failure,q))}>
          {q.allow_partial_handoff?'Выдавать только полным комплектом':'Разрешить частичную выдачу'}
        </Button>
      </details>}
      {owner&&!outdated&&<details className="text-sm" open={!!proposal||undefined}><summary className="cursor-pointer font-medium text-primary">Индивидуальный тариф врача</summary>
        <form className="mt-3 flex flex-wrap items-end gap-3" onSubmit={event=>{
          event.preventDefault()
          const values=fields(event.currentTarget)
          change.send('journal-rate',{...scope,revision:q.revision,...values},()=>{
            resolve(false)
            quote.refresh()
          },failure=>compare(failure,q,values))
        }}>
          <Field label="Цена, ₽" name="price" inputMode="decimal" defaultValue={proposal?.price??(q.rate?q.rate.price/100:'')} required />
          <Field label="Действует с" type="date" name="valid_from" defaultValue={proposal?.valid_from??q.rate?.valid_from??q.as_of} required />
          <Field label="По" type="date" name="valid_to" defaultValue={proposal?.valid_to??q.rate?.valid_to??''} />
          <Button type="submit" variant="outline" disabled={change.pending||save.pending}>Сохранить тариф</Button>
          {proposal&&<Button type="button" variant="ghost" disabled={change.pending} onClick={()=>{resolve(false);quote.refresh()}}>Отменить правку</Button>}
        </form>
      </details>}
    </>}</Result>
    <Problem>{change.error||save.error}</Problem>
    {!outdated&&(save.error||change.error)&&<Button variant="outline" onClick={()=>{save.setError('');change.setError('');quote.refresh()}}>Обновить расчёт</Button>}
  </section>
}
