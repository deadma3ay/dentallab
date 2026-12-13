import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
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
const assigned=(plan,unit)=>plan.mapping?.[unit]??places(plan)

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

export function SamplePlan({clinic,doctor,branch,plan,change,units=[],unitKeys=units,kinds=[],pickup,allowPending=false,fixed=false}) {
  const options=useQuery('journal-sample-options',{clinic,...(doctor?{doctor_id:doctor}:{}),
    ...(branch?.id?{branch:branch.id}:{}),...(pickup?{pickup}:{})})
  const update=patch=>change({...plan,...patch})
  const ids=places(plan)
  const mode=plan.mode||''
  const labels=[['existing','Связать с заявкой'],...(branch?[['collect','Нужен новый забор']]:[]),
    ['here','Уже в лаборатории'],...(allowPending?[['pending','Связать позже']]:[])]
  const selected=options.data?.filter(s=>ids.includes(s.id))||[]
  return <section className="min-w-0 space-y-3 rounded-lg border p-3 text-sm">
    <strong>Образцы для работы</strong>
    <Result state={options}>{rows=><>
      <p className="text-muted-foreground">{rows.length?'Доступных мест в заявках · '+rows.length:'Нет подходящих свободных мест. Проверьте филиал и врача.'}</p>
      {!fixed&&<Choice label="Получение образцов" value={mode} options={labels} onValueChange={value=>{
        change({mode:value,...(value==='collect'?{
          contact:[branch?.contact,branch?.phone].filter(Boolean).join(' · '),
          window_from:branch?.opens_at?.slice(0,5)||'',window_to:branch?.closes_at?.slice(0,5)||'',
        }:{})})
      }} />}
      {mode==='pending'&&<p>Забор не будет создан. Зависимые задания останутся в ожидании до привязки и проверки образцов.</p>}
      {mode==='existing'&&<div className="max-h-60 space-y-2 overflow-auto">
        {rows.map(s=><Label key={s.id} className="items-start leading-normal">
          <Checkbox checked={ids.includes(s.id)} onCheckedChange={()=>update({shipment_ids:toggle(ids,s.id),mapping:{}})} />
          <span>{stamp(s)} · {s.contents}
            <small className="block text-muted-foreground">Заявка {short(s.request_id)} · {time(s)} · {
              s.state==='received'?'В лаборатории':s.state==='courier'?'У курьера':'В клинике'}</small>
          </span>
        </Label>)}
      </div>}
      {mode==='here'&&<Field label="Кто передал" value={plan.received_from||''} maxLength={140}
        onChange={e=>update({received_from:e.target.value})} />}
      {mode==='collect'&&<div className="space-y-3">
        {branch?<p>{branch.name} · {branch.address}</p>:<Problem>Выберите филиал для выезда.</Problem>}
        <Field label="Контакт на точке" maxLength={200} value={plan.contact||''} onChange={e=>update({contact:e.target.value})}/>
        <div className="grid gap-3 sm:grid-cols-3">
          {[['visit_date','Дата забора'],['window_from','С'],['window_to','До']].map(([key,title])=>
            <Field key={key} type={key==='visit_date'?'date':'time'} label={title} value={plan[key]||''}
              onChange={e=>update({[key]:e.target.value})} />)}
        </div>
      </div>}
      {['here','collect'].includes(mode)&&<>
        <Choice label="Количество мест" options={Array.from({length:20},(_,i)=>[String(i+1),String(i+1)])}
          value={String(plan.shipment_count||1)} onValueChange={n=>update({shipment_count:Number(n),mapping:{}})} />
        {contents(plan).map((value,i)=><Field key={i} label={'Состав места '+(i+1)} value={value}
          placeholder="Слепок или модель" maxLength={240} onChange={e=>{
            const next=contents(plan);next[i]=e.target.value;update({shipment_contents:next})
          }} />)}
      </>}
      {mode&&ids.length>1&&kinds.filter(needsSample).length>1&&<div className="space-y-3 border-t pt-3">
        <p>Отметьте все места, необходимые для каждого изделия.</p>
        {units.map((unit,i)=>needsSample(kinds[i])&&<fieldset key={unitKeys[i]} className="space-y-2">
          <legend className="font-semibold">{unit}</legend>
          {ids.map((id,n)=><Label key={id} className="leading-normal">
            <Checkbox checked={assigned(plan,unitKeys[i]).includes(id)}
              onCheckedChange={()=>update({mapping:{...plan.mapping,[unitKeys[i]]:toggle(assigned(plan,unitKeys[i]),id)}})} />
            {mode==='existing'?short(id)+' · '+(selected.find(s=>s.id===id)?.contents||''):
              'Место '+(n+1)+' · '+(contents(plan)[n]||'Слепок или модель')}
          </Label>)}
        </fieldset>)}
      </div>}
    </>}</Result>
  </section>
}

function BindSamples({order,csrf,refresh,pickup}) {
  const [plan,setPlan]=useState(pickup?{mode:'existing'}:{})
  const action=useMutation(csrf)
  const branches=useQuery('clinic-branches',{clinic:order.clinic_id})
  const units=order.items.map((item,i)=>item.teeth?'Зубы '+item.teeth:item.name+' · '+(i+1))
  const kinds=order.items.map(i=>i.input_kind)
  const samples=samplePayload(plan,units,kinds)
  return <Result state={branches}>{rows=><div className="space-y-3">
    <SamplePlan clinic={order.clinic_id} doctor={order.doctor_id} branch={rows.find(b=>b.id===order.branch_id)}
      units={units} kinds={kinds} plan={plan} change={setPlan} pickup={pickup} fixed={!!pickup} />
    <Problem>{action.error}</Problem>
    <Button size="sm" disabled={action.pending||!plan.mode||(plan.mode==='existing'&&!samples.shipment_ids.length)}
      onClick={()=>action.send('journal-sample-link',{id:order.id,samples},refresh)}>Подтвердить привязку</Button>
  </div>}</Result>
}

function LinkToOrder({pickup,csrf,done}) {
  const orders=useQuery('journal-sample-orders',{pickup})
  const [id,setId]=useState('')
  return <Result state={orders}>{rows=>rows.length?<div className="space-y-3">
    <Choice label="Наряд" value={id} onValueChange={setId} options={rows.map(o=>[o.id,
      ['№ '+o.number,o.doctor,o.title,date(o.due_on)].filter(Boolean).join(' · ')])} />
    {id&&<OrderForPickup key={id} id={id} pickup={pickup} csrf={csrf} done={done} />}
  </div>:<p className="text-sm">Нет нарядов, ожидающих привязки. Можно создать наряд по заявке.</p>}</Result>
}

function OrderForPickup({id,pickup,csrf,done}) {
  const order=useQuery('journal',{id})
  return <Result state={order}>{row=><>
    <p className="mb-2 text-sm">{row.case_code} · {row.items.map(i=>i.teeth||i.name).join(', ')}</p>
    <BindSamples order={row} pickup={pickup} csrf={csrf} refresh={done} />
  </>}</Result>
}

export function LinkPickup({row,csrf,refresh}) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild><Button variant="outline">Связать с нарядом</Button></DialogTrigger>
    <DialogContent className="max-h-[90dvh] overflow-y-auto">
      <DialogHeader><DialogTitle>Связать с нарядом</DialogTitle>
        <DialogDescription>{[row.clinic,row.branch?.name,'Заявка '+short(row.id)].filter(Boolean).join(' · ')}</DialogDescription>
      </DialogHeader>
      {open&&<LinkToOrder pickup={row.id} csrf={csrf} done={()=>{setOpen(false);refresh()}} />}
    </DialogContent>
  </Dialog>
}

function SampleRow({order,sample:s,csrf,refresh}) {
  const action=useMutation(csrf)
  const [decision,setDecision]=useState('')
  const [reason,setReason]=useState('')
  const [plan,setPlan]=useState({})
  const items=order.items.filter(i=>i.sample_ids?.split(',').includes(s.id))
  const send=(name,body={})=>action.send('journal-sample-'+name,{id:order.id,shipment_id:s.id,...body},refresh)
  const missed=s.state==='origin'&&s.status==='canceled'
  const state=s.withdrawn_at?'Забор отменён':s.return_state==='received'?'Возвращено в клинику':s.return_request?'Оформлен возврат':
    s.replaced?'Заменено':missed?'Забор отменён':s.decision==='approved'?'Пригодно':s.decision==='rejected'?'Нужна замена':
    s.incident?'Передача остановлена · последний держатель '+s.holder_name:
    s.state==='courier'?'У курьера · '+s.holder_name:s.state==='received'?'В лаборатории':
      s.status==='failed'?'Забор не состоялся':s.courier?'Курьер · '+s.courier:'Ожидает забора'
  return <div className="space-y-2 break-words p-3 text-sm">
    <p className="font-medium">{stamp(s)} · {s.contents}</p>
    <p>{state}{items.length>0&&' · '+items.map(i=>i.teeth||i.name).join(', ')}</p>
    <a className="table-link block" href={'#/logistics/'+s.request_id}>{time(s)} · {short(s.request_id)}</a>
    {s.local_intake&&<p>Передал · {s.contact}</p>}
    {s.received_at&&<p className="text-muted-foreground">Приёмка {date(s.received_at,true)}</p>}
    {s.checked_at&&<p className="text-muted-foreground">Проверка {date(s.checked_at,true)} {s.reason}</p>}
    {s.return_request&&<a className="table-link" href={'#/logistics/'+s.return_request}>Открыть возврат</a>}
    {s.state==='courier'&&!s.incident&&<Button size="sm" disabled={action.pending} onClick={()=>send('accept')}>Принять место {s.number}</Button>}
    {order.active&&s.state==='received'&&!s.decision&&<>
      <Choice label="Состав и пригодность" value={decision} options={[['approved','Комплект проверен, пригоден'],['rejected','Нужна замена']]}
        onValueChange={setDecision} />
      {decision==='rejected'&&<Field label="Причина замены" maxLength={350} value={reason} onChange={e=>setReason(e.target.value)}/>}
      <Button size="sm" disabled={!decision||action.pending||(decision==='rejected'&&!reason.trim())}
        onClick={()=>send('review',{decision,checked:true,reason:decision==='approved'?'':reason})}>Подтвердить проверку</Button>
    </>}
    {order.active&&!s.withdrawn_at&&!s.replaced&&(s.decision==='rejected'||missed)&&<details>
      <summary className="cursor-pointer font-semibold text-primary">Заменить образец</summary>
      <SamplePlan clinic={order.clinic_id} doctor={order.doctor_id} branch={order.branch_id?{id:order.branch_id,name:order.branch,address:s.address,contact:s.contact}:null}
        plan={plan} change={setPlan} />
      <Button className="mt-2" size="sm" disabled={action.pending||!plan.mode} onClick={()=>send('replace',{samples:samplePayload(plan,[],[])})}>
        Подтвердить замену</Button>
    </details>}
    <Problem>{action.error}</Problem>
  </div>
}

export function OrderSamples({order,csrf,refresh}) {
  if (order.active&&order.unassigned_samples) return <BindSamples order={order} csrf={csrf} refresh={refresh} />
  if (!order.samples?.length) return null
  return <section className="space-y-2">
    <h3 className="font-semibold">Слепки и модели</h3>
    <div className="panel divide-y">{order.samples.map(s=>
      <SampleRow key={s.id} order={order} sample={s} csrf={csrf} refresh={refresh} />)}</div>
  </section>
}
