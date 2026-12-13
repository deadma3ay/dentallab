import { useEffect, useState } from 'react'
import { Check, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Choice, Field, Heading, Problem, Result, fields, rub } from './ui'
import { useMutation, useQuery } from './api'
import { PartyEditor } from './party-editor'
import { CatalogForm, CatalogPicker } from './catalog'
import { ProductionTemplate } from './production'
import { WorkFields, checkWorks, makeWork } from './journal-works'
import { inputLabels } from './samples'

const options=rows=>rows.map(r=>[r.id,[r.name,r.inn||r.specialty||r.address].filter(Boolean).join(' · ')])
const qty=n=>new Intl.NumberFormat('ru-RU',{maximumFractionDigits:3}).format(n/1000)
const sources={catalog:'Каталог',contract:'Договор клиники',doctor:'Тариф врача',discount:'Скидка клиники'}

function Step({number,title,done,children}) {
  return <Card className="min-w-0 shadow-none">
    <CardHeader><CardTitle className="flex items-center gap-3">
      <span className="grid size-7 shrink-0 place-items-center rounded-md bg-muted text-sm">
        {done?<Check aria-label={'Шаг '+number+' выполнен'} className="size-4 text-primary"/>:number}</span>
      {title}
    </CardTitle></CardHeader>
    <CardContent className="space-y-4">{children}</CardContent>
  </Card>
}

export function OwnerStart({csrf,refreshSession}) {
  const state=useQuery('journal-start')
  const [clinic,setClinic]=useState('')
  const [catalog,setCatalog]=useState('')
  return <>
    <Heading title="Первый запуск" back="#/settings" description="Первые три шага меняют справочники. Четвёртый шаг — пробный расчёт.">
      <Button variant="outline" asChild><a href="#/settings/import">Проверить выгрузку</a></Button>
    </Heading>
    <Result state={state}>{data=>{
      const active=data.clinics.find(c=>c.id===clinic)||data.clinics.find(c=>c.branch&&c.doctor)||data.clinics[0]
      return <div className="max-w-4xl space-y-4">
        <LabName profile={data} csrf={csrf} refreshSession={refreshSession}/>
        <ClinicSetup rows={data.clinics} active={active} csrf={csrf} choose={setClinic}
          reload={state.refresh} catalog={catalog||data.catalog_id} setCatalog={setCatalog}/>
      </div>
    }}</Result>
  </>
}

function LabName({profile,csrf,refreshSession}) {
  const {name:initial,timezone,zones,zone_lock,zone_revision}=profile
  const [zone,setZone]=useState(timezone)
  const [name,setName]=useState(initial)
  const [saved,setSaved]=useState(initial)
  const mutation=useMutation(csrf)
  const changed=name!==saved||zone!==timezone
  return <Step number={1} title="Лаборатория" done={!changed}>
    <form className="flex flex-wrap items-end gap-3" onSubmit={e=>{
      e.preventDefault()
      const next=name.trim()
      mutation.send('settings-start',{name:next,initial_name:saved,timezone:zone,zone_revision},
        async()=>{setName(next);setSaved(next);await refreshSession()})
    }}>
      <Field label="Название лаборатории" className="min-w-0 flex-auto" value={name} required maxLength={100}
        onChange={e=>setName(e.target.value)} disabled={mutation.pending}/>
      <Choice label="Часовой пояс" options={zones} className="min-w-0 max-w-full" value={zone}
        onValueChange={setZone} disabled={!!zone_lock||mutation.pending}/>
      {changed&&<Button disabled={!name.trim()||mutation.pending} type="submit">
        {zone!==timezone?'Сохранить настройки':'Сохранить название'}</Button>}
    </form>
    <Problem>{mutation.error}</Problem>
    <p className="text-sm text-muted-foreground">{zone_lock
      ?'Часовой пояс закреплён, так как уже '+zone_lock+'. Даты в истории сохранятся.'
      :'Выберите местное время лаборатории до первой операции. Оно определяет границы смен и расчётных периодов.'}</p>
    <p className="text-sm text-muted-foreground">Банковские реквизиты понадобятся перед выпуском счёта. <a className="table-link" href="#/settings">Заполнить реквизиты</a></p>
  </Step>
}

function ClinicSetup({rows,active,csrf,choose,reload,...catalog}) {
  const mutation=useMutation(csrf)
  const [adding,add]=useState(false)
  const [ready,setReady]=useState(null)
  const site=ready?.clinic===active?.id?ready:null
  return <>
    <Step number={2} title="Клиника, филиал и врач" done={!!site}>
      {!rows.length||adding?<>
        <p className="text-sm text-muted-foreground">Клиника сохранится в справочнике. Для начала достаточно названия.</p>
        <PartyEditor inline party={{}} mutation={mutation} onSave={row=>{choose(row.id);reload()}}/>
        {adding&&<Button variant="outline" disabled={mutation.pending} onClick={()=>add(false)}>Отмена</Button>}
      </>:<>
        <div className="flex flex-wrap items-end gap-3">
          <Choice className="min-w-0 flex-1 basis-64" label="Клиника" options={options(rows)} value={active.id}
            onValueChange={value=>{setReady(null);choose(value)}}/>
          <Button variant="outline" onClick={()=>{setReady(null);add(true)}}><Plus/>Добавить клинику</Button>
        </div>
        <Contacts key={active.id} clinic={active.id} csrf={csrf} ready={setReady}/>
      </>}
    </Step>
    <WorkSetup {...catalog} csrf={csrf} site={site}/>
    <p className="text-sm text-muted-foreground">Для пробного расчёта не нужны рейсы. Перед планированием доставки укажите <a className="table-link" href="#/logistics/routes">смену и координаты</a>.</p>
  </>
}

function Contacts({clinic,csrf,ready}) {
  const [branch,setBranch]=useState('')
  const [doctor,setDoctor]=useState('')
  useEffect(()=>{
    ready(branch&&doctor?{clinic,branch,doctor_id:doctor}:null)
  },[clinic,branch,doctor,ready])
  return <div className="grid gap-4 sm:grid-cols-2">
    <Contact clinic={clinic} csrf={csrf} value={branch} select={setBranch} branch/>
    <Contact clinic={clinic} csrf={csrf} value={doctor} select={setDoctor}/>
  </div>
}

function Contact({clinic,csrf,value,select,branch}) {
  const state=useQuery(branch?'clinic-branches':'clinic-doctors',{clinic})
  useEffect(()=>{
    if (state.data&&!state.data.some(row=>row.id===value)) select(state.data[0]?.id||'')
  },[state.data,value,select])
  return <Result state={state}>{rows=>rows.length?
    <Choice label={branch?'Филиал':'Врач'} value={value} options={options(rows)} onValueChange={select}/>:
    <NewContact clinic={clinic} csrf={csrf} branch={branch} onSave={r=>{select(r.id);state.refresh()}}/>
  }</Result>
}

function NewContact({clinic,csrf,branch,onSave}) {
  const mutation=useMutation(csrf)
  return <form className="space-y-3" onSubmit={e=>{
    e.preventDefault()
    mutation.send(branch?'clinic-branch':'clinic-doctor',{clinic,...fields(e.target)},onSave)
  }}>
    <Field label={branch?'Филиал':'Врач'} name="name" required maxLength={100}/>
    {branch&&<Field label="Адрес филиала" name="address" required maxLength={240}/>}
    <Problem>{mutation.error}</Problem>
    <Button type="submit" disabled={mutation.pending} variant="outline"><Plus/>{branch?'Добавить филиал':'Добавить врача'}</Button>
  </form>
}

function WorkSetup({catalog,setCatalog,site,csrf}) {
  const [adding,add]=useState(false)
  const actions=<div className="flex flex-wrap gap-2">
    {catalog&&<CatalogPicker remaining={()=>1} addLabel="Выбрать" onAdd={rows=>setCatalog(rows[0].id)}/>}
    <Button variant="outline" onClick={()=>add(true)}><Plus/>Создать в каталоге</Button>
  </div>
  if (!catalog||adding) return <Step number={3} title="Работа и цена">
    <p className="text-sm text-muted-foreground">Позиция сохранится в общем каталоге. Укажите цену одной единицы с учётом всех операций.</p>
    <CatalogForm csrf={csrf} onSave={r=>{add(false);setCatalog(r.id)}}/>
    {adding&&<Button variant="outline" onClick={()=>add(false)}>Отмена</Button>}
  </Step>
  return <Template key={catalog} id={catalog} csrf={csrf} site={site} actions={actions}/>
}

function Template({id,csrf,site,actions}) {
  const state=useQuery('catalog',{id})
  const [edit,setEdit]=useState('')
  return <Result state={state}>{item=>{
    const route=item.production_template
    const included=route.length>0&&route.every(step=>step.billing_included!==false)
    const ready=included&&item.active
    const saved=()=>{setEdit('');state.refresh()}
    return <>
      <Step number={3} title="Цена и шаблон производства" done={ready&&item.price>0&&!edit}>
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="min-w-0 break-words">
            <strong>{item.name} · {item.sku}</strong>
            <p className="text-sm text-muted-foreground">{rub(item.price)} за {item.unit}</p>
          </div>
          {!edit&&actions}
        </div>
        {!item.active?<Problem>Выберите действующую позицию каталога.</Problem>:edit==='price'?
          <CatalogForm csrf={csrf} item={item} onSave={saved}/>:<>
          {!item.price&&<p className="text-sm">Без базовой цены для расчёта нужен отдельный тариф клиники или врача.</p>}
          {!included&&<p className="text-sm">Добавьте операции по порядку. Включите их стоимость в цену работы и сохраните шаблон.</p>}
          {included&&!edit&&<p className="text-sm">{route.map(step=>step.name+' · '+(step.outsourced?'подрядчик, '+step.minutes/1440+' дн.':step.minutes+' мин')).join(' → ')}</p>}
          {!edit&&<div className="flex flex-wrap gap-2">
            <Button variant="outline" onClick={()=>setEdit('price')}>Изменить цену</Button>
            {included&&<Button variant="outline" onClick={()=>setEdit('steps')}>Изменить шаблон</Button>}
          </div>}
          {(!included||edit==='steps')&&<ProductionTemplate item={item} csrf={csrf} onSaved={saved}/>}
        </>}
        {edit&&<Button variant="outline" onClick={()=>setEdit('')}>Отмена</Button>}
      </Step>
      {ready&&site&&!edit?<Practice key={site.clinic} item={item} site={site} csrf={csrf}/>:
        <p className="text-sm text-muted-foreground">Для пробного наряда {site?'проверьте цену и сохраните шаблон':'выберите клинику, филиал и врача'}.</p>}
    </>
  }}</Result>
}

function Practice({item,site,csrf}) {
  const [works,setWorks]=useState(()=>[makeWork({item})])
  const [current,select]=useState(works[0].key)
  const [result,show]=useState(null)
  const trial=useMutation(csrf)
  const ids=[...new Set(works.filter(w=>w.item).map(w=>w.item.id))]
  const scope={clinic:site.clinic,doctor_id:site.doctor_id,catalog_ids:ids.join(',')||item.id}
  const state=useQuery('journal-quote',scope)
  const rates=state.dataKey===JSON.stringify(scope)?state.data:null
  const checked=checkWorks(works,rates)
  const rows=checked.rows.map(row=>({...row,version:rates?.[row.catalog_id]?.version}))
  const payload={...site,works:rows}
  const key=JSON.stringify(payload)
  const entry=JSON.stringify({...site,works:checked.rows})
  const invalid=!rates||!rows.length||Object.keys(checked.issues).length>0||ids.some(id=>!rates[id]||rates[id].reason)
  const report=!invalid&&result?.key===key?result.data:null
  useEffect(()=>{show(null);trial.setError('')},[entry])
  return <Step number={4} title="Пробный наряд" done={!!report}>
    <p className="text-sm text-muted-foreground">Используйте вымышленные данные. Расчёт не создаёт наряд, задания, резервы или начисления. Рабочий черновик останется прежним.</p>
    <fieldset className="order-entry min-w-0 space-y-4" disabled={trial.pending}>
      <WorkFields works={works} update={setWorks} current={current} select={select} checked={checked} rates={rates}
        clinic={site.clinic} doctor={site.doctor_id} owner={false} csrf={csrf}/>
      <Result state={state}>{quotes=>ids.map(id=>quotes[id]?.reason&&<div className="text-sm" key={id}>
        <Problem>{quotes[id].name} · {quotes[id].reason}</Problem>
        <a className="table-link" href={'#/catalog/'+id}>Проверить позицию</a>
        <a className="table-link ml-4" href={'#/clinics/'+site.clinic}>Условия клиники</a>
      </div>)}</Result>
      <Problem>{trial.error}</Problem>
      <Button disabled={invalid||trial.pending} onClick={()=>{
        show(null)
        trial.send('journal-practice',payload,data=>show({key,data}),error=>{if(error.status===409) state.refresh()})
      }}>{trial.pending?'Считаем…':'Рассчитать пробный наряд'}</Button>
    </fieldset>
    {report&&<PracticeResult report={report}/>}
  </Step>
}

function PracticeResult({report}) {
  return <section className="space-y-4 border-t pt-4 text-sm" aria-label="Результат расчёта" role="status">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h3 className="font-semibold">Расчёт для филиала «{report.branch}»</h3>
      <strong className="text-lg text-primary">{rub(report.total)}</strong>
    </div>
    {report.lines.map((line,i)=><div key={i} className="flex flex-wrap justify-between gap-2">
      <div>
        <p className="font-medium">{i+1}. {line.name} {line.teeth} · {line.quantity} {line.unit}</p>
        <p className="text-muted-foreground">{inputLabels[line.input]} · {sources[line.source]}
          {!!line.adjustment&&' · Изменение цены '+rub(line.adjustment)}</p>
      </div>
      <strong>{rub(line.amount)}</strong>
    </div>)}
    <div className="space-y-1">
      <h3 className="font-semibold">Операции · {report.minutes} мин по нормативу</h3>
      {report.tasks.map((t,i)=><p key={i}>{t.position?'Изделие '+t.position:'Общая подготовка'} · {t.name} · {t.days?'подрядчик, '+t.days+' дн.':t.minutes+' мин'}</p>)}
    </div>
    <div className="space-y-1">
      <h3 className="font-semibold">Материалы</h3>
      {!report.materials.length&&<p>В шаблоне нет норм расхода материалов.</p>}
      {report.materials.map(m=><p key={m.sku}>{m.name} · нужно {qty(m.required)} {m.unit} · свободно {qty(m.free)} {m.unit}
        {m.free<m.required&&<strong className="text-destructive"> · Не хватает {qty(m.required-m.free)} {m.unit}</strong>}</p>)}
    </div>
    <p className="text-muted-foreground">Расчёт завершён. Начислений нет. По договору стоимость учитывается {report.accrual_basis==='ready'?'при готовности':'при выдаче'}.</p>
    <Button variant="outline" asChild><a href="#/">Вернуться в журнал</a></Button>
  </section>
}
