import { useState } from 'react'
import { Boxes, Plus, ShoppingCart } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { Choice, Empty, Field, Heading, Problem, Result, date, fields } from './ui'
import { MaterialVendors, ProcurementOverview } from './procurement'

const qtyFormatter = new Intl.NumberFormat('ru-RU',{maximumFractionDigits:3})
export const quantity = value => qtyFormatter.format(Number(value)/1000)
const movementNames={receipt:'Приход',reserve:'Резерв',release:'Снятие резерва',consume:'Списание',purchase:'Приёмка закупки'}
const movementDestinations={receipt:'На склад',reserve:'В резерв заказа',release:'На склад',consume:'В производство',purchase:'На склад'}
const purchaseStates={draft:'Черновик',ordered:'Подтверждена',received:'Получена',canceled:'Отменена'}

export function Stock({ csrf }) {
  const result=useQuery('stock')
  const units=useQuery('stock-units')
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(false)
  return <>
    <Heading title="Склад" description="Материалы, доступный остаток и резерв">
      <Dialog open={open} onOpenChange={value=>{setOpen(value);mutation.setError('')}}>
        <DialogTrigger asChild><Button size="lg"><Plus />Добавить материал</Button></DialogTrigger>
        <DialogContent>
          <DialogHeader><DialogTitle>Новый материал</DialogTitle><DialogDescription>Укажите единицу учёта и пороги пополнения.</DialogDescription></DialogHeader>
          <Result state={units}>{options=><form className="space-y-4" onSubmit={event=>{
            event.preventDefault()
            mutation.send('material',fields(event.currentTarget),response=>{window.location.hash='/stock/'+response.id})
          }}>
            <Field label="Название материала" name="name" required maxLength={120} />
            <div className="form-grid">
              <Field label="SKU" name="sku" required maxLength={48} />
              <Choice label="Единица учёта" name="unit" placeholder="Выберите единицу" options={options} required />
            </div>
            <div className="form-grid">
              <Field label="Минимальный остаток" name="minimum" defaultValue="0" inputMode="decimal" required />
              <Field label="Целевой остаток" name="target" defaultValue="0" inputMode="decimal" required />
            </div>
            <Problem>{mutation.error}</Problem>
            <DialogFooter><DialogClose asChild><Button variant="outline">Отмена</Button></DialogClose>
              <Button type="submit" disabled={mutation.pending}>Сохранить</Button></DialogFooter>
          </form>}</Result>
        </DialogContent>
      </Dialog>
    </Heading>
    <section className="panel" aria-label="Остатки">
      <Result state={result}>{rows=>rows.length?<Table className="min-w-[590px]">
        <TableHeader><TableRow><TableHead>Материал</TableHead><TableHead>На складе</TableHead><TableHead>В резерве</TableHead><TableHead>Доступно</TableHead><TableHead>Минимум</TableHead></TableRow></TableHeader>
        <TableBody>{rows.map(row=><TableRow key={row.id}>
          <TableCell><a className="table-link" href={'#/stock/'+row.id}>{row.name}</a><div className="mt-1 text-xs text-muted-foreground">{row.sku}</div></TableCell>
          <TableCell>{quantity(row.stock)} {row.unit}</TableCell><TableCell>{quantity(row.reserved)} {row.unit}</TableCell>
          <TableCell>{quantity(row.stock-row.reserved)} {row.unit} {row.stock-row.reserved<row.minimum && <Badge variant="outline" className="ml-1 border-amber-200 bg-amber-50 text-amber-900">Дефицит</Badge>}</TableCell>
          <TableCell>{quantity(row.minimum)} {row.unit}</TableCell>
        </TableRow>)}</TableBody>
      </Table>:<Empty icon={Boxes} title="Склад пока пуст" message="Создайте материал и зарегистрируйте первый приход." />}</Result>
    </section>
  </>
}

export function Material({ id, csrf }) {
  const result=useQuery('material',{id})
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(false)
  return <Result state={result}>{row=><>
    <Heading title={row.name} description={'SKU ' + row.sku + ' · Единица учёта: ' + row.unit} back="#/stock">
      <Dialog open={open} onOpenChange={value=>{setOpen(value);mutation.setError('')}}>
        <DialogTrigger asChild><Button size="lg"><Plus />Зарегистрировать приход</Button></DialogTrigger>
        <DialogContent>
          <DialogHeader><DialogTitle>Приход материала</DialogTitle><DialogDescription>{row.name} · {row.unit}</DialogDescription></DialogHeader>
          <form className="space-y-4" onSubmit={event=>{
            event.preventDefault()
            mutation.send('stock-receipt',{material:id,...fields(event.currentTarget)},()=>{setOpen(false);result.refresh()})
          }}>
            <Field label={'Количество, '+row.unit} name="quantity" required inputMode="decimal" />
            <Field label="Основание прихода" name="note" maxLength={240} required />
            <Problem>{mutation.error}</Problem>
            <DialogFooter><Button type="submit" disabled={mutation.pending}>Сохранить приход</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </Heading>
    <Card className="mb-4 shadow-none"><CardContent className="grid gap-4 sm:grid-cols-3">
      {[['На складе',row.stock],['В резерве',row.reserved],['Доступно',row.stock-row.reserved]].map(([label,value])=>
        <div key={label}><p className="text-sm text-muted-foreground">{label}</p><p className="text-xl font-[650]">{quantity(value)} {row.unit}</p></div>)}
    </CardContent></Card>
    <section className="panel">
      <h2 className="px-5 py-3 font-[650]">Журнал движений</h2>
      {row.movements.length?<Table className="min-w-[760px]" aria-label="Журнал движений">
        <TableHeader><TableRow><TableHead>Операция</TableHead><TableHead>Количество</TableHead><TableHead>Куда</TableHead>
          <TableHead>Заказ</TableHead><TableHead>Основание</TableHead><TableHead>Дата</TableHead></TableRow></TableHeader>
        <TableBody>{row.movements.map(item=><TableRow key={item.id}><TableCell>{movementNames[item.kind]}</TableCell>
          <TableCell>{quantity(item.quantity)} {row.unit}</TableCell>
          <TableCell>{movementDestinations[item.kind]}{item.clinic&&['reserve','consume'].includes(item.kind)&&<div className="mt-1 text-xs text-muted-foreground">{item.clinic}</div>}</TableCell>
          <TableCell>{item.order_id?<><a className="table-link" href={'#/orders/'+item.order_id}>Заказ № {item.order_number}</a>
            <div className="mt-1 max-w-48 truncate text-xs text-muted-foreground" title={item.order_title}>{item.order_title}</div></>:'—'}</TableCell>
          <TableCell className="whitespace-normal">{item.note || '—'}</TableCell>
          <TableCell>{date(item.created_at,true)}</TableCell></TableRow>)}</TableBody>
      </Table>:<Empty icon={Boxes} title="Движений ещё нет" />}
    </section>
    <MaterialVendors material={row} csrf={csrf} refresh={result.refresh} />
  </>}</Result>
}

export function Reserve({ order, csrf, refresh }) {
  const stock=useQuery('stock')
  const mutation=useMutation(csrf)
  const [kind,setKind]=useState('stock-reserve')
  const active=['accepted','modeling','production','quality'].includes(order.status)
  return <div className="space-y-4 p-5">
    <h2 className="font-[650]">Резерв заказа</h2>
    {order.reserves.length ? <ul className="divide-y rounded-lg border">
      {order.reserves.map(row=><li className="flex justify-between gap-3 px-3 py-2 text-sm" key={row.id}><span>{row.name}</span><strong>{quantity(row.quantity)} {row.unit}</strong></li>)}
    </ul>:<p className="text-sm text-muted-foreground">Материалы пока не зарезервированы.</p>}
    {active&&<Result state={stock}>{rows=>rows.length?<form className="flex flex-wrap items-end gap-3" onSubmit={event=>{
      event.preventDefault()
      mutation.send(kind,{id:order.id,...fields(event.currentTarget)},()=>refresh())
    }}>
      <Choice label="Действие" options={[['stock-reserve','Зарезервировать'],['stock-release','Снять резерв']]} value={kind} onValueChange={setKind} />
      <Choice required label="Материал" name="material" options={rows.map(row=>[row.id,row.name+' · '+row.unit])} />
      <Field label="Количество" name="quantity" required inputMode="decimal" />
      <Button type="submit" disabled={mutation.pending}>Применить</Button>
    </form>:<Button asChild variant="outline"><a href="#/stock">Перейти на склад</a></Button>}</Result>}
    <Problem>{mutation.error}</Problem>
  </div>
}

export function Purchases({ csrf }) {
  const result=useQuery('purchases')
  const mutation=useMutation(csrf)
  const [selected,select]=useState(null)
  return <>
    <Heading title="Закупки" description="Пополнение по минимальному остатку и приёмка поставок" />
    <ProcurementOverview />
    <section className="panel" aria-label="Закупочные заявки">
      <h2 className="px-5 py-3 font-[650]">Черновики по материалам</h2>
      <Result state={result}>{rows=>rows.length?<Table className="min-w-[630px]">
        <TableHeader><TableRow><TableHead>Материал</TableHead><TableHead>Потребность</TableHead><TableHead>Получено</TableHead><TableHead>Поставщик</TableHead><TableHead>Статус</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
        <TableBody>{rows.map(row=><TableRow key={row.id}>
          <TableCell className="font-medium">{row.material}<div className="mt-1 text-xs text-muted-foreground">{row.sku}</div></TableCell>
          <TableCell>{quantity(row.quantity)} {row.unit}</TableCell><TableCell>{quantity(row.received)} {row.unit}</TableCell>
          <TableCell>{row.supplier || row.preferred_supplier || '—'}</TableCell><TableCell><Badge variant="outline">{purchaseStates[row.status]}</Badge></TableCell>
          <TableCell className="text-right">{row.status==='draft'&&(row.supplier_id?
            <Button size="sm" variant="outline" disabled={mutation.pending} onClick={()=>mutation.send('purchase-prepare',{supplier_id:row.supplier_id},outcome=>{window.location.hash='/purchases/'+outcome.id})}>Сформировать лист</Button>
            : <Button size="sm" variant="outline" asChild><a href={'#/stock/'+row.material_id}>Назначить поставщика</a></Button>)}
            {row.status==='ordered'&&<Button size="sm" variant="outline" onClick={()=>{mutation.setError('');select(row)}}>Принять поставку</Button>}</TableCell>
        </TableRow>)}</TableBody>
      </Table>:<Empty icon={ShoppingCart} title="Закупок пока нет" message="Черновик появится, когда доступный остаток опустится ниже минимума." />}</Result>
    </section>
    {selected===null&&<Problem>{mutation.error}</Problem>}
    <Dialog open={selected!==null} onOpenChange={open=>{if(!open)select(null)}}>
      {selected&&<DialogContent>
        <DialogHeader><DialogTitle>{selected.status==='draft'?'Подтвердить закупку':'Приёмка поставки'}</DialogTitle>
          <DialogDescription>{selected.material} · Осталось {quantity(selected.quantity-selected.received)} {selected.unit}</DialogDescription></DialogHeader>
        <form className="space-y-4" onSubmit={event=>{
          event.preventDefault()
          mutation.send(selected.status==='draft'?'purchase-order':'purchase-receive',{id:selected.id,...fields(event.currentTarget)},()=>{select(null);result.refresh()})
        }}>
          {selected.status==='draft'?<Field label="Поставщик" name="supplier" required maxLength={160} />
            :<Field label={'Получено, '+selected.unit} name="quantity" required inputMode="decimal" />}
          <Problem>{mutation.error}</Problem>
          <DialogFooter><Button type="submit" disabled={mutation.pending}>{selected.status==='draft'?'Подтвердить':'Зарегистрировать приход'}</Button></DialogFooter>
        </form>
      </DialogContent>}
    </Dialog>
  </>
}
