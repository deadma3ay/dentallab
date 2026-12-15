import { useState } from 'react'
import { ShoppingCart } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, fields, rub } from './ui'

const amountText=num=>num?String(num/1000).replace('.',','):''

export function StockPurchase({row,csrf,close}) {
  const options=useQuery('stock',{buy:row.id})
  const action=useMutation(csrf)
  return <Dialog open onOpenChange={open=>{if (!open&&!action.pending) close()}}>
    <DialogContent className="max-h-[92dvh] overflow-y-auto" showCloseButton={!action.pending}>
      <DialogHeader>
        <DialogTitle>Создать закупку</DialogTitle>
        <DialogDescription className="break-words">{row.name} · {row.sku}</DialogDescription>
      </DialogHeader>
      <Result state={options}>{data=><PurchaseForm row={row} data={data} action={action}/>}</Result>
    </DialogContent>
  </Dialog>
}

function PurchaseForm({row,data,action}) {
  const {suppliers,pending,suggested,version}=data
  const linked=suppliers.filter(s=>s.supplier_sku)
  const initial=suppliers.find(s=>s.preferred)??(linked.length===1?linked[0]:suppliers.length===1?suppliers[0]:null)
  const [id,setId]=useState(initial?.id??(suppliers.length?'':'new'))
  const selected=suppliers.find(s=>s.id===id)
  const pack=Number(selected?.pack_quantity)
  const [entered,setEntered]=useState(null)
  const amount=entered??(pending>0?'':amountText(pack?Math.ceil(suggested/pack)*pack:suggested))
  const [price,setPrice]=useState(null)
  const cost=price??(selected?.unit_price!=null?String(selected.unit_price/100).replace('.',','):'')
  const count=Math.round(Number(amount.replace(',','.'))*1000)
  const total=Math.round(count*Math.round(Number(cost.replace(',','.'))*100)/1000)
  const badPack=!!pack&&count>0&&count%pack!==0
  return <form className="space-y-4" onSubmit={event=>{
    event.preventDefault()
    if (badPack||!id) return
    const values=fields(event.currentTarget)
    action.send('purchase-prepare',{...values,...(id==='new'?{}:{supplier_id:id}),material_id:row.id,version},
      result=>{window.location.hash='/purchases/'+result.id})
  }}>
    <fieldset className="grid min-w-0 gap-4" disabled={action.pending}>
      {pending>0&&<p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">Уже заказано {amountText(pending)} {row.unit}. Укажите, сколько нужно дополнительно.</p>}
      <Choice label="Поставщик" value={id} onValueChange={value=>{setId(value);setPrice(null);action.setError('')}}
        options={[...suppliers.map(s=>[s.id,s.name+(s.preferred?' · основной':'')]),['new','Добавить поставщика']]} required/>
      {id==='new'&&<div className="form-grid">
        <Field name="new_supplier" label="Название поставщика" required maxLength={100}/>
        <Field name="email" label="Электронная почта" type="email" maxLength={160}/>
      </div>}
      <div className="form-grid">
        <Field label={'Количество, '+row.unit} name="quantity" required inputMode="decimal" value={amount}
          onChange={event=>setEntered(event.target.value)} />
        <Field label={'Цена за '+row.unit+', ₽'} name="unit_price" required inputMode="decimal" value={cost}
          onChange={event=>setPrice(event.target.value)} />
      </div>
      {pack>0&&<p className={badPack?'text-sm text-destructive':'text-sm text-muted-foreground'}>
        В упаковке {amountText(pack)} {row.unit}{badPack?' Укажите целое число упаковок в единицах материала.':''}
      </p>}
      <Field key={id} label="Артикул поставщика" name="supplier_sku" required maxLength={64} defaultValue={selected?.supplier_sku||row.sku}/>
    </fieldset>
    <div className="flex items-center justify-between border-t pt-3 font-semibold">Итого<span>{Number.isFinite(total)&&total>0?rub(total):'—'}</span></div>
    <p className="text-sm text-muted-foreground">В лист войдёт только этот материал. Отправить его поставщику можно после проверки.</p>
    <Problem>{action.error}</Problem>
    <DialogFooter>
      <DialogClose asChild><Button type="button" variant="outline" disabled={action.pending}>Отмена</Button></DialogClose>
      <Button type="submit" disabled={!id||badPack||action.pending}><ShoppingCart/>Создать закупку</Button>
    </DialogFooter>
  </form>
}
