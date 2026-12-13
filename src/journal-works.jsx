import { explicitQuantity, contentLabel, quantityLabel, quantity, groupHint } from './work-kinds'
import { workParameters, fieldNames } from './work-fields'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { CatalogPicker } from './catalog'
import { Choice, Field, Problem } from './ui'
import { inputLabels } from './samples'

const arches=['18 17 16 15 14 13 12 11 21 22 23 24 25 26 27 28','48 47 46 45 44 43 42 41 31 32 33 34 35 36 37 38']
const types={single:'Отдельные изделия',bridge:'Мост',model:'Модель без зубов',repair:'Ремонт',kit:'Комплект'}

export function ToothGrid({teeth,toggle}) {
  return <>
      {arches.map((arch,index)=><div className="grid grid-cols-1 gap-2 sm:grid-cols-2 sm:gap-4" key={arch}
        role="group" aria-label={index?'Нижняя челюсть':'Верхняя челюсть'}>
        {[0,8].map(start=><div className="grid grid-cols-8 gap-1" key={start}>
          {arch.split(' ').slice(start,start+8).map(n=><Button type="button" className="min-w-0 px-0" key={n}
            aria-pressed={teeth.includes(n)} variant={teeth.includes(n)?'default':'outline'} onClick={()=>toggle(n)}>{n}</Button>)}
        </div>)}
      </div>)}
  </>
}

export function makeWork(saved={},pickup=false) {
  const item=saved.item||null
  return {key:saved.key||crypto.randomUUID(),item,kind:saved.kind||(item?.journal_kind!=='ask'&&item?.journal_kind)||'single',
    no_input_reason:saved.no_input_reason||'',quantity:String(saved.quantity??1),work_content:saved.work_content||'',
    teeth:saved.teeth||[],shade:saved.shade||'',note:saved.note||'',material:saved.material||'',
    implant_system:saved.implant_system||'',input:saved.input||(pickup?'physical':'digital'),custom:saved.custom||{},
    ...(saved.requires_implant&&{requires_implant:true})}
}

export const hasWork=w=>!!(w.item||w.teeth.length||w.shade.trim()||w.note.trim()||w.material.trim()||w.implant_system.trim()||w.kind!=='single')
export { quantity }
const labels=w=>w.kind==='single'?w.teeth.map(t=>'Зуб '+t):[w.kind==='model'?'Модель':types[w.kind]]
const withoutInput=w=>w.input==='none'||(w.input==='custom'&&labels(w).some(u=>w.custom[u]==='none'))

export function toothWarning(value,id,other,allowed) {
  if (!id||!other||id===other) return 'Зуб '+value+' выбран дважды. Проверьте состав работ.'
  return allowed?.includes(other)?'':'Зуб '+value+' выбран дважды. Для этой пары нет разрешения в каталоге.'
}

export function checkWorks(works,rates) {
  const used=new Map()
  const issues={}
  const units=[]
  const rows=[]
  for (const w of works) {
    if (!hasWork(w)) continue
    const warn=message=>{issues[w.key]??=message}
    if (!w.item) warn('Выберите работу в каталоге или уберите строку.')
    if (explicitQuantity(w.kind)) {
      if (!/^[1-9]\d{0,2}$/.test(w.quantity)||quantity(w)>100) warn('Укажите целое количество по тарифу от 1 до 100.')
    } else if (w.kind!=='model') {
      if (w.teeth.length<(w.kind==='bridge'?2:1)) warn(w.kind==='bridge'?'Для моста выберите минимум два зуба.':'Выберите зубы.')
    }
    const {item,rules,retired}=workParameters(w,rates)
    if (retired.length) warn('Параметры работы изменились. Проверьте прежние значения.')
    if (rules.shade==='required'&&!w.shade.trim()) warn('Укажите оттенок.')
    if (rules.material==='required'&&!item?.material&&!w.material.trim()) warn('Укажите материал.')
    if (w.requires_implant&&rules.implant_system==='hidden') warn('Нужен шаблон с системой импланта. Верните проект технику.')
    if (rules.implant_system==='required'&&!w.implant_system.trim()) warn('Укажите систему импланта.')
    for (const value of w.kind==='model'?[w.item?.id]:w.teeth) {
      const prior=used.get(value)||[]
      for (const other of prior) {
        const problem=w.kind==='model'?'Эта модель уже добавлена.':
          toothWarning(value,w.item?.id,other.item?.id,rates?.[w.item?.id]?.together)
        if (problem) {
          issues[w.key]=problem
          issues[other.key]=problem
        }
      }
      used.set(value,[...prior,w])
    }
    const input_kinds=labels(w).map(label=>{
      const kind=w.input==='custom'?w.custom[label]||'digital':w.input
      const title=w.kind==='bridge'?'Мост '+w.teeth.join(', '):label
      units.push({key:w.key+'-'+label,title:[title,w.item?.name,explicitQuantity(w.kind)&&[w.quantity,w.item?.unit].join(' '),w.work_content].filter(Boolean).join(' · '),kind})
      return kind
    })
    if (input_kinds.includes('none')&&(!w.no_input_reason||w.no_input_reason!==rates?.[w.item?.id]?.no_input_reason))
      warn('Проверьте основание работы без исходника или выберите другой вариант.')
    if (units.length>20) warn('В наряде может быть до 20 выдаваемых изделий.')
    if (w.item) rows.push({catalog_id:w.item.id,kind:w.kind,teeth:w.teeth,shade:w.shade,material:w.material,
      ...(explicitQuantity(w.kind)&&{quantity:quantity(w),work_content:w.work_content}),
      ...(input_kinds.includes('none')&&{no_input_reason:w.no_input_reason}),
      implant_system:w.implant_system,note:w.note,input_kinds})
  }
  return {rows,issues,units}
}

export function WorkFields({works,update,current,select,checked,rates,owner,clinic,doctor,csrf,pickup,recent,locked=false}) {
  const w=works.find(work=>work.key===current)||works[0]
  const {kind,teeth,shade,input,custom,note,item}=w
  const {item:template,rules,retired}=workParameters(w,rates)
  const incomplete=checked.issues[w.key]
  const fixed=item?.journal_kind&&item.journal_kind!=='ask'
  const patch=data=>update(works.map(work=>work===w?{...work,...data}:work))
  function toggle(value) {
    patch({teeth:teeth.includes(value)?teeth.filter(x=>x!==value):[...teeth,value]})
  }
  function addBlank() {
    const next=makeWork({},!!pickup)
    update([...works,next])
    select(next.key)
  }
  function remove(key) {
    const next=works.filter(row=>row.key!==key)
    if (!next.length) next.push(makeWork({},!!pickup))
    update(next)
    if (w.key===key) select(next[0].key)
  }
  function choose(items) {
    const selected=items.map(({id,name,sku,unit,material,journal_kind,implant_required,implant_hidden,shade_rule,material_rule})=>
      makeWork({item:{id,name,sku,unit,material,journal_kind,implant_required,implant_hidden,shade_rule,material_rule}},!!pickup))
    const [first,...rest]=selected
    const replace=!item||first.item.id===item.id
    const next=replace?{...w,item:first.item,kind:fixed||first.item.journal_kind==='ask'?w.kind:first.kind}:first
    if (next.kind!==w.kind) {next.teeth=[];next.custom={};next.quantity='1';next.work_content='';next.shade='';if (next.input==='custom') next.input='digital'}
    update([...works.map(work=>work===w?next:work),...rest])
    select(next.key)
  }
  const units=labels(w)
  const reason=!locked&&rates?.[item?.id]?.no_input_reason
  const exempt=withoutInput(w)
  const sources=Object.entries(inputLabels).filter(([k])=>k==='none'?!!reason:!locked||k!=='physical')
  const selectInput=(v,unit)=>{
    const changes=unit?{custom:{...custom,[unit]:v}}:{input:v}
    if (v==='none') changes.no_input_reason=reason
    patch(changes)
  }
  return <>
    {works.length>1&&<div className="divide-y rounded-lg border" aria-label="Состав наряда">
      {works.map((work,index)=><div key={work.key} className={'flex flex-wrap items-center gap-2 p-3 text-sm '+(w===work?'bg-muted':'')}>
        <button type="button" className="min-w-0 flex-1 cursor-pointer break-words text-left" aria-current={work===w?'true':undefined}
          onClick={()=>select(work.key)}>
          <span className="font-semibold">{index+1}. {work.item?.name||'Новая работа'}</span>
          <span className="block text-muted-foreground">{[types[work.kind],explicitQuantity(work.kind)&&[work.quantity,work.item?.unit].join(' '),work.teeth.join(', '),work.shade].filter(Boolean).join(' · ')}</span>
          {work.work_content&&<span className="block text-muted-foreground">{work.work_content}</span>}
          {withoutInput(work)&&
            <span className="block text-muted-foreground">{work.input==='none'?'Без исходника':'Часть изделий без исходника'}</span>}
          {checked.issues[work.key]&&<span className="block text-destructive">{checked.issues[work.key]}</span>}
        </button>
        <Button type="button" variant="outline" size="icon" aria-label={'Изменить работу '+(index+1)} onClick={()=>select(work.key)}><Pencil /></Button>
        {!locked&&<Button type="button" variant="ghost" size="icon" aria-label={'Убрать работу '+(index+1)} onClick={()=>remove(work.key)}><Trash2 /></Button>}
      </div>)}
    </div>}
    <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-4">
      <strong>{item?[item.name,item.sku].filter(Boolean).join(' · '):'Выберите работу'}</strong>
      {!locked&&<CatalogPicker clinic={clinic} doctor={doctor} owner={owner} csrf={csrf} remaining={()=>21-works.length} addLabel="Выбрать" onAdd={choose} />}
    </div>
    {!item&&recent?.length>0&&<div className="flex flex-wrap items-center gap-2">
      <span className="text-sm text-muted-foreground">Недавние работы</span>
      {recent.map(row=><Button key={row.id} type="button" variant="outline" size="sm"
        className="h-auto max-w-full whitespace-normal" onClick={()=>choose([row])}>{row.name} · {row.sku}</Button>)}
    </div>}
    <div className="grid gap-4 sm:grid-cols-2">
      {fixed||locked?<div className="text-sm"><p className="mb-1 font-medium">Конструкция</p>{types[kind]}{locked&&' · '+teeth.join(', ')}</div>:
        <Choice label="Конструкция" value={kind} onValueChange={v=>patch({kind:v,quantity:'1',work_content:'',teeth:[],shade:'',custom:{},input:input==='custom'?'digital':input})}
          options={Object.entries(types)} />}
      {explicitQuantity(kind)&&<>
        <Field label={quantityLabel(item?.unit)} type="number" min={1} max={100} step={1} required value={w.quantity}
          onChange={event=>patch({quantity:event.target.value})} />
        <Field label={contentLabel(kind)} value={w.work_content} maxLength={300} onChange={event=>patch({work_content:event.target.value})} />
      </>}
      {rules.shade!=='hidden'&&<Field label="Оттенок" placeholder="Например, A2" aria-required={rules.shade==='required'}
        maxLength={40} value={shade} onChange={e=>patch({shade:e.target.value})} />}
      {rules.material!=='hidden'&&(template?.material?<div className="text-sm"><p className="mb-1 font-medium">Материал</p>{template.material}</div>:
        <Field label="Материал" aria-required={rules.material==='required'} value={w.material} maxLength={80} onChange={e=>patch({material:e.target.value})} />)}
      {rules.implant_system!=='hidden'&&<Field label={rules.implant_system==='required'?'Система импланта · обязательна':'Система импланта'} value={w.implant_system}
        maxLength={100} onChange={e=>patch({implant_system:e.target.value})} />}
    </div>
    {!!retired.length&&<div className="space-y-2 rounded-lg border p-3 text-sm [overflow-wrap:anywhere]">
      <strong>Эти значения больше не подходят для выбранной работы</strong>
      {retired.map(key=><p key={key}>{fieldNames[key]} · {w[key]}</p>)}
      <Button type="button" variant="outline" onClick={()=>patch(Object.fromEntries(retired.map(k=>[k,''])))}>
        Убрать прежние значения
      </Button>
    </div>}
    {!locked&&kind!=='model'&&<fieldset className="min-w-0 space-y-2">
      <legend className="mb-1 text-sm font-semibold">Зубы FDI</legend>
      <ToothGrid teeth={teeth} toggle={toggle}/>
      <p className="text-sm text-muted-foreground">{explicitQuantity(kind)?groupHint:kind==='bridge'?'Один мост. Оплата по числу звеньев.':'Каждый выбранный зуб создаёт отдельное изделие.'}
        {teeth.length>0&&' Выбрано '+teeth.length}</p>
    </fieldset>}
    <Choice label="Исходник" value={input} onValueChange={v=>selectInput(v)}
      options={[...sources,...(!locked&&kind==='single'?[['custom','Указать по изделиям']]:[])]} />
    {input==='custom'&&<div className="grid gap-3 sm:grid-cols-2">{units.map(u=>
      <Choice key={u} label={u} options={sources} value={custom[u]||'digital'}
        onValueChange={v=>selectInput(v,u)} />)}</div>}
    {exempt&&<div className="space-y-2 rounded-lg border bg-muted/40 p-3 text-sm [overflow-wrap:anywhere]">
      {reason?<><p className="font-medium">Без исходника по шаблону</p><p>{reason}</p>
        {reason!==w.no_input_reason&&<Button type="button" variant="outline" onClick={()=>patch({no_input_reason:reason})}>
          Подтвердить основание</Button>}</>:<p>Проверьте врача и шаблон. Разрешение на работу без исходника не подтверждено.</p>}
    </div>}
    <Field label="Комментарий для техника" maxLength={500} value={note} onChange={event=>patch({note:event.target.value})} />
    {works.length===1&&<Problem>{incomplete}</Problem>}
    {!locked&&<div className="flex flex-wrap gap-2">
      <Button type="button" variant="outline" onClick={addBlank}
        disabled={!item||!!incomplete||works.length>=20||works.some(row=>!hasWork(row))||checked.units.length>=20}>
        <Plus />Добавить работу</Button>
      {works.length===1&&hasWork(w)&&<Button variant="ghost" type="button" onClick={()=>remove(w.key)}>Убрать работу</Button>}
    </div>}
  </>
}
