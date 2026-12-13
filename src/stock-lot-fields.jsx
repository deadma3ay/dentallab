import { Plus, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Field, rub } from './ui'

export function WaybillFields({onDateChange}) {
  return <div className="form-grid">
    <Field label="Номер накладной" name="waybill_number" maxLength={80} required />
    <Field label="Дата накладной" name="waybill_date" type="date" required onChange={onDateChange} />
  </div>
}

export function StockLotFields({ suffix='',unit,unitCost }) {
  return <div className="form-grid">
    <Field label="Партия поставщика" name={'lot'+suffix} maxLength={80} />
    <Field label="Годен до" name={'expires_on'+suffix} type="date" />
    {unit&&<Field label={'Закупочная цена за '+unit+', ₽'} name={'unit_cost'+suffix} defaultValue={unitCost} inputMode="decimal"
      required={unitCost!==undefined} />}
  </div>
}

const qty=value=>(value/1000).toLocaleString('ru-RU',{maximumFractionDigits:3})
export const blankLot=price=>({quantity:'',lot:'',expires_on:'',unit_cost:price==null?'':(price/100).toFixed(2)})

export function receiptLine(parts,expected) {
  const split=parts.length>1
  const seen=new Set()
  let total=0,error='',value=0n
  for (const part of parts) {
    const match=/^(\d{1,7})(?:[.,](\d{1,3}))?$/.exec(part.quantity.trim())
    if (!match) {
      if (part.quantity) error='Укажите количество с точностью до трёх знаков.'
      total=null
    } else {
      const count=Number(match[1])*1000+Number((match[2]||'').padEnd(3,'0'))
      if (split&&count===0) error='Укажите положительное количество в каждой партии.'
      if (total!=null) total+=count
      const cost=/^(\d{1,8})(?:[.,](\d{1,2}))?$/.exec(part.unit_cost.trim())
      if (!cost) value=null
      else if (value!=null) value+=BigInt(count)*BigInt(cost[1]+(cost[2]||'').padEnd(2,'0'))
    }
    const key=part.lot.replace(/\s/g,'').toLowerCase()
    if (key&&seen.has(key)) error='Одна партия указана дважды. Объедините её количество в одной строке.'
    seen.add(key)
  }
  if (total>expected) error='Получено на '+qty(total-expected)+' больше, чем осталось по закупке.'
  const {lot,expires_on,unit_cost}=parts[0]
  const cents=value==null?null:Number((value+500n)/1000n)
  return {parts,expected,total,error,cents,quantity:split?String(total/1000):parts[0].quantity,
    details:split?{parts}:{lot,expires_on,unit_cost}}
}

export function ReceiptLots({line,onChange,unit,price,id}) {
  const {parts,total,expected,error,cents}=line
  const split=parts.length>1
  return <div className="space-y-3">
    <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,26rem),1fr))] gap-4">
    {parts.map((part,index)=>{
      const suffix=(id?'-'+id:'')+(index?'-'+index:'')
      const bind=key=>({name:(key==='quantity'&&id?'actual':key)+suffix,value:part[key],
        onChange:e=>onChange(parts.map((p,i)=>i===index?{...p,[key]:e.target.value}:p))})
      return <fieldset key={index} className="min-w-0 space-y-2 border-t pt-3">
        {split&&<div className="flex items-center justify-between">
          <span className="text-sm font-medium">Партия {index+1}</span>
          <Button type="button" size="icon-sm" variant="ghost" aria-label={'Убрать партию '+(index+1)}
            onClick={()=>onChange(parts.filter((_,i)=>i!==index))}><X /></Button>
        </div>}
        <div className="form-grid">
          <Field label={(split?'В партии, ':id?'Проверено по факту, ':'Получено, ')+unit} {...bind('quantity')} required inputMode="decimal" />
          <Field label="Партия поставщика" {...bind('lot')} required={split} maxLength={80} />
          <Field label="Годен до" {...bind('expires_on')} type="date" />
          <Field label={'Закупочная цена за '+unit+', ₽'} {...bind('unit_cost')} required={split||price!=null} inputMode="decimal" />
        </div>
      </fieldset>
    })}
    </div>
    <div className="flex flex-wrap items-center gap-3">
      {parts.length<100&&<Button type="button" size="sm" variant="outline" onClick={()=>onChange([...parts,blankLot(price)])}>
        <Plus />Ещё партия</Button>}
      <span className="text-sm text-muted-foreground" aria-live="polite">
        {error?<span className="text-destructive">{error}</span>:total!=null&&
          <>Принято {qty(total)} {unit} · {total===expected?'В полном объёме':'Осталось '+qty(expected-total)+' '+unit}
            {total>0&&Number.isSafeInteger(cents)&&' · Стоимость '+rub(cents)}</>}
      </span>
    </div>
  </div>
}
