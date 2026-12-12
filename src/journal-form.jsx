import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { CatalogPicker } from './catalog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Heading, Problem, Result, fields, rub } from './ui'

export const priceSources={doctor:'Тариф врача',contract:'Договор клиники',discount:'Скидка клиники',catalog:'Каталог',manual:'Вручную',override:'Особая цена'}
const arches=['18 17 16 15 14 13 12 11 21 22 23 24 25 26 27 28','48 47 46 45 44 43 42 41 31 32 33 34 35 36 37 38']
const choices=rows=>rows.map(row=>[row.id,row.name])

export function NewJournalOrder({owner,csrf,draft}) {
  const clinics=useQuery('clinics')
  const [clinic,setClinic]=useState(draft.current.clinic||'')
  const [next,setNext]=useState('')
  function changeClinic(value,keep=false) {
    const {item,kind,teeth}=draft.current
    draft.current=keep?{clinic:value,item,kind,teeth}:{clinic:value}
    setNext('')
    setClinic(value)
  }
  return <>
    <Heading title="Новый наряд" back="#/" description="Цифровой исходник">
      <Button variant="outline" asChild><a href="#/orders/new">Заказ со слепком</a></Button>
    </Heading>
    <div className="panel space-y-4 p-4 sm:p-5">
      <Result state={clinics}>{rows=>rows.length?
        <Choice label="Клиника" options={choices(rows)} value={clinic} onValueChange={value=>{
          if (clinic&&value!==clinic) setNext(value)
          else if (!clinic) changeClinic(value)
        }} />:
        <a className="table-link" href="#/clinics">Добавить клинику</a>}</Result>
      {clinic&&<ClinicFields key={clinic} clinic={clinic} owner={owner} csrf={csrf} draft={draft} />}
      <Dialog open={!!next} onOpenChange={open=>{if(!open)setNext('')}}>
        <DialogContent>
          <DialogHeader><DialogTitle>Сменить клинику?</DialogTitle>
            <DialogDescription>Врач, филиал, комментарий, оттенок и срок будут очищены. Тариф пересчитается для новой клиники.</DialogDescription>
          </DialogHeader>
          <DialogFooter className="flex-wrap">
            <Button variant="ghost" onClick={()=>setNext('')}>Отмена</Button>
            {draft.current.item&&<Button variant="outline" onClick={()=>changeClinic(next,true)}>Оставить работу и зубы</Button>}
            <Button onClick={()=>changeClinic(next)}>Очистить форму</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  </>
}

function ClinicFields({clinic,owner,csrf,draft}) {
  const branches=useQuery('clinic-branches',{clinic})
  const doctors=useQuery('clinic-doctors',{clinic})
  const [doctor,setDoctor]=useState(draft.current.doctor||'')
  const [branch,setBranch]=useState(draft.current.branch||'')
  const [item,setItem]=useState(draft.current.item||null)
  const [kind,setKind]=useState(draft.current.kind||'single')
  const [teeth,setTeeth]=useState(draft.current.teeth||[])
  const [shade,setShade]=useState(draft.current.shade||'')
  const [due,setDue]=useState(draft.current.due||'')
  const [note,setNote]=useState(draft.current.note||'')
  const [mode,setMode]=useState(draft.current.mode||'self')
  useEffect(()=>{
    draft.current={clinic,doctor,branch,item,kind,teeth,shade,due,note,mode}
  },[draft,clinic,doctor,branch,item,kind,teeth,shade,due,note,mode])
  const site=branches.data?.length===1?branches.data[0].id:branch
  const ready=!!branches.data&&(!branches.data.length||site)&&(mode==='self'||site)&&due&&(kind==='model'||
    (shade.trim()&&teeth.length>=(kind==='bridge'?2:1)&&!(kind==='single'&&teeth.length>20)))
  function toggle(value) {
    setTeeth(current=>current.includes(value)?current.filter(x=>x!==value):[...current,value])
  }
  return <>
    <div className="grid gap-4 sm:grid-cols-2">
      <Result state={doctors}>{rows=>rows.length?
        <Choice label="Врач" value={doctor} onValueChange={setDoctor} options={choices(rows)} />:
        <a className="table-link" href={'#/clinics/'+clinic+'?mode=doctors'}>Добавить врача</a>}</Result>
      <Result state={branches}>{rows=>rows.length?
        <Choice label="Филиал" value={site} onValueChange={setBranch} options={choices(rows)} />:
        <p className="self-end text-muted-foreground">Без филиала</p>}</Result>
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
      <Choice label="Конструкция" value={kind} onValueChange={v=>{setKind(v);setTeeth([]);setShade('')}}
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
    <Field label="Комментарий для техника" maxLength={500} value={note} onChange={event=>setNote(event.target.value)} />
    {item&&doctor?<Quote key={doctor+item.id} owner={owner} csrf={csrf} ready={ready} draft={draft}
      scope={{clinic,doctor_id:doctor,catalog_id:item.id}}
      details={{branch:site,kind,teeth,shade,note,due_on:due,source:'digital',handover_mode:mode}} />:
      <p className="text-sm text-muted-foreground">Для расчёта выберите врача и работу из каталога.</p>}
  </>
}

function Quote({owner,csrf,scope,details,ready,draft}) {
  const quote=useQuery('journal-quote',scope)
  const save=useMutation(csrf)
  const change=useMutation(csrf)
  const quantity=details.kind==='model'?1:details.teeth.length
  return <section className="space-y-3 border-t pt-4">
    <Result state={quote}>{q=><>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div aria-live="polite">
          <p className="text-sm text-muted-foreground">{priceSources[q.source]} · {quantity} × {rub(q.price)}</p>
          <strong className="text-xl">{rub(q.price*quantity)}</strong>
        </div>
        <Button type="button" disabled={!ready||!!q.reason||save.pending||change.pending}
          onClick={()=>save.send('journal-create',{...scope,...details,version:q.version},created=>{
            draft.current={}
            window.location.hash='#/journal/'+created.id
          })}>Принять наряд</Button>
      </div>
      <Problem>{q.reason}</Problem>
      <p className="text-sm text-muted-foreground">{q.allow_partial_handoff?
        'Клиника принимает готовые изделия по отдельности. Мост выдаётся целиком.':
        'Выдача только полным комплектом.'}</p>
      {owner&&<details className="text-sm">
        <summary className="cursor-pointer font-medium text-primary">Правило выдачи клиники</summary>
        <p className="my-2 text-muted-foreground">Изменение применяется ко всем новым нарядам этой клиники. Условия принятых нарядов сохранятся.</p>
        <Button type="button" variant="outline" disabled={change.pending||save.pending}
          onClick={()=>change.send('journal-policy',{clinic:scope.clinic,allow_partial_handoff:!q.allow_partial_handoff},quote.refresh)}>
          {q.allow_partial_handoff?'Выдавать только полным комплектом':'Разрешить частичную выдачу'}
        </Button>
      </details>}
      {owner&&<details className="text-sm"><summary className="cursor-pointer font-medium text-primary">Индивидуальный тариф врача</summary>
        <form className="mt-3 flex flex-wrap items-end gap-3" onSubmit={event=>{
          event.preventDefault()
          change.send('journal-rate',{...scope,revision:q.revision,...fields(event.currentTarget)},quote.refresh)
        }}>
          <Field label="Цена, ₽" name="price" inputMode="decimal" defaultValue={q.rate?q.rate.price/100:''} required />
          <Field label="Действует с" type="date" name="valid_from" defaultValue={q.rate?.valid_from||q.as_of} required />
          <Field label="По" type="date" name="valid_to" defaultValue={q.rate?.valid_to||''} />
          <Button type="submit" variant="outline" disabled={change.pending||save.pending}>Сохранить тариф</Button>
        </form>
      </details>}
    </>}</Result>
    <Problem>{change.error||save.error}</Problem>
    {(save.error||change.error)&&<Button variant="outline" onClick={()=>{save.setError('');change.setError('');quote.refresh()}}>Обновить расчёт</Button>}
  </section>
}
