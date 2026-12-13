import { useEffect, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { useMutation, useQuery } from './api'
import { oneTimeCents } from './journal-amounts'
import { Field, Problem, Result, rub } from './ui'

const lineTitle=item=>[item.name,item.teeth].filter(Boolean).join(' · ')
const savedPrice=item=>({price:(item.unit_price/100).toFixed(2),free:!!item.no_charge})
const same=(a,b)=>a.free===b.free&&(a.free||oneTimeCents(a.price)===oneTimeCents(b.price))
const label=row=>row.free?'Без оплаты':rub(oneTimeCents(row.price))
const revision=order=>order.intake?.version||order.price_version

function ComparePrices({base,values,apply}) {
  const latest=useQuery('order',{id:base.id})
  const [choices,choose]=useState({})
  return <Result state={latest}>{current=>{
    if (!revision(current)) return <Problem>Цены уже зафиксированы или недоступны. Обновите заказ перед продолжением.</Problem>
    if (revision(current)===revision(base)) return <Problem>Версия цен прежняя. Обновите заказ и проверьте возможность корректировки.</Problem>
    const byId=new Map(current.items.map(item=>[item.id,item]))
    if (!!base.intake!==!!current.intake||base.items.length!==byId.size||base.items.some(item=>{
      const next=byId.get(item.id)
      return !next||['name','teeth','quantity','catalog_item_id'].some(key=>next[key]!==item[key])
    })) return <Problem>Состав заказа или правила приёмки изменились. Скопируйте нужные значения и загрузите обновлённый заказ.</Problem>
    const merged={}
    const rows=[]
    for (const item of base.items) {
      const id=item.id
      const previous=savedPrice(item), next=byId.get(id), saved=savedPrice(next), mine=values[id]
      const local=!same(previous,mine), remote=!same(previous,saved)
      const pick=same(saved,mine)||!local?'saved':!remote?'mine':choices[id]
      if (pick) merged[id]=pick==='mine'?mine:saved
      if (!local&&!remote&&item.price_adjustment===next.price_adjustment) continue
      rows.push(<div key={id} className="space-y-2 border-t pt-3">
        <p className="font-semibold [overflow-wrap:anywhere]">{lineTitle(item)} · {item.quantity} {item.unit}</p>
        <p className="text-muted-foreground">До изменения · {label(previous)}</p>
        <div className="grid gap-2 sm:grid-cols-2">
          {[['saved','Сохранено',saved],['mine','Моя цена',mine]].map(([key,title,value])=>
            local&&remote&&!same(saved,mine)?
              <Button key={key} type="button" className="h-auto min-h-11 flex-wrap whitespace-normal" aria-pressed={pick===key}
                variant={pick===key?'default':'outline'} onClick={()=>choose({...choices,[id]:key})}>{title} · {label(value)}</Button>:
              <span key={key} className={pick===key?'font-semibold':'text-muted-foreground'}>{title} · {label(value)}</span>)}
        </div>
        {item.price_adjustment!==next.price_adjustment&&<p>Корректировка по позиции · {rub(item.price_adjustment)} → {rub(next.price_adjustment)}</p>}
      </div>)
    }
    const last=current.price_history?.[0]
    return <section aria-label="Сравнение цен" className="space-y-3 rounded-lg border bg-card p-4 text-sm">
      <h3 className="font-semibold">Сравнение цен за единицу</h3>
      {last&&last.id!==base.price_history?.[0]?.id&&<p className="[overflow-wrap:anywhere]">Последняя правка · {last.author} · {last.reason}</p>}
      {rows}
      <p className="text-muted-foreground">{Object.keys(merged).length!==base.items.length?
        'Выберите цену для каждой спорной позиции. Независимые изменения сохранятся.':
        'Проверьте цены в форме перед сохранением. Перенос сам по себе не изменит заказ.'}</p>
      <Button type="button" variant="outline" className="h-auto min-h-11 whitespace-normal max-sm:w-full" disabled={Object.keys(merged).length!==base.items.length}
        onClick={()=>apply(current,merged)}>Перенести выбор в форму</Button>
    </section>
  }}</Result>
}

export function OrderPrices({order,csrf,onClose}) {
  const [base,setBase]=useState(order)
  const [values,setValues]=useState(()=>Object.fromEntries(order.items.map(item=>[item.id,savedPrice(item)])))
  const [reason,setReason]=useState('')
  const [conflict,setConflict]=useState(false)
  const update=useMutation(csrf)
  const form=useRef(null)
  useEffect(()=>{
    if (update.error) form.current?.scrollIntoView({block:'start'})
  },[update.error])
  function submit(event) {
    event.preventDefault()
    if (conflict||update.pending) return
    const lines=base.items.map(item=>values[item.id])
    if (lines.some(row=>!row.free&&oneTimeCents(row.price)===null)) {
      update.setError('Проверьте цены. Укажите сумму до 10 000 000 ₽ с точностью до копеек.')
      return
    }
    update.send('order-price-override',{
      id:base.id,prices:lines.map(row=>row.free?'0':row.price),reason,
      no_charge_items:base.items.filter(item=>values[item.id].free).map(item=>String(item.id)),
      intake_version:base.intake?.version,price_version:base.price_version,
    },()=>onClose(true),failure=>setConflict(failure.status===409))
  }
  function apply(current,merged) {
    setBase(current)
    setValues(merged)
    setConflict(false)
    update.setError('')
  }
  return <Dialog open onOpenChange={open=>{if (!open&&!update.pending) onClose(conflict||base!==order)}}>
    <DialogContent className="max-h-[90dvh] overflow-y-auto max-sm:p-4 sm:max-w-xl">
      <DialogHeader>
        <DialogTitle>Цены позиций</DialogTitle>
        <DialogDescription>Цены фиксируются при приёмке заказа.</DialogDescription>
      </DialogHeader>
      <form ref={form} className="min-w-0 space-y-4" onSubmit={submit}>
        <Problem>{conflict&&update.error.startsWith('Изменились цены')?'Изменились цены или условия заказа. Ваши правки пока не сохранены.':update.error}</Problem>
        {conflict&&<ComparePrices base={base} values={values} apply={apply}/>}
        <fieldset className="min-w-0 space-y-4" disabled={update.pending}>
          {base.items.map(item=>{
            const row=values[item.id]
            const change=data=>setValues(prev=>({...prev,[item.id]:{...prev[item.id],...data}}))
            return <div key={item.id} className="space-y-2">
              <Field label={lineTitle(item)+', ₽ за ед.'} name={String(item.id)} inputMode="decimal" required
                value={row.free?'0.00':row.price} readOnly={conflict||row.free} onChange={e=>change({price:e.target.value})} />
              <Label className="flex items-center gap-2 font-normal">
                <Checkbox disabled={conflict} checked={row.free} onCheckedChange={v=>change({free:v===true})} />
                Без оплаты по этой позиции
              </Label>
            </div>
          })}
          <Field label="Причина корректировки" name="reason" maxLength={300} required readOnly={conflict} value={reason} onChange={e=>setReason(e.target.value)}/>
          {Object.values(values).some(row=>row.free)&&<p className="text-sm text-muted-foreground">Для бесплатных работ укажите основание. Причина сохранится в истории цен владельца.</p>}
        </fieldset>
        <DialogFooter>
          {conflict?<Button type="button" variant="outline" className="h-auto min-h-11 whitespace-normal" onClick={()=>onClose(true)}>Загрузить сохранённые цены</Button>:
            <Button type="submit" disabled={update.pending}>Сохранить цены</Button>}
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}
