import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Fragment, useEffect, useRef, useState } from 'react'
import { ArrowRight, Pencil, Plus, Save, Undo2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { useMutation } from './api'
import { CatalogPicker } from './catalog'
import { PresetField } from './dental-presets'
import { FdiField, ToothGrid, readFdi } from './fdi'
import { oneTimeCents } from './journal-amounts'
import { workFields } from './work-fields'
import { contentLabel, explicitQuantity } from './work-kinds'
import { Choice, DeleteButton, Field, Heading, Problem, date, rub, statusLabels } from './ui'

const money=value=>(Number(value)/100).toFixed(2)
const units=[['single','Отдельные изделия'],['bridge','Звенья моста']]
const manualUnits=[...units,['set','Комплект'],['service','Услуга']]
const catalogUnits=[...units,['model','Модель без зубов']]

function line(item,catalog) {
  const shape=catalog?.journal_kind
  const kind=shape==='ask'?'':shape||item?.construction||''
  return {
    key:item?.id??crypto.randomUUID(), item, catalog, kind,
    name:item?.name??catalog?.name??'',teeth:item?.teeth??'',shade:item?.shade??'',
    material:item?.material??catalog?.material??'',implant_system:item?.implant_system??'',
    work_content:item?.work_content??'',quantity:String(item?.quantity??(kind==='bridge'?2:1)),
    price:money(item?.unit_price??catalog?.price??0),
  }
}

function initial(order) {
  const {doctor_id,doctor,title,due_on,priority}=order
  return {title,due_on,priority,doctorId:doctor_id||(doctor?'manual':'none'),
    doctor:doctor_id?'':doctor||'',rows:order.items.filter(item=>!item.canceled_at).map(item=>line(item))}
}

// Keep the original value for an unchanged field, including legacy FDI separators.
// Passing only line IDs and editable values also keeps catalog snapshots on the server.
function payload({title,due_on,priority,doctorId,doctor,rows}) {
  return {title:title.trim(),due_on,priority,doctor_id:['manual','none'].includes(doctorId)?'':doctorId,
    doctor:doctorId==='manual'?doctor.trim():'',
    items:rows.filter(r=>!r.removed).map(r=>{
      const {item,catalog,kind}=r
      const amount=oneTimeCents(r.price)
      const teeth=r.teeth===item?.teeth?r.teeth:(readFdi(r.teeth,kind).values?.join(' ')??r.teeth)
      return {...(item?{id:item.id}:{unit_mode:kind}),
        ...(catalog&&{catalog_id:catalog.id,catalog_price:catalog.price,entry_revision:catalog.entry_revision}),
        name:r.name.trim(),teeth,material:r.material.trim(),shade:r.shade.trim(),
        implant_system:r.implant_system.trim(),work_content:r.work_content.trim(),
        quantity:r.quantity,price:amount===null?r.price:money(amount)}
    })}
}

function editGroups(rows) {
  const groups=[]
  const positions=new Map()
  rows.forEach((row,index)=>{
    const original=row.item
    const key=!row.removed&&original?.construction==='single'&&original.sku&&original.teeth?
      JSON.stringify([original.sku,original.name,original.material,original.shade,original.unit_price,
        original.implant_system,original.work_content]):row.key
    const entry={row,index}
    const group=positions.get(key)
    if (group) group.push(entry)
    else {
      positions.set(key,[entry])
      groups.push(positions.get(key))
    }
  })
  return groups
}

function Doctor({order,draft,change}) {
  const {doctors,doctor_reason}=order.edit
  if (doctor_reason) return <Field label="Врач" value={order.doctor||'Не указан'} readOnly/>
  const options=doctors.map(row=>[row.id,row.name])
  if (order.doctor_id&&!doctors.some(row=>row.id===order.doctor_id)) options.unshift([order.doctor_id,order.doctor])
  return <div className="space-y-2">
    <Choice label="Врач" value={draft.doctorId} onValueChange={doctorId=>change({doctorId})}
      options={[[ 'none','Не указан' ],...options,[ 'manual','Указать вручную' ]]}/>
    {draft.doctorId==='manual'&&<Field label="ФИО врача" value={draft.doctor} required maxLength={100}
      onChange={event=>change({doctor:event.target.value})}/>}
  </div>
}

function EditLine({row,index,edit,change,remove}) {
  const {catalog,item,kind}=row
  const lock=(item&&edit.items[item.id])||{}
  const fixed=!!lock.fields_reason
  const readName=fixed||!!catalog||!!lock.name_reason
  const readMaterial=fixed||!!catalog?.material||!!lock.material_reason
  const chooseKind=!item&&(!catalog||catalog.journal_kind==='ask')
  const rules=workFields(catalog,kind)
  const {values:teeth=[],error}=readFdi(row.teeth,kind)
  const countFixed=!!lock.quantity_reason||(!item&&kind==='model')
  const priceFixed=!!catalog||!!item&&(!edit.can_price||!!lock.price_reason)
  const restrictions=[...new Set([lock.fields_reason,lock.name_reason,lock.material_reason,lock.quantity_reason,lock.price_reason,lock.remove_reason].filter(Boolean))]
  function setTeeth(value) {
    const n=readFdi(value,kind).values?.length
    const auto=!item&&!row.manualCount&&n&&!countFixed&&['single','bridge'].includes(kind)
    change({teeth:value,...(auto&&{quantity:String(n)})})
  }
  function toggle(n) {
    setTeeth((teeth.includes(n)?teeth.filter(t=>t!==n):[...teeth,n]).join(' '))
  }
  const position=index+1
  if (row.removed) return <div data-edit-line="" className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/40 p-3 text-sm">
    <span className="min-w-0 text-muted-foreground [overflow-wrap:anywhere]">Убрано · {item.name} {item.teeth}</span>
    <Button type="button" size="sm" variant="outline" onClick={()=>change({removed:false})}><Undo2/>Вернуть</Button>
  </div>
  return <section data-edit-line="" aria-label={'Работа '+position} className="@container min-w-0 space-y-3 rounded-xl border p-3 sm:p-4">
    <div className="flex items-center justify-between gap-2">
      <strong className="min-w-0 text-sm [overflow-wrap:anywhere]">
        {position}. {item?.name||catalog?.name||'Работа вне прайса'}
        {(item?.sku||catalog?.sku)&&<span className="font-normal text-muted-foreground"> · {item?.sku||catalog.sku}</span>}
      </strong>
      {remove&&!lock.remove_reason&&<DeleteButton size="icon" aria-label={'Удалить работу на зубах '+row.teeth} onClick={remove}/>}
    </div>
    <div className="order-line-fields">
      <Field label="Конструкция" maxLength={120} required value={row.name} readOnly={readName}
        onChange={e=>change({name:e.target.value})}/>
      {chooseKind&&<Choice required label="Единица расчёта" placeholder="Выберите способ расчёта"
        value={kind} options={catalog?catalogUnits:manualUnits}
        onValueChange={kind=>change({kind,...(kind==='model'?{quantity:'1',teeth:'',shade:''}:
          kind==='bridge'&&row.quantity==='1'?{quantity:'2'}:{})})}/>}
      {(rules.material!=='hidden'||row.material)&&
        (readMaterial&&!catalog?.material?<Field label="Материал" readOnly value={row.material}/>:
          <PresetField value={row.material} readOnly={readMaterial} onValueChange={material=>change({material})}/>)}
      {(rules.shade!=='hidden'||row.shade)&&
        (fixed?<Field label="Оттенок" readOnly value={row.shade}/>:
          <PresetField shade value={row.shade} onValueChange={shade=>change({shade})}/>)}
      <Field className="line-quantity" label={kind==='bridge'?'Звеньев в мосте':'Количество'} type="number"
        min={kind==='bridge'?2:1} max={kind==='single'?20:100} value={row.quantity} readOnly={countFixed} required
        onChange={e=>change({quantity:e.target.value,manualCount:true})}/>
      <Field className="line-price" label="Цена за ед., ₽" value={row.price} inputMode="decimal" readOnly={priceFixed} required
        onChange={e=>change({price:e.target.value})}/>
      {(rules.implant_system!=='hidden'||row.implant_system)&&<Field label="Система импланта" maxLength={100}
        value={row.implant_system} readOnly={fixed} onChange={e=>change({implant_system:e.target.value})}/>}
    </div>
    {(explicitQuantity(kind)||row.work_content)&&<Field label={explicitQuantity(kind)?contentLabel(kind):'Состав работы'}
      value={row.work_content} readOnly={fixed} maxLength={300} onChange={e=>change({work_content:e.target.value})}/>}
    {(kind!=='model'||row.teeth)&&<div className="flex flex-wrap items-end gap-3">
      {fixed?<Field label="Зубы FDI" value={row.teeth} readOnly/>:<>
        <FdiField value={row.teeth} change={setTeeth} error={error} name={'teeth'+index}/>
        <Button type="button" variant="outline" aria-expanded={!!row.chart} onClick={()=>change({chart:!row.chart})}>
          {row.chart?'Скрыть схему':'Выбрать на схеме'}
        </Button>
      </>}
    </div>}
    {row.chart&&kind!=='model'&&<ToothGrid teeth={teeth} disabled={!!error} toggle={toggle}/>}
    {!!Number(item?.price_adjustment)&&<p className="text-sm text-muted-foreground">
      Корректировка по позиции · {rub(item.price_adjustment)}
    </p>}
    {restrictions.map(text=><p key={text} className="text-sm text-muted-foreground">{text}</p>)}
  </section>
}

export function OrderEditPage({order,csrf,close,saved}) {
  const {edit}=order
  const [draft,setDraft]=useState(()=>initial(order))
  const [original]=useState(()=>JSON.stringify(payload(draft)))
  const [reason,setReason]=useState('')
  const [confirmed,setConfirmed]=useState(false)
  const [discard,setDiscard]=useState(false)
  const [selected,setSelected]=useState([])
  const [appliedTeeth,setAppliedTeeth]=useState(false)
  const [expanded,setExpanded]=useState(null)
  const update=useMutation(csrf)
  const form=useRef(null)
  const next=payload(draft)
  const changed=JSON.stringify(next)!==original
  const dirty=changed||!!reason.trim()
  const count=next.items.length
  const allowed=changed&&count>0&&count<=20&&reason.trim()&&(!edit.confirm||confirmed)
  useEffect(()=>{
    if (!dirty) return
    const warn=event=>{event.preventDefault();event.returnValue=true}
    window.addEventListener('beforeunload',warn)
    return ()=>window.removeEventListener('beforeunload',warn)
  },[dirty])
  function cancel() {
    if (update.pending) return
    if (dirty) setDiscard(true)
    else close()
  }
  function change(patch) {
    setDraft(old=>({...old,...patch}))
    setConfirmed(false)
    update.setError('')
  }
  function changeLine(index,patch) {
    change({rows:draft.rows.map((r,i)=>i===index?{...r,...patch}:r)})
  }
  function add(lines) {
    if (count+lines.length>20) return false
    const added=lines.map(row=>selected.length&&row.kind!=='model'
      ?{...row,kind:row.kind||'single',teeth:selected.join(' '),
        quantity:['','single','bridge'].includes(row.kind)?String(selected.length):row.quantity}
      :row)
    setExpanded(added[0]?.key??null)
    setAppliedTeeth(true)
    change({rows:[...draft.rows,...added]})
    return true
  }
  function chooseTooth(tooth,event) {
    const extend=event.ctrlKey||event.metaKey||event.shiftKey
    const active=draft.rows.filter(row=>!row.removed).map(row=>({row,teeth:readFdi(row.teeth,row.kind).values??[]}))
    if (!extend) {
      const match=active.find(entry=>entry.row.key===expanded&&entry.teeth.includes(tooth))??
        active.findLast(entry=>entry.teeth.includes(tooth))
      if (match) {
        setSelected(match.teeth)
        setExpanded(match.row.key)
        setAppliedTeeth(true)
        return
      }
    }
    const current=appliedTeeth?[]:selected
    const next=extend?(current.includes(tooth)?current.filter(item=>item!==tooth):[...current,tooth]):
      current.length===1&&current[0]===tooth?[]:[tooth]
    const match=next.length?active.findLast(entry=>entry.teeth.length===next.length&&next.every(item=>entry.teeth.includes(item))):null
    setSelected(next)
    setExpanded(match?.row.key??null)
    setAppliedTeeth(false)
  }
  function submit(event) {
    event.preventDefault()
    if (!allowed||update.pending) return
    const invalid=next.items.findIndex(r=>oneTimeCents(r.price)===null||readFdi(r.teeth).error||(!r.id&&!r.unit_mode))
    if (invalid!==-1) {
      const row=next.items[invalid]
      const message=readFdi(row.teeth).error||(!row.id&&!row.unit_mode?'Выберите единицу расчёта.':'Проверьте цену за единицу.')
      return update.setError('Работа '+(invalid+1)+'. '+message)
    }
    update.send('order-edit',{id:order.id,version:edit.version,...next,reason:reason.trim(),confirmed},saved)
  }
  return <div className="order-entry space-y-4">
      <Heading title={'Редактировать наряд № '+order.number} description={order.clinic+' · '+statusLabels[order.status]}/>
      <Button type="button" variant="outline" disabled={update.pending} onClick={cancel}>Назад</Button>
      <form ref={form} tabIndex={-1} className="min-w-0 space-y-4 outline-none" onSubmit={submit}>
        <fieldset disabled={update.pending} className="@container min-w-0 space-y-4 [&_input[readonly]]:bg-muted/50 [&_input[readonly]]:text-muted-foreground">
          <section className="panel space-y-4 p-5"><h2 className="font-semibold">Основное</h2><div className="entry-basics">
            <Field label="Клиника" value={order.clinic} readOnly/>
            <Field label="Название наряда" value={draft.title} required maxLength={160} onChange={e=>change({title:e.target.value})}/>
            <Doctor order={order} draft={draft} change={change}/>
            <Field label="Срок" type="date" value={draft.due_on} required onChange={e=>change({due_on:e.target.value})}/>
            <Choice label="Приоритет" value={draft.priority} onValueChange={priority=>change({priority})}
              options={[[ 'normal','Обычный' ],[ 'urgent','Срочный' ]]}/>
          </div>
          {edit.doctor_reason&&<p className="text-sm text-muted-foreground">{edit.doctor_reason}</p>}</section>
          <section className="panel space-y-4 p-5">
            {edit.can_add&&<ToothGrid teeth={selected} assigned={draft.rows.filter(row=>!row.removed)
              .flatMap(row=>readFdi(row.teeth,row.kind).values??[])} toggle={chooseTooth}/>}
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h3 className="font-[650]">Работы · {count}</h3>
            {edit.can_add&&<div className="flex max-w-full flex-wrap gap-2">
              <CatalogPicker clinic={order.clinic_id} doctor={next.doctor_id} showPlan
                remaining={()=>20-count} disabled={count>=20} triggerLabel="Выбрать из прайса"
                onAdd={items=>add(items.map(item=>line(null,item)))}/>
              {edit.can_manual&&<Button type="button" className="h-auto min-h-9 whitespace-normal" variant="outline"
                disabled={count>=20} onClick={()=>add([line()])}><Plus/>Работа вне прайса</Button>}
            </div>}
          </div>
          {edit.add_reason&&<p className="text-sm text-muted-foreground">{edit.add_reason}</p>}
          <div data-register="" className="rounded-lg border">
            <div className="toolbar justify-end"><span data-register-columns="" className="empty:hidden"/></div>
            <Table className="register-table order-work-lines" aria-label="Позиции наряда">
              <TableHeader><TableRow>{['Работа','Зубы','Количество','Цена за ед.','Действия'].map(label=><TableHead key={label}>{label}</TableHead>)}</TableRow></TableHeader>
              <TableBody>{editGroups(draft.rows).map(group=>{
                const {row,index}=group[0]
                const shown=group.some(item=>item.row.key===expanded)||row.removed
                const keys=new Set(group.map(item=>item.row.key))
                const canRemove=group.every(item=>!edit.items[item.row.item?.id]?.remove_reason)
                const removeGroup=()=>change({rows:draft.rows.flatMap(item=>keys.has(item.key)?item.item?[{...item,removed:true}]:[]:[item])})
                const total=group.reduce((sum,item)=>sum+Number(item.row.quantity||0),0)
                const prices=new Set(group.map(item=>oneTimeCents(item.row.price)))
                const price=prices.size===1?[...prices][0]:null
                return <Fragment key={row.key}>
                  {!row.removed&&<TableRow>
                    <TableCell>{row.name||'Работа вне прайса'}</TableCell>
                    <TableCell>{group.map(item=>item.row.teeth).filter(Boolean).join(', ')||'—'}</TableCell>
                    <TableCell>{total}</TableCell><TableCell>{price==null?'—':rub(price)}</TableCell>
                    <TableCell><div className="flex justify-end gap-2">
                      <Button type="button" variant="outline" size="icon-sm" aria-label={'Редактировать позицию '+(index+1)}
                        aria-expanded={shown} onClick={()=>setExpanded(shown?null:row.key)}><Pencil/></Button>
                      {canRemove&&<DeleteButton size="icon-sm" aria-label={'Удалить позицию '+(index+1)} onClick={removeGroup}/>}
                    </div></TableCell>
                  </TableRow>}
                  <TableRow hidden={!shown} onInvalidCapture={()=>setExpanded(row.key)}>
                    <TableCell colSpan={5}><div className="space-y-2">{group.map(({row:line,index:position})=>
                      <EditLine key={line.key} row={line} index={position} edit={edit} change={patch=>changeLine(position,patch)}
                        remove={group.length>1&&!row.removed?()=>changeLine(position,{removed:true}):undefined}/>
                    )}</div></TableCell>
                  </TableRow>
                </Fragment>
              })}</TableBody>
            </Table>
          </div>
          </section>
          {!count&&<Problem>В наряде должна остаться хотя бы одна работа.</Problem>}
          {count>20&&<Problem>В наряде может быть не более 20 позиций.</Problem>}
          {edit.financial_note&&<p className="text-sm text-muted-foreground">{edit.financial_note}</p>}
          <Field label="Причина изменения" required maxLength={300} value={reason} placeholder="Например, врач уточнил оттенок"
            onChange={e=>{setReason(e.target.value);update.setError('')}}/>
          {edit.confirm&&<div className="space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
            <p>{order.status==='ready'?'Наряд уже готов. Перед выдачей сверьте изделия с правками.':
              'Работы уже начались. Проверьте изменения до продолжения производства.'} Назначенные техники получат уведомление.</p>
            <Label><Checkbox checked={confirmed} onCheckedChange={v=>setConfirmed(v===true)}/>Подтверждаю изменения</Label>
          </div>}
        </fieldset>
        <Problem>{update.error}</Problem>
        <DialogFooter className="border-t pt-4">
          <Button type="button" variant="outline" disabled={update.pending} onClick={cancel}>Отмена</Button>
          <Button type="submit" disabled={!allowed||update.pending}><Save/>{update.pending?'Сохраняем…':'Сохранить изменения'}</Button>
        </DialogFooter>
      </form>
      {discard&&<Dialog open onOpenChange={setDiscard}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Выйти без сохранения?</DialogTitle>
            <DialogDescription>Изменения в наряде № {order.number} будут потеряны.</DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={()=>setDiscard(false)}>Продолжить правки</Button>
            <Button type="button" variant="destructive" onClick={close}>Выйти без сохранения</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>}
  </div>
}

export function OrderEditDialog({order,close,openTab,...props}) {
  return <Dialog open onOpenChange={open=>{if(!open)close()}}>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>Наряд № {order.number}</DialogTitle>
        <DialogDescription>{order.edit.reason}</DialogDescription>
      </DialogHeader>
      <DialogFooter>
        <Button type="button" variant="outline" onClick={close}>Закрыть</Button>
        {['transferred','delivered','closed'].includes(order.status)&&<>
          <Button type="button" variant="outline" onClick={()=>openTab('docs')}>Документы</Button>
          {!!order.warranty_item_ids?.length&&<Button type="button" onClick={()=>openTab('warranty')}>Рекламации</Button>}
        </>}
      </DialogFooter>
    </DialogContent>
  </Dialog>
}

export function OrderEditHistory({events}) {
  if (!events?.length) return null
  return <section aria-label="Изменения наряда" className="divide-y border-b">
    <h2 className="px-5 py-3 font-semibold">Изменения наряда</h2>
    {events.map((event,index)=><article key={index} className="space-y-2 px-5 py-3 text-sm [overflow-wrap:anywhere]">
      <div className="flex flex-wrap gap-x-3 gap-y-1">
        <strong>{event.author}</strong><span className="text-muted-foreground">{date(event.created_at,true)}</span>
      </div>
      <p>{event.reason}</p>
      <dl className="space-y-2">
        {event.changes.map(({label,before,after},n)=><div key={n} className="grid gap-1 sm:grid-cols-[minmax(8rem,1fr)_2fr]">
          <dt className="text-muted-foreground">{label}</dt>
          <dd className="flex min-w-0 flex-wrap items-center gap-2">
            <span className="text-muted-foreground"><span className="sr-only">Было </span>{before==null||before===''?'—':before}</span>
            <ArrowRight size={14} className="text-muted-foreground" aria-hidden="true"/>
            <span><span className="sr-only">Стало </span>{after==null||after===''?'—':after}</span>
          </dd>
        </div>)}
      </dl>
    </article>)}
  </section>
}
