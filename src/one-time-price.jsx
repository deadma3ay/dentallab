import { useId, useState } from 'react'
import { Label } from '@/components/ui/label'
import { Checkbox } from '@/components/ui/checkbox'
import { Textarea } from '@/components/ui/textarea'
import { Pencil } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Choice, Field, Problem, rub } from './ui'
import { oneTimeCents, priceTargets } from './journal-amounts'
import { quantity } from './work-kinds'

export function OneTimePrice({work,rate,disabled,onChange,office=false}) {
  const reasonId=useId()
  const [edit,setEdit]=useState(null)
  const entries=work.one_time||[]
  const targets=priceTargets(work)
  const available=targets.filter(([key])=>!entries.some(e=>e.target===key))
  const qty=work.kind==='single'?1:quantity(work)
  const existing=entries.find(e=>e.target===edit?.target)
  const free=office&&edit?.no_charge===true
  const cents=free?0:oneTimeCents(edit?.price)
  const error=free||!edit?.price?'':cents===null?'Укажите сумму до 10 000 000 ₽ с точностью до копеек.':
    cents===0?'Чтобы оформить работу бесплатно, выберите «Без оплаты» и укажите основание.':''
  const allowed=rate.can_override&&!disabled
  const canSave=allowed&&edit?.target&&(free||cents>0)&&/\p{L}/u.test(edit.reason)
  const picker=work.kind==='single'&&!existing&&available.length>1
  const label=work.kind==='bridge'?'Цена за звено, ₽':'Цена за единицу, ₽'
  const without=target=>entries.filter(e=>e.target!==target)
  return <>
    {entries.map(entry=>{
      const match=targets.find(([key])=>key===entry.target)
      const valid=match&&entry.version===rate.version&&rate.can_override
      return <div key={entry.target} className="flex flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/40 p-3">
        <div className="min-w-0 [overflow-wrap:anywhere]">
          <p className="font-medium">{match?.[1]||'Изделие изменено'} · {entry.no_charge?'Без оплаты':'Разовая цена · '+rub(oneTimeCents(entry.price))}{!valid&&' · Нужно проверить цену'}</p>
          <p className="text-muted-foreground">{entry.reason}</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {allowed&&match&&<Button type="button" size="sm" variant="outline" onClick={()=>setEdit({...entry,price:entry.price.replace('.',',')})}>
            {valid?'Изменить':'Проверить цену'}
          </Button>}
          <Button type="button" size="sm" variant="ghost" disabled={disabled} onClick={()=>onChange(without(entry.target))}>Вернуть тариф</Button>
        </div>
      </div>
    })}
    {rate.can_override&&available.length>0&&<Button type="button" size="sm" variant="outline" disabled={disabled}
      onClick={()=>setEdit({target:available.length===1?available[0][0]:'',price:'',reason:''})}>
      <Pencil/>Изменить цену только здесь
    </Button>}
    <Dialog open={!!edit} onOpenChange={open=>{if (!open) setEdit(null)}}>
      {edit&&<DialogContent className="max-h-[90dvh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Разовая цена</DialogTitle>
          <DialogDescription>{rate.name} · только для этого наряда. Прайс и тариф врача сохранятся.</DialogDescription>
        </DialogHeader>
        <form className="min-w-0 space-y-4" onSubmit={event=>{
          event.preventDefault()
          event.stopPropagation()
          if (!canSave) return
          onChange([...without(edit.target),{target:edit.target,version:rate.version,price:(cents/100).toFixed(2),reason:edit.reason.trim(),...(free&&{no_charge:true})}])
          setEdit(null)
        }}>
          {picker&&<Choice label="Изделие" options={available}
            value={edit.target} placeholder="Выберите зуб" onValueChange={target=>setEdit({...edit,target})}/>}
          <div className="space-y-1 rounded-md bg-muted/50 p-3 text-sm [overflow-wrap:anywhere]">
            {!picker&&edit.target&&<p className="font-medium">{targets.find(([key])=>key===edit.target)?.[1]}
              {work.kind!=='single'&&work.teeth.length>0&&' · '+work.teeth.join(', ')}</p>}
            <p>Тариф · {qty} {rate.unit} × {rate.base_price?rub(rate.base_price):'нужна оценка'}</p>
            <p className="text-muted-foreground">Скидка и надбавка наряда на разовую цену не действуют.</p>
          </div>
          {office&&<Label className="flex items-center gap-2">
            <Checkbox checked={free} onCheckedChange={v=>setEdit({...edit,no_charge:v===true})}/>
            Без оплаты{work.kind==='bridge'?' за весь мост':work.kind==='single'?' за этот зуб':''}
          </Label>}
          {free?<p className="text-sm">Работа останется в наряде. Клиника за неё ничего не платит.</p>:
            <Field label={label} inputMode="decimal" autoComplete="off" maxLength={11} value={edit.price}
              onChange={event=>setEdit({...edit,price:event.target.value})} required/>}
          <Problem>{error}</Problem>
          <div className="field">
            <Label htmlFor={reasonId}>{free?'Почему без оплаты':'Причина изменения'}</Label>
            <Textarea id={reasonId} value={edit.reason} rows={2} maxLength={300} required className="max-h-32"
              onChange={event=>setEdit({...edit,reason:event.target.value})}/>
            <p className="text-xs text-muted-foreground">Причину увидит только владелец в истории цен.</p>
          </div>
          {cents>0&&<p aria-live="polite" className="text-sm">За изделие · <strong>{rub(cents*qty)}</strong></p>}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={()=>setEdit(null)}>Отмена</Button>
            <Button type="submit" disabled={!canSave}>{free?'Подтвердить без оплаты':'Применить цену'}</Button>
          </DialogFooter>
        </form>
      </DialogContent>}
    </Dialog>
  </>
}
