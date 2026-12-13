import { workFields } from './work-fields'
import { PresetField } from './dental-presets'
import { explicitQuantity, contentLabel } from './work-kinds'
import { useRef, useState } from 'react'
import { ArrowRight, Check } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, date, rub } from './ui'

const pair='grid gap-3 sm:grid-cols-2'
const block='space-y-3 border-b py-4'
const kinds=[['single','Одиночное изделие'],['bridge','Мост'],['model','Модель'],['repair','Ремонт'],['kit','Комплект']]
const sources=[['digital','Цифровой'],['physical','Физический'],['both','Оба исходника']]
const amount=v=>(v/1000).toLocaleString('ru-RU')
const changeAt=(rows,i,delta)=>rows.map((row,index)=>index===i?{...row,...delta}:row)
const named=rows=>rows.map(r=>[r.id,r.name+(r.address?' · '+r.address:r.inn?' · '+r.inn:'')])
const onDate=(day,today)=>day>=today?day:''
const members=(rows,clinic)=>rows.filter(r=>r.clinic_id===clinic)
const input=(row,change,key)=>({value:row[key]||'',onChange:event=>change({[key]:event.target.value})})
const select=(row,change,key)=>({value:row[key]||'',onValueChange:value=>change({[key]:value})})

export function ResumeOrder({card,csrf,showLive}) {
  const [open,setOpen]=useState(false)
  if (card.live) return <div className={block}>
    {card.live.changed&&<p role="status">Данные этой копии отличаются от пакета № {card.live.batch_number}, из которого перенесён наряд. Проверьте расхождения. Рабочие данные сохранены без изменений.</p>}
    <Button variant="outline" onClick={()=>showLive(card.live.id)}>
      Рабочий наряд № {card.live.number}<ArrowRight /></Button>
  </div>
  if (!card.files) return null
  if (card.blocked) return <p className="py-3 text-muted-foreground">{card.blocked}</p>
  return <section aria-label="Перенос в производство" className="border-b">
    {!open?<div className="space-y-3 py-4">
      <p>Открытый наряд без начислений. Сверьте исполнителей, этапы и сроки до запуска работ.</p>
      {card.rows.some(row=>row.type==='item'&&row.price===0)&&<p className="rounded-lg border p-3">
        В копии есть изделия с ценой 0 ₽. Для каждого укажите основание бесплатной работы.
        Если цена потеряна, исправьте исходные данные до переноса.
      </p>}
      <Button onClick={()=>setOpen(true)}>Подготовить перенос<ArrowRight /></Button>
    </div>:<TransferOptions card={card} csrf={csrf} onCancel={()=>setOpen(false)} showLive={showLive} />}
  </section>
}

function TransferOptions(props) {
  const {card}=props
  const options=useQuery('trial-resume-options',{batch:card.number,key:card.order.key})
  return <Result state={options}>{data=><TransferForm {...props} options={data} />}</Result>
}

function TransferForm({card,csrf,options,showLive,onCancel}) {
  const action=useMutation(csrf)
  const [plan,setPlan]=useState(null)
  const [verified,verify]=useState(false)
  const top=useRef(null)
  const {today}=options
  const of=type=>card.rows.filter(r=>r.type===type)
  const items=of('item'),visits=of('fitting').filter(r=>!r.closed),ops=of('operation')
  const [form,setForm]=useState(()=>({
    batch:card.number,key:card.order.key,clinic:options.clinic_id||'',due_on:onDate(card.order.due,today),
    works:items.map(r=>({key:r.key,steps:[]})),
    visits:visits.map(r=>({key:r.key,visit_date:onDate(r.due,today)}))
  }))
  const change=delta=>setForm(previous=>({...previous,...delta}))
  const changeParty=delta=>setForm(previous=>({...previous,...delta,
    works:previous.works.map(work=>({...work,no_charge_reason:undefined}))}))
  const branches=members(options.branches,form.clinic)
  function review(next) {
    verify(false)
    setPlan(next)
    action.setError('')
    requestAnimationFrame(()=>top.current?.scrollIntoView({block:'start'}))
  }
  function submit(event) {
    event.preventDefault()
    if (plan) {
      if (verified) action.send('trial-resume-confirm',{...plan.request,version:plan.version,verified},result=>showLive(result.id))
    } else {
      const request={...form,works:form.works.map(work=>({...work,teeth:(work.teeth||'').trim().split(/[ ,]+/).filter(Boolean)}))}
      action.send('trial-resume-preview',request,result=>review({...result,request}))
    }
  }
  return <form onSubmit={submit} ref={top} className="scroll-mt-4">
    <fieldset disabled={action.pending} className="min-w-0">
      <div className={block}>
        <h3 className="text-base font-semibold">{plan?'Сверка перед переносом':'Перенос в производство'}</h3>
        <p className="break-words text-muted-foreground">{card.organization} · {card.order.payer} · {card.clinic}</p>
        {!plan&&<>
          <Choice label="Клиника в Dental" options={named(options.clinics)} required value={form.clinic}
            disabled={!!options.clinic_id} onValueChange={clinic=>changeParty({clinic,branch:'',doctor_id:'',handover_mode:'',
              visits:visits.map(r=>({key:r.key,visit_date:onDate(r.due,today)}))})} />
          {form.clinic&&<>
            <Choice label="Врач" required options={named(members(options.doctors,form.clinic))} {...select(form,changeParty,'doctor_id')} />
            {!!branches.length&&<Choice required label="Филиал" options={named(branches)} {...select(form,change,'branch')} />}
          </>}
          <div className={pair}>
            <Choice label="Выдача" required options={branches.length?[['self','Самовывоз'],['delivery','В филиал']]:[['self','Самовывоз']]}
              {...select(form,change,'handover_mode')} />
            <Field label="Срок сдачи" type="date" min={today} required {...input(form,change,'due_on')} />
          </div>
        </>}
      </div>
      {plan?<Review plan={plan} options={options} verified={verified} verify={verify} />:<>
        {items.map((r,i)=><Work key={r.key} row={r} options={options} due={form.due_on} work={form.works[i]}
          ops={ops.filter(o=>o.item_key===r.key)} change={delta=>change({works:changeAt(form.works,i,delta)})} />)}
        {visits.map((r,i)=><Visit key={r.key} row={r} today={today} due={form.due_on} visit={form.visits[i]}
          ops={ops.filter(o=>o.item_key===r.item_key&&!o.closed)} change={delta=>change({visits:changeAt(form.visits,i,delta)})} />)}
        <div className={block}>
          <Field label="Основание переноса" placeholder="Например, сверено с журналом смены" required maxLength={300} {...input(form,change,'reason')} />
          <p className="text-muted-foreground">На этом шаге задания и резервы не создаются.</p>
        </div>
      </>}
      <div className="space-y-3 py-4">
        <Problem>{action.error}</Problem>
        <div className="flex flex-wrap justify-end gap-2">
          <Button type="button" variant="outline" onClick={()=>plan?review(null):onCancel()}>{plan?'Изменить':'Отмена'}</Button>
          <Button type="submit" disabled={action.pending||!!plan&&!verified}>
            {plan?<><Check />Перенести в журнал</>:<>Проверить перенос<ArrowRight /></>}
          </Button>
        </div>
      </div>
    </fieldset>
  </form>
}

function Work({row,work,ops,options,change,due}) {
  const catalog=options.catalog.filter(c=>c.unit===row.unit)
  const current=catalog.find(c=>c.id===work.catalog_id)
  const rules=workFields(current,work.kind)
  function choose(id) {
    const item=catalog.find(c=>c.id===id)
    change({catalog_id:id,material:'',shade:'',implant_system:'',steps:item.steps.map(()=>({})),kind:item.journal_kind==='ask'?'':item.journal_kind,teeth:'',no_charge_reason:undefined})
  }
  return <section className={block}>
    <h3 className="font-semibold">{row.key} · {row.name}</h3>
    <p>{row.quantity} {row.unit} × {rub(row.price)} · {row.code}</p>
    <Choice label="Работа из каталога" value={work.catalog_id||''} onValueChange={choose} required
      options={catalog.map(c=>[c.id,c.name+' · '+c.sku])} />
    {!catalog.length&&<p>В каталоге нужна работа с шаблоном и единицей «{row.unit}».</p>}
    {current&&<>
      <div className={pair}>
        <Choice label="Конструкция" required disabled={current.journal_kind!=='ask'} options={kinds}
          value={work.kind||''} onValueChange={kind=>change({kind,work_content:'',shade:'',teeth:'',no_charge_reason:undefined})} />
        <Choice label="Исходник" required options={sources} {...select(work,change,'source')} />
        {work.kind!=='model'&&<>
          <Field label="Зубы FDI" placeholder="Через пробел" required={!explicitQuantity(work.kind)}
            {...input(work,delta=>change({...delta,no_charge_reason:undefined}),'teeth')} />
        </>}
        {rules.shade!=='hidden'&&<PresetField shade required={rules.shade==='required'} value={work.shade||''} onValueChange={shade=>change({shade})}/>}
        {rules.material!=='hidden'&&<PresetField required={rules.material==='required'} readOnly={!!current.material}
          value={current.material||work.material||''} onValueChange={material=>change({material})}/>}
      </div>
      {explicitQuantity(work.kind)&&<Field label={contentLabel(work.kind)} maxLength={300} {...input(work,change,'work_content')} />}
      {rules.implant_system!=='hidden'&&<Field label="Система импланта" required={rules.implant_system==='required'} maxLength={100} {...input(work,change,'implant_system')} />}
      <Field label="Комментарий для техника" maxLength={500} {...input(work,change,'note')} />
      {row.price===0&&<div className="space-y-2 rounded-lg border p-3">
        <Field label={'Основание бесплатной работы · '+row.key} required maxLength={300}
          placeholder="Например, образец по соглашению с клиникой" {...input(work,change,'no_charge_reason')} />
        <p className="text-muted-foreground">Цена в копии 0 ₽. Основание сохранится в истории владельца. Тариф каталога не изменится.</p>
      </div>}
      {current.steps.map((name,n)=>{
        const step=work.steps[n]
        const selected=ops.find(o=>o.key===step.key)
        const update=delta=>change({steps:changeAt(work.steps,n,delta)})
        return <div key={n} className="space-y-3 rounded-lg border bg-muted/30 p-3">
          <Choice label={'Этап '+(n+1)+' · '+name} required value={step.key||''} options={ops.map(o=>
            [o.key,o.key+' · '+o.name+(o.closed?' · выполнено':' · открыто')])}
            onValueChange={key=>update({key,technician_id:'',due_on:onDate(ops.find(o=>o.key===key).due,options.today)})} />
          {selected&&<p className="text-muted-foreground">{selected.worker} · {selected.technician} · {selected.closed?
          'выполнено '+date(selected.closed)+', останется в истории':'прежний срок '+date(selected.due)}</p>}
          {selected&&!selected.closed&&<div className={pair}>
            <Choice label="Техник" required options={named(options.technicians)} {...select(step,update,'technician_id')} />
            <Field label="Срок этапа" required type="date" min={options.today} max={due} {...input(step,update,'due_on')} />
          </div>}
        </div>
      })}
    </>}
  </section>
}

function Visit({row,visit,ops,today,due,change}) {
  return <section className={block}>
    <h3 className="font-semibold">{row.key} · {row.name}</h3>
    <p className="text-muted-foreground">Прежняя дата {date(row.due)} · {row.item_key}</p>
    <Choice label="Примерка после этапа" required options={ops.map(o=>[o.key,o.key+' · '+o.name])} {...select(visit,change,'operation')} />
    <div className={pair}>
      <Choice label="Формат примерки" required options={[['self','Самовывоз'],['digital','Цифровая']]} {...select(visit,change,'mode')} />
      <Field label="Дата примерки" required type="date" min={today} max={due} {...input(visit,change,'visit_date')} />
      <Field label="Начало" type="time" required {...input(visit,change,'window_from')} />
      <Field label="Окончание" type="time" required {...input(visit,change,'window_to')} />
    </div>
    {visit.mode==='self'&&<Field label="Адрес примерки" required maxLength={350} {...input(visit,change,'address')} />}
    <Field label="Контакт" required maxLength={200} {...input(visit,change,'contact')} />
  </section>
}

function Review({plan,options,verified,verify}) {
  const request=plan.request
  const branch=options.branches.find(b=>b.id===request.branch)
  return <>
    <section className={block}>
      <h3 className="font-semibold">{plan.clinicName.name} · {plan.doctorName}</h3>
      {branch&&<p>{branch.name} · {branch.address}</p>}
      <p>{request.handover_mode==='delivery'?'Доставка в филиал':'Самовывоз'} · сдача {date(request.due_on)}</p>
      {plan.summary.map((r,i)=><div key={r.key} className="space-y-1">
        <p className="font-semibold">{r.catalog} · {r.teeth} · {sources.find(s=>s[0]===request.works[i].source)?.[1]}</p>
        <p>{r.key} · {r.quantity} {r.unit} × {rub(r.price)} · {r.current?'текущий тариф '+rub(r.current):'текущий тариф не задан'}</p>
        {r.no_charge_reason&&<p className="break-words font-medium">Без оплаты · {r.no_charge_reason}</p>}
        {plan.routes[i].map(s=><p key={s.origin}>{s.origin} · {s.name} · {s.assignee} · {s.minutes*r.quantity} мин · до {date(s.due_on)}</p>)}
      </div>)}
      <p className="font-semibold">Сохраняем цену наряда {rub(plan.total)}</p>
      <p className="text-muted-foreground">{plan.current===null?'Не для всех изделий есть текущий тариф.':'По текущим тарифам '+rub(plan.current)+'.'}</p>
      <p>{!plan.total?'Весь наряд без оплаты. После выдачи можно оформить акт на 0 ₽.':
        'Начислим '+rub(plan.total)+(plan.accrual_basis==='ready'?' после ОТК всего наряда.':' по мере выдачи платных изделий.')}</p>
    </section>
    {!!plan.history.length&&<section className={block}>
      <h3 className="font-semibold">Останутся в истории</h3>
      {plan.history.map(r=><p key={r.type+r.key}>{r.name} · {r.type==='fitting'?'состоялась '+date(r.closed):
        r.closed?'выполнено '+date(r.closed)+' · '+r.technician:'держатель на дату среза — '+r.holder}</p>)}
    </section>}
    <section className={block}>
      <h3 className="font-semibold">Запуск производства</h3>
      {plan.opening?.map(r=><p key={r.operation} className="rounded-lg border p-3">{r.sku} · резерв {amount(r.qty)} {r.unit} на {r.operation} ожидает переноса. После создания наряда вернитесь к складской ведомости и подтвердите остатки.</p>)}
      {Object.values(plan.stock).map(m=><p key={m.sku}>{m.name} · нужно {amount(m.required)} {m.unit} · свободно {amount(m.free)} {m.unit}
        {m.free<m.required&&<strong className="block text-destructive">Не хватает {amount(m.required-m.free)} {m.unit}</strong>}</p>)}
      {plan.visits.map(v=><p key={v.key}>Примерка после {v.operation} · {date(v.visit_date)} · {v.window_from}–{v.window_to} · {v.mode==='digital'?'цифровая':v.address} · {v.contact}</p>)}
      <p className="text-muted-foreground">Создадим задания и зарезервируем доступный материал по очереди. Исходники и поступление мест нужно подтвердить отдельно. Откат копии сохранит рабочий наряд.</p>
      <p className="break-words">{request.reason}</p>
      <label className="flex items-start gap-2 leading-5">
        <Checkbox className="mt-0.5" checked={verified} onCheckedChange={v=>verify(v===true)} />
        Сверены клиника, цена, места и этапы. Прежних начислений и оплат нет. {plan.opening?.length?'Все прежние резервы указаны в складской ведомости.':'Действующих резервов нет.'} Продолжаем работу в Dental.
      </label>
    </section>
  </>
}
