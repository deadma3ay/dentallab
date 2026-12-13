import { workFields, neededFields } from './work-fields'
import { explicitQuantity, quantityLabel, contentLabel, groupHint } from './work-kinds'
import { useEffect, useRef, useState } from 'react'
import { RefreshCw, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { api } from './api'
import { Field, Problem, fields, rub } from './ui'
import { toothWarning } from './journal-works'
import { ToothGrid, FdiField, readFdi } from './fdi'
import { ruleText } from './journal-amounts'
import { CatalogPicker } from './catalog'

const sources={doctor:'Тариф врача',contract:'Прайс клиники',catalog:'Общий прайс'}
const numbers=row=>readFdi(row.teeth||'').values||[]
const byTeeth=kind=>kind==='single'||kind==='bridge'
const amount=row=>byTeeth(row.catalog.journal_kind)&&numbers(row).length||Number(row.count??(row.catalog.journal_kind==='bridge'?'':1))

function check(rows,existing,together=null) {
  const used=new Map()
  function remember(n,id) { used.set(n,[...(used.get(n)||[]),id]) }
  for (const row of existing) for (const n of numbers(row)) remember(n,row.catalog_item_id)
  let units=existing.length
  for (const [i,row] of rows.entries()) {
    const kind=row.catalog.journal_kind
    const {error}=readFdi(row.teeth,kind)
    if (error) return 'Позиция '+(i+1)+'. '+error
    const count=amount(row)
    if (!Number.isInteger(count)||count<1||count>100) return kind==='bridge'?'Укажите зубы или количество звеньев моста.':'Проверьте количество.'
    if (kind==='bridge'&&count<2) return 'Для моста нужны минимум два звена.'
    if (kind!=='model') {
      for (const n of numbers(row)) {
        const id=row.catalog.id
        for (const other of used.get(n)||[]) {
          if (!together&&other&&other!==id) continue
          const warning=toothWarning(n,id,other,together?.[id])
          if (warning) return warning
        }
        remember(n,id)
      }
    }
    units+=kind==='single'?count:1
  }
  return units>20?'В наряде может быть до 20 выдаваемых изделий.':''
}

export function usePortalBasket(rows,enabled,clinic,doctor,order=null) {
  const selected=enabled?rows.filter(r=>r.catalog):[]
  const [revision,reload]=useState(0)
  const [result,setResult]=useState(null)
  const previous=useRef(null)
  const problem=check(selected,order?.items||[])
  const basket=selected.map(r=>r.catalog.id+':'+amount(r)).join(',')
  const key=basket&&!problem&&clinic?JSON.stringify([clinic,doctor,basket,order?.id,revision]):null
  useEffect(()=>{
    if (!key) {
      if (!basket) previous.current=null
      return
    }
    const ctrl=new AbortController()
    const timer=setTimeout(async()=>{
      try {
        const data=await api('catalog',{clinic,...(doctor?{doctor_id:doctor}:{}),basket,...(order?{extend:order.id}:{})},{signal:ctrl.signal})
        if (ctrl.signal.aborted) return
        const old=previous.current
        previous.current={clinic,basket,doctor,revision,data}
        const compare=old&&old.basket===basket&&old.clinic===clinic&&(old.doctor!==doctor||old.revision!==revision)
        setResult({key,data,before:compare?old.data:null})
      } catch (error) {
        if (!ctrl.signal.aborted) setResult({key,error:error.message})
      }
    },160)
    return ()=>{clearTimeout(timer);ctrl.abort()}
  },[key])
  const latest=key&&result?.key===key?result:null
  const lines=Object.fromEntries(selected.map((r,i)=>[r.key,latest?.data?.rows[i]]))
  const changed=selected.some(({catalog:c,key})=>{
    const line=lines[key]
    return line?.fields&&(c.journal_kind!==line.kind||c.material!==line.material||
      Object.entries(line.fields).some(([k,v])=>workFields(c)[k]!==v))
  })
  const error=problem||latest?.error||(changed?'Параметры работы изменились. Проверьте введённые данные и выберите работу в каталоге заново.':'')||(latest?.data&&check(selected,order?.items||[],latest.data.together||{}))
  return {active:!!selected.length,lines,data:error?null:latest?.data,before:latest?.before,error,
    blocked:!!selected.length&&(!latest?.data||!!error),manual:rows.length>selected.length,
    refresh:()=>reload(v=>v+1)}
}

export function BasketTotal({quote,append=false,onRefresh}) {
  if (!quote.active) return null
  const {data,before}=quote
  const adjusted=data?.rows.reduce((sum,r)=>sum+r.adjustment,0)
  const unpriced=data?.unpriced
  return <section aria-label="Расчёт по каталогу" className="space-y-2 rounded-lg border bg-muted/30 p-4 text-sm" aria-live="polite">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <strong>{append?'Расчёт после добавления':'Расчёт по каталогу'}</strong>
      <Button type="button" size="sm" variant="outline" onClick={()=>{onRefresh?.();quote.refresh()}}><RefreshCw/>Обновить расчёт</Button>
    </div>
    {quote.error?<Problem>{quote.error}</Problem>:!data?<p>Сверяем цены…</p>:<>
      {before&&<p className="font-medium">Было {rub(before.total)} · стало {rub(data.total)} · разница {data.total>before.total?'+':''}{rub(data.total-before.total)}</p>}
      {append?<p>Изменение суммы заказа · {data.change>0?'+':''}{rub(data.change)}</p>:!!adjusted&&
        <p>До корректировки {rub(data.total-adjusted)} · {adjusted<0?'скидка':'надбавка'} {rub(Math.abs(adjusted))}</p>}
      <p className="text-base font-semibold">{unpriced?'Оценённые позиции':quote.manual?'По каталогу':append?'Новая сумма':'Итого'} · {rub(data.total)}</p>
      {(unpriced||quote.manual)&&<p className="text-muted-foreground">Итог по всем позициям появится после оценки.</p>}
    </>}
  </section>
}

export function portalRow(catalog) {
  return {key:crypto.randomUUID(),catalog,teeth:'',count:catalog.journal_kind==='bridge'?'':'1'}
}

export function PortalLine({row,index,quote,update,remove}) {
  const {catalog:c}=row
  const line=quote.lines[row.key]
  const kind=c.journal_kind
  const rules=workFields(c)
  const needed=neededFields(c)
  const {values:teeth=[],error}=readFdi(row.teeth,kind)
  const counted=byTeeth(kind)&&teeth.length>0
  const title=explicitQuantity(kind)?quantityLabel(c.unit):kind==='bridge'?'Звеньев в мосте':'Количество'
  return <section className="space-y-3" aria-label={'Работа '+(index+1)}>
    <div className="flex flex-wrap items-center justify-between gap-2">
      <div className="min-w-0 break-words"><p className="font-semibold">{c.name}</p>
        <p className="text-sm text-muted-foreground">{c.sku} · {line?(line.unpriced?'Нужна оценка':
          sources[line.source]+' · '+rub(line.base)+' / '+c.unit+(line.applied_bp?' · '+ruleText(line.applied_bp):'')):c.unit}</p></div>
      <div className="flex items-center gap-3">
        {line&&!line.unpriced&&<strong>{rub(line.amount)}</strong>}
        {remove&&<Button type="button" variant="outline" size="icon" aria-label={'Удалить позицию '+(index+1)} onClick={remove}><Trash2/></Button>}
      </div>
    </div>
    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      {kind!=='model'&&<FdiField name={'teeth'+index} value={row.teeth} error={error} change={text=>update({teeth:text})}/>}
      <Field label={title} name={'quantity'+index} type="number" value={counted?teeth.length:row.count}
        readOnly={counted} min={kind==='bridge'?2:1} max={kind==='single'?20:100} required onChange={event=>update({count:event.target.value})}/>
      {rules.material!=='hidden'&&<Field label="Материал" name={'material'+index} maxLength={80} defaultValue={c.material} readOnly={Boolean(c.material)}/>}
      {rules.shade!=='hidden'&&<Field label="Оттенок" name={'shade'+index} maxLength={40}/>}
      {rules.implant_system!=='hidden'&&<Field label="Система импланта" name={'implant_system'+index} maxLength={100}/>}
    </div>
    {explicitQuantity(kind)&&<>
      <Field label={contentLabel(kind)} name={'work_content'+index} maxLength={300}/>
      <p className="text-sm text-muted-foreground">{groupHint}</p>
    </>}
    {(byTeeth(kind)||explicitQuantity(kind))&&<details className="text-sm">
      <summary className="cursor-pointer font-medium text-primary">Зубная формула</summary>
      <div className="mt-2 space-y-2">
        <ToothGrid teeth={teeth} disabled={!!error} toggle={n=>update({teeth:(teeth.includes(n)?teeth.filter(t=>t!==n):[...teeth,n]).join(' ')})}/>
      </div>
    </details>}
    {!!needed.length&&<p className="text-sm text-muted-foreground">
      {kind==='bridge'?'Мост выдаётся целиком. Стоимость зависит от числа звеньев. ':kind==='single'?'Каждый зуб — отдельное изделие. ':''}
      Для приёмки укажите {needed.join(', ')}.
    </p>}
  </section>
}

export function portalFields(row,index,form,quote) {
  return {catalog_id:row.catalog.id,catalog_price:quote.lines[row.key].price,quantity:amount(row),
    teeth:numbers(row).join(' '),work_content:form['work_content'+index],shade:form['shade'+index],implant_system:form['implant_system'+index],material:form['material'+index]}
}

export function AppendWorks({order,csrf,owner,disabled,save,error,onRefresh}) {
  const [rows,setRows]=useState([])
  const quote=usePortalBasket(rows,true,order.clinic_id,order.doctor_id,order)
  return <>
    <CatalogPicker owner={owner} csrf={csrf} clinic={order.clinic_id} doctor={order.doctor_id}
      remaining={()=>20-order.items.length} disabled={disabled} addLabel="Указать параметры"
      onAdd={selected=>setRows(selected.map(portalRow))}/>
    <Dialog open={rows.length>0} onOpenChange={open=>{if (!open&&!disabled) setRows([])}}>
      <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader><DialogTitle>Добавить в заказ № {order.number}</DialogTitle>
          <DialogDescription>Проверьте состав работ и итог по заказу.</DialogDescription></DialogHeader>
        <form className="min-w-0 space-y-4" onSubmit={async event=>{
          event.preventDefault()
          if (quote.blocked) return
          const form=fields(event.currentTarget)
          const items=rows.map((r,i)=>portalFields(r,i,form,quote))
          if (await save('order-catalog',{items,basket_version:quote.data.version})) setRows([])
        }}>
          {rows.map((row,i)=><PortalLine key={row.key} row={row} index={i} quote={quote}
            update={patch=>setRows(values=>values.map(v=>v.key===row.key?{...v,...patch}:v))}
            remove={rows.length>1?()=>setRows(values=>values.filter(v=>v.key!==row.key)):null}/>)}
          <BasketTotal quote={quote} append onRefresh={onRefresh}/>
          <Problem>{error}</Problem>
          <DialogFooter><Button type="button" variant="outline" disabled={disabled} onClick={()=>setRows([])}>Отмена</Button>
            <Button type="submit" disabled={disabled||quote.blocked}>Добавить в заказ</Button></DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  </>
}
