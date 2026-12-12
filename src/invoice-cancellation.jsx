import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { Field, Problem, Result, date, fields, rub } from './ui'

function CancellationAmounts({ data }) {
  return <div className="space-y-3 text-sm">
    <dl className="grid gap-3 rounded-lg bg-muted p-3 sm:grid-cols-3">
      {[['Начислено',data.total],['Учтено оплат',data.paid],['Остаток к оплате',Math.max(0,data.total-data.paid)]].map(([label,amount])=>
        <div key={label}><dt className="text-muted-foreground">{label}</dt><dd className="font-semibold">{rub(amount)}</dd></div>)}
    </dl>
    {data.free>0&&<p>Свободный остаток на балансе клиники · <strong>{rub(data.free)}</strong></p>}
    {data.orders?.length>0&&<div className="max-h-60 overflow-auto">
      <Table aria-label="Разбивка на дату отмены">
        <TableHeader><TableRow><TableHead>Наряд</TableHead><TableHead className="text-right">Учтено</TableHead>
          <TableHead className="text-right">К оплате</TableHead></TableRow></TableHeader>
        <TableBody>{data.orders.map(order=><TableRow key={order.id}>
          <TableCell>№ {order.number}</TableCell><TableCell className="text-right">{rub(order.paid)}</TableCell>
          <TableCell className="text-right">{rub(order.due)}</TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </div>}
  </div>
}

export function CancelledInvoice({ doc,owner }) {
  const info=doc.cancellation
  return <section className="panel mb-4 space-y-3 p-4 text-sm">
    <h2 className="font-semibold">Счёт отменён {date(doc.cancelled_at,true)}{info.author&&' · '+info.author}</h2>
    {info.reason&&<p className="break-words">{info.reason}</p>}
    <p>Показаны данные на момент отмены. Исходный PDF сохранён. Платить по этому счёту не нужно.</p>
    {info.orders&&<details><summary className="cursor-pointer font-medium">Суммы на дату отмены</summary>
      <div className="mt-3"><CancellationAmounts data={info} /></div>
    </details>}
    {owner&&<Button variant="outline" asChild><a href="#/documents/preparation">К подготовке документов</a></Button>}
  </section>
}

function ConfirmCancellation({ invoice,csrf,onSave }) {
  const preview=useQuery('invoice-cancellation-preview',{id:invoice.id})
  const action=useMutation(csrf)
  return <Result state={preview}>{data=><form className="min-w-0 space-y-4" onSubmit={event=>{
    event.preventDefault()
    action.send('invoice-cancel',{id:data.id,version:data.version,...fields(event.currentTarget)},onSave)
  }}>
    <CancellationAmounts data={data} />
    <Field label="Причина отмены" required name="reason" maxLength={400} />
    <Problem>{action.error}</Problem>
    <DialogFooter>
      {action.error&&<Button type="button" variant="outline" onClick={()=>{action.setError('');preview.refresh()}}>Обновить расчёт</Button>}
      <DialogClose asChild><Button type="button" variant="outline">Назад</Button></DialogClose>
      <Button type="submit" disabled={action.pending}>Подтвердить отмену</Button>
    </DialogFooter>
  </form>}</Result>
}

export function CancelInvoice({ invoice,csrf,refresh }) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild><Button variant="outline">Отменить счёт</Button></DialogTrigger>
    <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-xl">
      <DialogHeader>
        <DialogTitle>Отменить счёт № {invoice.number}</DialogTitle>
        <DialogDescription>Номер и история сохранятся. Наряды можно будет включить в новый счёт. Оплаты останутся у работ, переплата перейдёт на баланс клиники. Возврат денег оформляется отдельно.</DialogDescription>
      </DialogHeader>
      {open&&<ConfirmCancellation invoice={invoice} csrf={csrf} onSave={()=>{setOpen(false);refresh()}} />}
    </DialogContent>
  </Dialog>
}
