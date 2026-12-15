import { PresetField } from './dental-presets'
import { explicitQuantity, contentLabel, quantityLabel, quantity, groupHint } from './work-kinds'
import { workParameters, fieldNames } from './work-fields'
import { useId, useRef, useState } from 'react'
import { Pencil, Plus } from 'lucide-react'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { CatalogPicker, QuickWork } from './catalog'
import { DeleteButton, Choice, Field, Problem } from './ui'
import { inputLabels } from './samples'
import { ToothGrid, FdiField, readFdi } from './fdi'

// Save only unfinished text alongside the last complete selection.
// The ordinary draft and the order use the same canonical array.
export function draftWork(w) {
  if (w.fdi_entry===undefined||readFdi(w.fdi_entry,w.kind).error) return w
  return {...w,fdi_entry:undefined}
}

const types={single:'Отдельные изделия',bridge:'Мост',model:'Модель без зубов',repair:'Ремонт',kit:'Комплект'}

export function catalogWork({id,name,sku,unit,material,journal_kind,implant_required,implant_hidden,shade_rule,material_rule},pickup=false) {
  return makeWork({item:{id,name,sku,unit,material,journal_kind,implant_required,implant_hidden,shade_rule,material_rule}},pickup)
}

export function makeWork(saved={},pickup=false) {
  const item=saved.item||null
  return {key:saved.key||crypto.randomUUID(),item,...(saved.one_time?.length&&{one_time:saved.one_time}),kind:saved.kind||(item?.journal_kind!=='ask'&&item?.journal_kind)||'single',
    no_input_reason:saved.no_input_reason||'',quantity:String(saved.quantity??1),work_content:saved.work_content||'',
    fdi_entry:readFdi(saved.fdi_entry,saved.kind).error?saved.fdi_entry:undefined,
    teeth:saved.teeth||[],shade:saved.shade||'',note:saved.note||'',material:saved.material||'',
    implant_system:saved.implant_system||'',input:saved.input||(pickup?'physical':'digital'),custom:saved.custom||{},
    ...(saved.requires_implant&&{requires_implant:true})}
}

export const hasWork=w=>!!(w.item||w.fdi_entry||w.teeth.length||w.shade.trim()||w.note.trim()||w.material.trim()||w.implant_system.trim()||w.kind!=='single')
export { quantity }
const labels=w=>w.kind==='single'?w.teeth.map(t=>'Зуб '+t):[w.kind==='model'?'Модель':types[w.kind]]
const withoutInput=w=>w.input==='none'||(w.input==='custom'&&labels(w).some(u=>w.custom[u]==='none'))

// A draft imported from the clinic may carry data even before a price is assigned.
function emptySlot(work,pickup) {
  return !hasWork(work)&&!work.one_time?.length&&!work.no_input_reason&&!work.work_content&&
    work.quantity==='1'&&!work.requires_implant&&!Object.keys(work.custom).length&&
    work.input===(pickup?'physical':'digital')
}

function addFromPriceList(works,slot,items,pickup) {
  const [first,...rest]=items.map(item=>catalogWork(item,pickup))
  const rows=slot?works.map(row=>row===slot?first:row):[...works,first]
  return {rows:[...rows,...rest],current:first.key}
}

function resetFields(work,next) {
  return [
    (work.teeth.length||work.fdi_entry)&&!next.teeth.length&&'зубы '+(work.fdi_entry||work.teeth.join(', ')),
    work.shade&&!next.shade&&'оттенок '+work.shade,
    work.material&&!next.material&&'материал',
    work.implant_system&&!next.implant_system&&'система импланта',
    work.quantity!==next.quantity&&'количество',
    work.work_content&&!next.work_content&&'описание работы',
    work.note&&!next.note&&'комментарий для техника',
    (work.input!==next.input||work.no_input_reason!==next.no_input_reason)&&'исходные данные',
    work.one_time?.length&&!next.one_time?.length&&'разовая цена',
  ].filter(Boolean)
}

export function toothWarning(value,id,other,allowed) {
  if (!id||!other||id===other) return 'Зуб '+value+' выбран дважды. Проверьте состав работ.'
  return allowed?.includes(other)?'':'Зуб '+value+' выбран дважды. Для этой пары нет разрешения в каталоге.'
}

export function checkWorks(works,rates) {
  const used=new Map()
  const issues={}
  const missing=new Set()
  let invalidWork=false
  let invalidFdi=false
  const units=[]
  const rows=[]
  for (const w of works) {
    if (!hasWork(w)) continue
    const warn=message=>{issues[w.key]??=message;invalidWork=true}
    const ask=(field,message)=>{issues[w.key]??=message;missing.add(field)}
    const error=readFdi(w.fdi_entry,w.kind).error
    if (error) {
      invalidFdi=true
      warn(error)
    }
    if (!w.item) warn('Выберите работу из прайса или уберите строку.')
    if (explicitQuantity(w.kind)) {
      if (!/^[1-9]\d{0,2}$/.test(w.quantity)||quantity(w)>100) warn('Укажите целое количество по тарифу от 1 до 100.')
    } else if (w.kind!=='model') {
      if (w.teeth.length<(w.kind==='bridge'?2:1)) warn(w.kind==='bridge'?'Для моста выберите минимум два зуба.':'Выберите зубы.')
    }
    const {item,rules,retired}=workParameters(w,rates)
    if (retired.length) warn('Параметры работы изменились. Проверьте прежние значения.')
    if (rules.shade==='required'&&!w.shade.trim()) ask('оттенок','Укажите оттенок.')
    if (rules.material==='required'&&!item?.material&&!w.material.trim()) ask('материал','Укажите материал.')
    if (w.requires_implant&&rules.implant_system==='hidden') warn('Нужен шаблон с системой импланта. Верните проект технику.')
    if (rules.implant_system==='required'&&!w.implant_system.trim()) ask('систему импланта','Укажите систему импланта.')
    for (const value of w.kind==='model'?[w.item?.id]:w.teeth) {
      const prior=used.get(value)||[]
      for (const other of prior) {
        const problem=w.kind==='model'?'Эта модель уже добавлена.':
          toothWarning(value,w.item?.id,other.item?.id,rates?.[w.item?.id]?.together)
        if (problem) {
          invalidFdi=true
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
    if (units.length>20) {
      invalidFdi=true
      warn('В наряде может быть до 20 выдаваемых изделий.')
    }
    if (w.item) rows.push({catalog_id:w.item.id,kind:w.kind,teeth:w.teeth,shade:w.shade,material:w.material,
      ...(explicitQuantity(w.kind)&&{quantity:quantity(w),work_content:w.work_content}),
      ...(input_kinds.includes('none')&&{no_input_reason:w.no_input_reason}),
      implant_system:w.implant_system,note:w.note,input_kinds})
  }
  return {rows,issues,units,invalidFdi,invalidWork,missing:[...missing]}
}

export function WorkFields({works,update,current,select,checked,rates,owner,clinic,doctor,csrf,pickup,recent,locked=false}) {
  const noteId=useId()
  const [replacement,setReplacement]=useState(null)
  const activeTitle=useRef(null)
  const w=works.find(work=>work.key===current)||works[0]
  const {kind,teeth,shade,input,custom,note,item}=w
  const {item:template,rules,retired}=workParameters(w,rates)
  const incomplete=checked.issues[w.key]
  const fixed=item?.journal_kind&&item.journal_kind!=='ask'
  const patch=data=>update(works.map(work=>work===w?{...work,...data}:work))
  const entryError=readFdi(w.fdi_entry,kind).error
  function typeNumbers(text) {
    const {values}=readFdi(text,kind)
    patch({fdi_entry:text,...(values&&{teeth:values})})
  }
  function toggle(value) {
    patch({fdi_entry:undefined,teeth:teeth.includes(value)?teeth.filter(x=>x!==value):[...teeth,value]})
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
  const slot=emptySlot(w,pickup)?w:works.find(row=>emptySlot(row,pickup))
  const capacity=Math.min(20-checked.units.length,20-works.length+(slot?1:0))
  function add(items) {
    if (items.length>capacity) return false
    const next=addFromPriceList(works,slot,items,!!pickup)
    update(next.rows)
    select(next.current)
  }
  function apply(next) {
    update(works.map(row=>row===w?next:row))
    select(next.key)
    setReplacement(null)
  }
  // Quick search can fill a row proposed by the clinic. Keep its fields unless
  // changing the construction makes them incompatible.
  function assign(next) {
    if (next.kind!==w.kind) next={...next,teeth:[],fdi_entry:undefined,custom:{},quantity:'1',work_content:'',shade:'',
      one_time:undefined,input:next.input==='custom'?'digital':next.input}
    const lost=resetFields(w,next)
    if (lost.length) setReplacement({key:w.key,next,lost,construction:true})
    else apply(next)
  }
  function choose([row]) {
    const next=catalogWork(row,!!pickup)
    assign({...w,item:next.item,kind:next.item.journal_kind==='ask'?w.kind:next.kind})
  }
  function replace([row]) {
    const next=catalogWork(row,!!pickup)
    if (w.requires_implant) next.requires_implant=true
    setReplacement({key:w.key,next,lost:resetFields(w,next)})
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
    {!locked&&<div className="entry-work-title flex flex-wrap items-center justify-between gap-3 border-t pt-4">
      <strong>{works.length>1||item?'Работы':'Выберите работу'}</strong>
      <CatalogPicker clinic={clinic} doctor={doctor} owner={owner} csrf={csrf} remaining={()=>capacity}
        disabled={capacity<=0} triggerLabel="Добавить из прайса" addLabel="Добавить" onAdd={add}/>
    </div>}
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
        {!locked&&<DeleteButton size="icon" aria-label={'Убрать работу '+(index+1)} onClick={()=>remove(work.key)}/>}
      </div>)}
    </div>}
    {item&&<div ref={activeTitle} className="entry-work-title flex flex-wrap items-center justify-between gap-3">
      <strong>{[item.name,item.sku].filter(Boolean).join(' · ')}</strong>
      {!locked&&<CatalogPicker clinic={clinic} doctor={doctor} remaining={()=>1} triggerLabel="Заменить работу"
        addLabel="Выбрать" onAdd={replace} blockedReason={row=>row.id===item.id?'Текущая работа':''}/>}
    </div>}
    {!locked&&<Dialog open={replacement?.key===w.key} onOpenChange={open=>{if(!open)setReplacement(null)}}>
      {replacement&&<DialogContent className="max-h-[90svh] overflow-y-auto [overflow-wrap:anywhere]"
        onCloseAutoFocus={e=>{
          const trigger=activeTitle.current?.querySelector('button')
          if (trigger) {e.preventDefault();trigger.focus()}
        }}>
        <DialogHeader>
          <DialogTitle>{replacement.construction?'Изменить конструкцию?':'Заменить работу?'}</DialogTitle>
          <DialogDescription>
            {replacement.construction?types[kind]+' → '+types[replacement.next.kind]:
              'Вместо «'+item?.name+'» будет «'+replacement.next.item.name+'». Стоимость пересчитается.'}
            {!!replacement.lost.length&&' Будут сброшены следующие данные — '+replacement.lost.join(', ')+'.'}
          </DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button type="button" variant="outline" onClick={()=>setReplacement(null)}>Вернуться</Button>
          <Button type="button" onClick={()=>apply(replacement.next)}>{replacement.construction?'Изменить':'Заменить'}</Button>
        </DialogFooter>
      </DialogContent>}
    </Dialog>}
    {!item&&!locked&&<QuickWork key={JSON.stringify([w.key,clinic,doctor])} clinic={clinic} doctor={doctor} onAdd={choose}/>}
    {!item&&recent?.length>0&&<div className="flex flex-wrap items-center gap-2">
      <span className="text-sm text-muted-foreground">Недавние работы</span>
      {recent.map(row=><Button key={row.id} type="button" variant="outline" size="sm"
        className="h-auto max-w-full whitespace-normal" onClick={()=>choose([row])}>{row.name} · {row.sku}</Button>)}
    </div>}
    {(locked||hasWork(w))&&<>
    <div className="grid gap-4 sm:grid-cols-2">
      {fixed||locked?<div className="text-sm"><p className="mb-1 font-medium">Конструкция</p>{types[kind]}{locked&&' · '+teeth.join(', ')}</div>:
        <Choice label="Конструкция" value={kind} onValueChange={v=>assign({...w,kind:v})}
          options={Object.entries(types)} />}
      {explicitQuantity(kind)&&<>
        <Field label={quantityLabel(item?.unit)} type="number" min={1} max={100} step={1} required value={w.quantity}
          onChange={event=>patch({quantity:event.target.value})} />
        <Field label={contentLabel(kind)} value={w.work_content} maxLength={300} onChange={event=>patch({work_content:event.target.value})} />
      </>}
      {rules.shade!=='hidden'&&<PresetField shade aria-required={rules.shade==='required'} value={shade} onValueChange={shade=>patch({shade})}/>}
      {rules.material!=='hidden'&&(template?.material?<div className="text-sm"><p className="mb-1 font-medium">Материал</p>{template.material}</div>:
        <PresetField aria-required={rules.material==='required'} value={w.material} onValueChange={material=>patch({material})}/>)}
      {rules.implant_system!=='hidden'&&<Field label={rules.implant_system==='required'?'Система импланта · обязательна':'Система импланта'} value={w.implant_system}
        maxLength={100} onChange={e=>patch({implant_system:e.target.value})} />}
    </div>
    {!!retired.length&&<div className="space-y-2 rounded-lg border p-3 text-sm [overflow-wrap:anywhere]">
      <strong>Эти значения больше не подходят для выбранной работы</strong>
      {retired.map(key=><p key={key}>{fieldNames[key]} · {w[key]}</p>)}
      <DeleteButton onClick={()=>patch(Object.fromEntries(retired.map(k=>[k,''])))}>
        Убрать прежние значения
      </DeleteButton>
    </div>}
    {!locked&&kind!=='model'&&<div role="group" aria-label="Выбор зубов" className="min-w-0 space-y-2">
      <div className="grid items-end gap-2 sm:grid-cols-2 sm:gap-4">
        <FdiField value={w.fdi_entry??teeth.join(' ')} change={typeNumbers} error={entryError}
          undo={()=>patch({fdi_entry:undefined})}/>
        <p className="text-sm text-muted-foreground">{explicitQuantity(kind)?groupHint:kind==='bridge'?'Один мост. Оплата по числу звеньев.':'Каждый выбранный зуб создаёт отдельное изделие.'}
          {teeth.length>0&&' Выбрано '+teeth.length}</p>
      </div>
      <ToothGrid key={w.key} teeth={teeth} toggle={toggle} disabled={!!entryError}/>
    </div>}
    <Choice label="Что передаёт клиника" value={input} onValueChange={v=>selectInput(v)}
      options={[...sources,...(!locked&&kind==='single'?[['custom','Указать по изделиям']]:[])]} />
    {input==='custom'&&<div className="grid gap-3 sm:grid-cols-2">{units.map(u=>
      <Choice key={u} label={u} options={sources} value={custom[u]||'digital'}
        onValueChange={v=>selectInput(v,u)} />)}</div>}
    {exempt&&<div className="space-y-2 rounded-lg border bg-muted/40 p-3 text-sm [overflow-wrap:anywhere]">
      {reason?<><p className="font-medium">Без исходника по шаблону</p><p>{reason}</p>
        {reason!==w.no_input_reason&&<Button type="button" variant="outline" onClick={()=>patch({no_input_reason:reason})}>
          Подтвердить основание</Button>}</>:<p>Проверьте врача и шаблон. Разрешение на работу без исходника не подтверждено.</p>}
    </div>}
    <div className="field">
      <Label htmlFor={noteId}>Комментарий для техника</Label>
      <Textarea id={noteId} rows={2} maxLength={500} value={note} onChange={e=>patch({note:e.target.value})}/>
    </div>
    {works.length===1&&!entryError&&checked.invalidWork&&<Problem>{incomplete}</Problem>}
    {!locked&&<div className="flex flex-wrap gap-2">
      <Button type="button" variant="outline" onClick={addBlank}
        disabled={!item||!!incomplete&&(checked.invalidWork||checked.invalidFdi)||works.length>=20||works.some(row=>!hasWork(row))||checked.units.length>=20}>
        <Plus />Добавить работу</Button>
      {works.length===1&&hasWork(w)&&<DeleteButton onClick={()=>remove(w.key)}>Убрать работу</DeleteButton>}
    </div>}
    </>}
  </>
}
