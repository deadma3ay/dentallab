import { useState } from 'react'
import { Pencil, ShoppingCart, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { api, useMutation } from './api'
import { supplyRoute } from './supply-search'
import { Actions, Choice, Field, Problem, fields, rub } from './ui'

const amountText=num=>num?String(num/1000).replace('.',','):''
const priceText=num=>num?String(num/100).replace('.',','):''
const decimal=value=>Number(value.replace(',','.'))
const supplierKey=line=>line.supplier_id||'new:'+line.new_supplier

function defaults(data,selected) {
  const pack=Number(selected?.pack_quantity)
  const amount=pack?Math.ceil(data.suggested/pack)*pack:data.suggested
  return {quantity:data.pending?'':amountText(amount),unit_price:priceText(selected?.unit_price)}
}

function readBasket(key) {
  try {
    const rows=JSON.parse(sessionStorage.getItem(key))
    if (Array.isArray(rows)&&rows.every(r=>r?.line?.material_id&&r.name&&r.supplier)) return rows
  } catch { /* Storage may be disabled. Keep the current basket in memory. */ }
  return []
}

export function useStockCart(workspace,csrf,params) {
  const key='dental:purchase:'+workspace
  const [lines,setLines]=useState(()=>readBasket(key))
  const [editor,setEditor]=useState(null)
  const [loading,setLoading]=useState(false)
  const [open,setOpen]=useState(false)
  const action=useMutation(csrf)
  const busy=loading||action.pending
  function save(next) {
    setLines(next)
    action.setError('')
    try {
      if (next.length) sessionStorage.setItem(key,JSON.stringify(next))
      else sessionStorage.removeItem(key)
    } catch { /* In-memory mode */ }
  }
  function put(row,line,supplier) {
    const next={name:row.name,unit:row.unit,sku:row.sku,supplier,line}
    save(lines.some(x=>x.line.material_id===row.id)
      ?lines.map(x=>x.line.material_id===row.id?next:x):[...lines,next])
    setOpen(true)
    setEditor(null)
  }
  async function add(row) {
    if (busy) return
    const saved=lines.find(x=>x.line.material_id===row.id)?.line
    if (!saved&&lines.length>=100) return action.setError('В корзине уже 100 позиций. Сначала создайте закупку.')
    action.setError('')
    setLoading(true)
    try {
      const data=await api('stock',{buy:row.id})
      const linked=data.suppliers.filter(s=>s.supplier_sku)
      const initial=data.suppliers.find(s=>s.preferred)??(linked.length===1?linked[0]:data.suppliers.length===1?data.suppliers[0]:null)
      const values=defaults(data,initial)
      if (!saved&&initial?.supplier_sku&&values.quantity) {
        put(row,{...values,material_id:row.id,version:data.version,supplier_id:initial.id,supplier_sku:initial.supplier_sku},initial.name)
      } else setEditor({row,data,saved,initial})
    } catch (error) { action.setError(error.message) }
    finally { setLoading(false) }
  }
  function submit() {
    action.send('purchase-prepare',{items:lines.map(x=>x.line)},result=>{
      save([])
      window.location.hash=supplyRoute('#/purchases/'+result.id,new URLSearchParams(),{stock:params.toString()})
    })
  }
  return {lines,editor,setEditor,open,setOpen,error:action.error,add,busy,put,save,submit}
}

export function StockPurchase({cart}) {
  const {lines,editor,setEditor,open,setOpen,busy,error}=cart
  const groups=new Map()
  for (const item of lines) {
    const key=supplierKey(item.line)
    if (!groups.has(key)) groups.set(key,[])
    groups.get(key).push(item)
  }
  return <>
    {editor&&<Dialog open onOpenChange={show=>{if (!show) setEditor(null)}}>
      <DialogContent className="max-h-[92dvh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{editor.saved?'Изменить позицию':'Добавить в закупку'}</DialogTitle>
          <DialogDescription className="break-words">{editor.row.name} · {editor.row.sku}</DialogDescription>
        </DialogHeader>
        <PurchaseForm {...editor} put={cart.put} lines={lines}/>
      </DialogContent>
    </Dialog>}
    {lines.length>0&&<div className="border-t bg-blue-50/60 px-4 py-3" role="region" aria-label="Корзина закупки">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <Button type="button" variant="outline" aria-expanded={open} onClick={()=>setOpen(!open)}>
          <ShoppingCart/>Корзина · {lines.length}
        </Button>
        <span className="mr-auto text-sm" role="status">Запросов счёта — {groups.size}</span>
        <Button disabled={busy} onClick={cart.submit}><ShoppingCart/>Создать закупку</Button>
      </div>
      {(open||error)&&<div className="mt-3 grid max-h-[45dvh] gap-3 overflow-y-auto">
        {Array.from(groups,([key,rows])=><section className="min-w-0 rounded-lg border bg-white px-3 py-2" key={key}>
          <h3 className="py-1 font-semibold [overflow-wrap:anywhere]">{rows[0].supplier}</h3>
          {rows.map(({name,sku,unit,line})=><div key={line.material_id} className="flex flex-wrap items-center gap-x-4 gap-y-1 border-t py-2 text-sm">
            <span className="min-w-0 flex-[1_1_12rem] [overflow-wrap:anywhere]">{name}</span>
            <span>{line.quantity} {unit}</span>
            <span className="text-muted-foreground">{line.unit_price?line.unit_price+' ₽ / '+unit:'Цена по счёту'}</span>
            <Actions disabled={busy} label={'В корзине · '+name} items={[
              {text:'Изменить',icon:Pencil,onSelect:()=>cart.add({id:line.material_id,name,sku,unit})},
              {text:'Убрать из корзины',icon:Trash2,danger:true,onSelect:()=>cart.save(lines.filter(x=>x.line.material_id!==line.material_id))},
            ]}/>
          </div>)}
        </section>)}
        <div className="flex flex-wrap items-center gap-3">
          <span className="text-sm text-muted-foreground">Письма можно отправить после создания закупки.</span>
        </div>
      </div>}
    </div>}
    <Problem>{error}</Problem>
  </>
}

function PurchaseForm({row,data,initial,saved,put,lines}) {
  const {suppliers,pending,version}=data
  const newParties=new Map(lines.filter(x=>x.line.new_supplier).map(x=>[supplierKey(x.line),x.line]))
  const [id,setId]=useState(saved?supplierKey(saved):initial?.id??(suppliers.length||newParties.size?'':'new'))
  const selected=suppliers.find(s=>s.id===id)
  const fresh=newParties.get(id)
  const pack=Number(selected?.pack_quantity)
  const [entered,setEntered]=useState(saved?.quantity)
  const [price,setPrice]=useState(saved?.unit_price)
  const values=defaults(data,selected)
  const amount=entered??values.quantity
  const cost=price??values.unit_price
  const count=Math.round(decimal(amount)*1000)
  const total=Math.round(count*Math.round(decimal(cost)*100)/1000)
  const badPack=!!pack&&count>0&&count%pack!==0
  const changed=saved&&saved.version!==version
  const [error,setError]=useState('')
  return <form className="space-y-4" onSubmit={event=>{
    event.preventDefault()
    const values=fields(event.currentTarget)
    if (!selected&&!fresh&&id!=='new') return setError('Выберите поставщика.')
    if (!/^\d{1,7}([.,]\d{1,3})?$/.test(amount)||count<=0) return setError('Укажите количество больше нуля с точностью до трёх знаков.')
    if (cost&&(!/^\d{1,8}([.,]\d{1,2})?$/.test(cost)||total<=0)) return setError('Проверьте цену или оставьте её пустой до получения счёта.')
    const supplier=selected?{supplier_id:id}:fresh?{new_supplier:fresh.new_supplier,email:fresh.email}:{new_supplier:values.new_supplier.trim(),email:values.email.trim()}
    put(row,{...values,...supplier,material_id:row.id,version},selected?.name||supplier.new_supplier)
  }}>
    {changed&&<p className="text-sm text-amber-900">Остатки или данные поставщика изменились. Проверьте количество, цену и артикул.</p>}
    {pending>0&&<p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">Уже заказано {amountText(pending)} {row.unit}. Укажите, сколько нужно дополнительно.</p>}
    <Choice label="Поставщик" value={id} onValueChange={value=>{setId(value);setPrice(null);setError('')}}
      options={[...suppliers.map(s=>[s.id,s.name+(s.preferred?' · основной':'')]),...Array.from(newParties,([key,line])=>[key,line.new_supplier]),['new','Добавить поставщика']]} required/>
    {id==='new'&&<div className="form-grid">
      <Field name="new_supplier" label="Название поставщика" required maxLength={100}/>
      <Field name="email" label="Электронная почта" type="email" maxLength={160}/>
    </div>}
    <div className="form-grid">
      <Field label={'Количество, '+row.unit} name="quantity" required inputMode="decimal" value={amount}
        onChange={event=>setEntered(event.target.value)} />
      <Field label={'Цена за '+row.unit+', ₽'} name="unit_price" placeholder="По счёту" inputMode="decimal" value={cost}
        onChange={event=>setPrice(event.target.value)} />
    </div>
    {pack>0&&<p className={badPack?'text-sm text-destructive':'text-sm text-muted-foreground'}>
      В упаковке {amountText(pack)} {row.unit}{badPack?' Укажите целое число упаковок.':''}
    </p>}
    <Field key={id} label="Артикул поставщика" name="supplier_sku" required maxLength={64}
      defaultValue={(saved&&id===supplierKey(saved)&&saved.supplier_sku)||selected?.supplier_sku||row.sku}/>
    {cost&&Number.isFinite(total)&&total>0&&<div className="flex items-center justify-between border-t pt-3 font-semibold">Итого<span>{rub(total)}</span></div>}
    <Problem>{error}</Problem>
    <DialogFooter>
      <DialogClose asChild><Button type="button" variant="outline">Отмена</Button></DialogClose>
      <Button type="submit" disabled={!id||badPack}><ShoppingCart/>{saved?'Сохранить':'Добавить в закупку'}</Button>
    </DialogFooter>
  </form>
}
