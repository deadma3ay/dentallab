import { useEffect, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Choice, Field, Problem, Result, date } from './ui'
import { useMutation, useQuery } from './api'

export const inputLabels={digital:'Скан',physical:'Слепок',both:'Скан и слепок',none:'Без исходника'}
const needsSample=kind=>kind==='physical'||kind==='both'
const short=id=>id.slice(0,8).toUpperCase()
const stamp=s=>'Место '+s.number+' · '+short(s.id)
const time=s=>s.local_intake?'Принято без курьера':date(s.visit_date)+' · '+s.window_from.slice(0,5)+'–'+s.window_to.slice(0,5)
const toggle=(list,v)=>list.includes(v)?list.filter(x=>x!==v):[...list,v]
const contents=plan=>Array.from({length:Number(plan.shipment_count||1)},(_,i)=>plan.shipment_contents?.[i]||'')
const places=plan=>plan.mode==='existing'?plan.shipment_ids||[]:contents(plan).map((_,i)=>String(i))
// Only a single eligible place or a single unit has an unambiguous mapping.
const assigned=(plan,unit)=>places(plan).length===1?places(plan):plan.mapping?.[unit]||[]

export function mappedSamples(plan,keys,kinds) {
  if (!plan.mode) return false
  if (plan.mode==='pending') return true
  const boxes=places(plan)
  if (!boxes.length) return false
  if (boxes.length===1||kinds.filter(needsSample).length<=1) return true
  const used=new Set()
  for (const [i,key] of keys.entries()) {
    if (!needsSample(kinds[i])) continue
    const here=assigned(plan,key).filter(box=>boxes.includes(box))
    if (!here.length) return false
    for (const box of here) used.add(box)
  }
  return boxes.every(box=>used.has(box))
}

export function samplePayload(plan,units,kinds) {
  if (plan.mode==='pending') return {mode:'pending'}
  const keys=places(plan)
  const positions=units.map((unit,i)=>!needsSample(kinds[i])?[]:kinds.filter(needsSample).length===1?keys.map((_,n)=>n):
    keys.flatMap((id,n)=>assigned(plan,unit).includes(id)?[n]:[]))
  if (plan.mode==='existing') return {mode:plan.mode,shipment_ids:keys,positions}
  return {mode:plan.mode,positions,shipment_count:keys.length,shipment_contents:contents(plan),
    received_from:plan.received_from,contact:plan.contact,visit_date:plan.visit_date,
    window_from:plan.window_from,window_to:plan.window_to}
}

function SampleOptions({clinic,doctor,branch,pickup,office,children}) {
  const options=useQuery(office?'order-sample-options':'journal-sample-options',{clinic,...(doctor?{doctor_id:doctor}:{}),
    ...(branch?.id?{branch:branch.id}:{}),...(pickup?{pickup}:{})})
  return <Result state={options}>{children}</Result>
}

export function officePayload(plan,keys,kinds) {
  const data=samplePayload(plan,keys,kinds)
  if (plan.mode!=='collect') return data
  return {...data,address:plan.address,pickup_review:{ready:plan.ready===true,branch:plan.branch,
    revision:plan.revision,date:data.visit_date,from:data.window_from,to:data.window_to,count:data.shipment_count}}
}

export function SamplePlan({clinic,doctor,branch,plan,change,units=[],unitKeys=units,kinds=[],pickup,allowPending=false,office=false}) {
  const update=patch=>change({...plan,...(office?{ready:false}:{}),...patch})
  const ids=places(plan)
  const mode=plan.mode||''
  const labels=office?[['here','Уже в лаборатории'],['collect','Нужен забор'],['existing','Забор создан'],
    ...(allowPending?[['pending','Укажу позже']]:[])]:[['existing','Связать с заявкой'],...(branch?[['collect','Нужен новый забор']]:[]),
    ['here','Уже в лаборатории'],...(allowPending?[['pending','Связать позже']]:[])]
  function select(value) {
    if (value===mode) return
    change({mode:value,...(value==='collect'?{
      contact:[branch?.contact,branch?.phone].filter(Boolean).join(' · '),
      address:branch?.address||'',branch:branch?.id,revision:branch?.revision,
      window_from:branch?.opens_at?.slice(0,5)||'',window_to:branch?.closes_at?.slice(0,5)||'',
    }:{})})
  }
  const packages=<div className="grid gap-3 pt-2 sm:grid-cols-2">
    <Choice label="Количество мест" options={Array.from({length:20},(_,i)=>[String(i+1),String(i+1)])}
      value={String(plan.shipment_count||1)} onValueChange={n=>update({shipment_count:Number(n),mapping:{}})} />
    {contents(plan).map((value,i)=><Field key={i} label={'Состав места '+(i+1)} value={value}
      placeholder="Слепок или модель" maxLength={240} onChange={e=>{
        const next=contents(plan);next[i]=e.target.value;update({shipment_contents:next})
      }} />)}
  </div>
  const fields=rows=><>
      {!office&&<p className="text-muted-foreground">{rows.length?'Доступных мест в заявках · '+rows.length:'Нет подходящих свободных мест. Проверьте филиал и врача.'}</p>}
      {!office&&<Choice label="Получение образцов" value={mode} options={labels} onValueChange={select} />}
      {mode==='pending'&&<p className="text-muted-foreground">{office?'Где слепок, можно указать в карточке наряда. Курьера пока не вызываем.':'Забор не будет создан. Зависимые задания останутся в ожидании до привязки и проверки образцов.'}</p>}
      {mode==='existing'&&<div className="max-h-60 space-y-2 overflow-auto">
        {office&&!rows.length&&<p>Свободных мест нет. Проверьте врача и филиал или выберите «Нужен забор».</p>}
        {rows.map(s=><Label key={s.id} className="items-start leading-normal">
          <Checkbox checked={ids.includes(s.id)} onCheckedChange={()=>update({shipment_ids:toggle(ids,s.id),mapping:{}})} />
          <span>{stamp(s)} · {s.contents}
            <small className="block text-muted-foreground">Заявка {short(s.request_id)} · {time(s)} · {
              s.state==='received'?'В лаборатории':s.state==='courier'?'У курьера':'В клинике'}</small>
          </span>
        </Label>)}
      </div>}
      {mode==='here'&&<Field label="Кто передал" required={office} value={plan.received_from||''} maxLength={140}
        onChange={e=>update({received_from:e.target.value})} />}
      {mode==='collect'&&<div className="space-y-3">
        {branch?<p>{branch.name} · {branch.address}</p>:office?<Field label="Адрес забора" required value={plan.address||''}
          maxLength={240} onChange={e=>update({address:e.target.value})}/>:<Problem>Выберите филиал для выезда.</Problem>}
        <Field label={office?'Кому позвонить в клинике':'Контакт на точке'} placeholder={office?'Имя и телефон':undefined}
          required={office} maxLength={200} value={plan.contact||''} onChange={e=>update({contact:e.target.value})}/>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
          {[['visit_date','Дата забора'],['window_from','С'],['window_to','До']].map(([key,title])=>
            <Field key={key} className={key==='visit_date'?'col-span-full sm:col-span-1':'min-w-0'}
              required={office} type={key==='visit_date'?'date':'time'} label={title} value={plan[key]||''}
              onChange={e=>update({[key]:e.target.value})} />)}
        </div>
      </div>}
      {['here','collect'].includes(mode)&&(office?<details>
        <summary className="cursor-pointer font-medium text-primary">{ids.length===1?'1 место':ids.length+(ids.length<5?' места':' мест')} · Изменить количество и состав</summary>
        {packages}
      </details>:packages)}
      {mode&&ids.length>1&&kinds.filter(needsSample).length>1&&<div className="space-y-3 border-t pt-3">
        <p>Отметьте все места, необходимые для каждого изделия.</p>
        <Button type="button" size="sm" variant="outline" className="h-auto min-h-9 max-w-full whitespace-normal" onClick={()=>update({
          mapping:Object.fromEntries(unitKeys.flatMap((key,i)=>needsSample(kinds[i])?[[key,ids]]:[]))
        })}>Все места для каждого изделия</Button>
        {units.map((unit,i)=>needsSample(kinds[i])&&<fieldset key={unitKeys[i]} className="space-y-2">
          <legend className="font-semibold">{unit}</legend>
          {ids.map((id,n)=><Label key={id} className="leading-normal">
            <Checkbox checked={assigned(plan,unitKeys[i]).includes(id)}
              onCheckedChange={()=>update({mapping:{...plan.mapping,[unitKeys[i]]:toggle(assigned(plan,unitKeys[i]),id)}})} />
            {mode==='existing'?short(id)+' · '+(rows.find(s=>s.id===id)?.contents||''):
              'Место '+(n+1)+' · '+(contents(plan)[n]||'Слепок или модель')}
          </Label>)}
        </fieldset>)}
        {!mappedSamples(plan,unitKeys,kinds)&&<p role="status" className="text-muted-foreground">
          Свяжите каждое изделие хотя бы с одним местом и проверьте, что использовали все выбранные места.
        </p>}
      </div>}
      {office&&mode==='collect'&&<>
        <Label className="leading-normal"><Checkbox checked={!!plan.ready} onCheckedChange={ready=>update({ready})}/>
          К указанному времени всё будет готово к забору</Label>
        {allowPending&&<p>Заявка на забор появится в логистике при сохранении или приёмке наряда.</p>}
      </>}
    </>
  return <section className="min-w-0 space-y-3 rounded-lg border p-3 text-sm" aria-label={office?'Где слепок или модель?':undefined}>
    <strong className="block">{office?'Где слепок или модель?':'Образцы для работы'}</strong>
    {office&&<div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap">{labels.map(([value,title])=>
      <Button className="h-auto min-h-11 whitespace-normal px-2 py-2 sm:px-4" key={value} type="button"
        aria-pressed={mode===value} variant={mode===value?'default':'outline'}
        onClick={()=>select(value)}>{title}</Button>)}</div>}
    {office&&mode!=='existing'?fields([]):
      <SampleOptions {...{clinic,doctor,branch,pickup,office}}>{fields}</SampleOptions>}
  </section>
}

function OfficeReplacement({order,plan,change}) {
  const branches=useQuery('clinic-branches',{clinic:order.clinic_id})
  return <Result state={branches}>{rows=><SamplePlan office clinic={order.clinic_id} doctor={order.doctor_id}
    branch={rows.find(b=>b.id===order.branch_id)} plan={plan} change={change}/>}</Result>
}

function BindSamples({order,csrf,refresh}) {
  const [plan,setPlan]=useState({})
  const action=useMutation(csrf)
  const branches=useQuery('clinic-branches',{clinic:order.clinic_id})
  const units=order.items.map((item,i)=>[i+1,item.teeth,item.name].filter(Boolean).join(' · '))
  const keys=order.items.map(i=>i.id)
  const kinds=order.items.map(i=>i.canceled_at?'none':i.input_kind)
  return <Result state={branches}>{rows=><div className="space-y-3">
    <SamplePlan office={order.office} clinic={order.clinic_id} doctor={order.doctor_id} branch={rows.find(b=>b.id===order.branch_id)}
      units={units} unitKeys={keys} kinds={kinds} plan={plan} change={setPlan}/>
    <Problem>{action.error}</Problem>
    <Button size="sm" disabled={action.pending||!mappedSamples(plan,keys,kinds)||(order.office&&plan.mode==='collect'&&!plan.ready)}
      onClick={()=>order.office?
        action.send('order-sample-link',{id:order.id,version:order.version,samples:officePayload(plan,keys,kinds)},refresh):
        action.send('journal-sample-link',{id:order.id,samples:samplePayload(plan,keys,kinds)},refresh)}>
      {!order.office?'Подтвердить привязку':plan.mode==='collect'?'Оформить забор':plan.mode==='here'?'Отметить получение':'Связать с нарядом'}</Button>
  </div>}</Result>
}

function SampleRow({order,sample:s,csrf,refresh}) {
  const action=useMutation(csrf)
  const [decision,setDecision]=useState('')
  const [reason,setReason]=useState('')
  const [plan,setPlan]=useState({})
  const items=order.items.filter(i=>i.sample_ids?.split(',').includes(s.id))
  const send=(name,body={})=>action.send((order.office?'order-sample-':'journal-sample-')+name,{id:order.id,shipment_id:s.id,...body},refresh)
  const missed=s.state==='origin'&&s.status==='canceled'
  const state=s.withdrawn_at?'Забор отменён':s.return_state==='received'?'Возвращено в клинику':s.return_request?'Оформлен возврат':
    s.replaced?'Заменено':missed?'Забор отменён':s.decision==='approved'?'Пригодно':s.decision==='rejected'?'Нужна замена':
    s.incident?'Передача остановлена · последний держатель '+s.holder_name:
    s.state==='courier'?'У курьера · '+s.holder_name:s.state==='received'?'В лаборатории':
      s.status==='failed'?'Забор не состоялся':s.courier?'Курьер · '+s.courier:'Ожидает забора'
  const step=s.withdrawn_at||s.replaced||s.incident?undefined:
    s.state==='courier'?'receive':s.decision==='rejected'||missed?'replace':
    s.state==='received'&&!s.decision?(order.active?'review':'received'):undefined
  return <div className="space-y-2 break-words p-3 text-sm" data-sample-step={step} tabIndex={-1}>
    <p className="font-medium">{stamp(s)} · {s.contents}</p>
    <p>{state}{items.length>0&&' · '+items.map(i=>i.teeth||i.name).join(', ')}</p>
    <a className="table-link block" href={'#/logistics/'+s.request_id}>{time(s)} · {short(s.request_id)}</a>
    {s.local_intake&&<p>Передал · {s.contact}</p>}
    {s.received_at&&<p className="text-muted-foreground">Приёмка {date(s.received_at,true)}</p>}
    {s.checked_at&&<p className="text-muted-foreground">Проверка {date(s.checked_at,true)} {s.reason}</p>}
    {s.return_request&&<a className="table-link" href={'#/logistics/'+s.return_request}>Открыть возврат</a>}
    {s.state==='courier'&&!s.incident&&<Button size="sm" disabled={action.pending} onClick={()=>send('accept')}>Принять место {s.number}</Button>}
    {order.office&&!order.active&&order.unaccepted&&s.state==='received'&&<p>После приёмки наряда проверьте слепок.</p>}
    {order.active&&s.state==='received'&&!s.decision&&order.office&&<div className="flex flex-wrap gap-2">
      {!decision&&<Button className="h-auto min-h-10 max-w-full whitespace-normal" disabled={action.pending}
        onClick={()=>send('review',{decision:'approved',checked:true})}>Слепок проверен и пригоден</Button>}
      <Button variant="outline" onClick={()=>setDecision(decision?'':'rejected')}>{decision?'Отмена':'Нужна замена'}</Button>
      {decision&&<div className="w-full space-y-3">
        <Field label="Причина замены" maxLength={350} value={reason} onChange={e=>setReason(e.target.value)}/>
        <Button disabled={!reason.trim()||action.pending} onClick={()=>send('review',{decision,checked:true,reason})}>Подтвердить причину</Button>
      </div>}
    </div>}
    {order.active&&s.state==='received'&&!s.decision&&!order.office&&<>
      <Choice label="Состав и пригодность" value={decision} options={[['approved','Комплект проверен, пригоден'],['rejected','Нужна замена']]}
        onValueChange={setDecision} />
      {decision==='rejected'&&<Field label="Причина замены" maxLength={350} value={reason} onChange={e=>setReason(e.target.value)}/>}
      <Button size="sm" disabled={!decision||action.pending||(decision==='rejected'&&!reason.trim())}
        onClick={()=>send('review',{decision,checked:true,reason:decision==='approved'?'':reason})}>Подтвердить проверку</Button>
    </>}
    {order.active&&!s.withdrawn_at&&!s.replaced&&(s.decision==='rejected'||missed)&&<details>
      <summary className="cursor-pointer font-semibold text-primary">Заменить образец</summary>
      {order.office?<OfficeReplacement order={order} plan={plan} change={setPlan}/>:
        <SamplePlan clinic={order.clinic_id} doctor={order.doctor_id} branch={order.branch_id?{id:order.branch_id,name:order.branch,address:s.address,contact:s.contact}:null}
          plan={plan} change={setPlan} />}
      <Button className="mt-2" size="sm" disabled={action.pending||!plan.mode||(order.office&&plan.mode==='collect'&&!plan.ready)}
        onClick={()=>send('replace',{samples:(order.office?officePayload:samplePayload)(plan,[],[])})}>
        Подтвердить замену</Button>
    </details>}
    <Problem>{action.error}</Problem>
  </div>
}

export function OrderSamples({order,csrf,refresh,target}) {
  const panel=useRef(null)
  useEffect(()=>{
    if (!target||!panel.current) return
    const frame=requestAnimationFrame(()=>{
      const root=panel.current
      if (!root) return
      const row=Array.from(root.querySelectorAll('[data-sample-step]')).find(el=>el.dataset.sampleStep===target)
      const details=target==='link'&&root.tagName==='DETAILS'?root:target==='replace'?row?.querySelector('details'):null
      if (details) details.open=true
      const destination=details?.querySelector('summary')||row||root
      destination.focus({preventScroll:true})
      destination.scrollIntoView({block:'center'})
    })
    return ()=>cancelAnimationFrame(frame)
  },[target])
  if (order.office&&order.unassigned_samples) return <details ref={panel} className="rounded-xl border bg-card p-4">
    <summary className="cursor-pointer font-medium text-primary">Указать, где слепок или модель</summary>
    <div className="mt-3"><BindSamples order={order} csrf={csrf} refresh={refresh}/></div>
  </details>
  if (order.active&&order.unassigned_samples) return <BindSamples order={order} csrf={csrf} refresh={refresh} />
  if (!order.samples?.length) return null
  return <section ref={panel} tabIndex={-1} className="space-y-2">
    <h3 className="font-semibold">Слепки и модели</h3>
    <div className="panel divide-y">{order.samples.map(s=>
      <SampleRow key={s.id} order={order} sample={s} csrf={csrf} refresh={refresh} />)}</div>
  </section>
}
