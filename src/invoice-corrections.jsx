import { useState } from 'react'
import { Download, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Choice, Field, Problem, date, fields, rub } from './ui'

export function InvoiceCorrections({ invoice, canIssue, csrf, refresh }) {
  const rows=invoice.corrections
  if (!rows || !canIssue&&!rows.length) return null
  return <Card className="no-print mt-4 shadow-none">
    <CardHeader className="flex flex-wrap items-center justify-between gap-2">
      <CardTitle>Корректировки начислений</CardTitle>
      {canIssue&&<IssueCorrection invoice={invoice} csrf={csrf} onSave={refresh} />}
    </CardHeader>
    <CardContent>
      {rows.length?<ul className="divide-y">
        {rows.map(row=><li className="flex flex-wrap items-center justify-between gap-2 py-3" key={row.id}>
          <div className="min-w-0">
            <p className="font-medium">Корректировка № {row.number} · Заказ № {row.order_number}</p>
            <p className="whitespace-pre-line break-words text-sm text-muted-foreground">{row.reason}</p>
            <p className="text-sm text-muted-foreground">{date(row.created_at)}</p>
          </div>
          <div className="flex items-center gap-3">
            <strong>{row.delta>0?'+':''}{rub(row.delta)}</strong>
            <Button size="sm" variant="outline" asChild><a href={'/api.php?action=correction-pdf&id='+row.id}
              aria-label={'Скачать корректировку № '+row.number}><Download />PDF</a></Button>
          </div>
        </li>)}
      </ul>:<p className="text-sm text-muted-foreground">Корректировок пока нет.</p>}
    </CardContent>
  </Card>
}

function IssueCorrection({ invoice,csrf,onSave }) {
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(false)
  const [draft,setDraft]=useState({order:'',direction:'',amount:''})
  const selected=invoice.snapshot.orders?.find(order=>order.id===draft.order)
  const amount=/^[0-9]{1,8}(?:[.,][0-9]{1,2})?$/.test(draft.amount.trim())?Math.round(Number(draft.amount.replace(',','.'))*100):0
  const change=draft.direction==='increase'?amount:-amount
  const orderTotal=selected?Number(selected.total)+invoice.corrections.filter(row=>row.order_id===selected.id)
    .reduce((sum,row)=>sum+Number(row.delta),0):0
  function update(patch) { setDraft(value=>({...value,...patch})) }
  return <Dialog open={open} onOpenChange={value=>{
    setOpen(value)
    if (!value) {
      setDraft({order:'',direction:'',amount:''})
      mutation.setError('')
    }
  }}>
    <DialogTrigger asChild><Button variant="outline"><Plus />Оформить корректировку</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>Корректировка начисления</DialogTitle>
        <DialogDescription>Изменение будет учтено отдельной записью. Исходный счёт и оплаты сохранятся.</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send('invoice-correction',{id:invoice.id,finance_version:invoice.finance_access?.version,
          correction_count:invoice.corrections.length,...fields(event.currentTarget)},()=>{setOpen(false);onSave()})
      }}>
        <Choice label="Заказ" name="order_id" required value={draft.order} onValueChange={order=>update({order})}
          options={invoice.snapshot.orders.map(order=>[order.id,'№ '+order.number+' · '+order.title])} />
        <Choice label="Направление" name="direction" required value={draft.direction} onValueChange={direction=>update({direction})}
          options={[[ 'increase','Увеличить начисление' ],[ 'decrease','Уменьшить начисление' ]]} />
        <Field label="Сумма изменения, ₽" name="amount" inputMode="decimal" required value={draft.amount}
          onChange={event=>update({amount:event.target.value})} />
        {selected&&draft.direction&&amount>0&&<div className="rounded-lg border p-3 text-sm">
          <p>По заказу после корректировки <strong>{rub(orderTotal+change)}</strong></p>
          <p>По счёту после корректировки <strong>{rub(Number(invoice.effective_total)+change)}</strong></p>
        </div>}
        <Field label="Основание" name="reason" maxLength={500} required />
        <Problem>{mutation.error}</Problem>
        {draft.direction==='decrease'&&invoice.order_allocations?.length>0&&
          <p className="text-sm text-muted-foreground">Есть оплаты отдельных работ. Если новая сумма ниже зачтённой,
            сначала отмените нужный зачёт в <a className="table-link" href={'#/finance/advances?clinic='+invoice.clinic_id}>поступлениях клиники</a>.</p>}
        <DialogFooter><DialogClose asChild><Button variant="outline">Отмена</Button></DialogClose>
          <Button type="submit" disabled={mutation.pending}>Выпустить корректировку</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}
