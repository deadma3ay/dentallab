import { useState } from 'react'
import { Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Field, Problem, fields, rub } from './ui'

export function InvoicePayment({ id, balance, csrf, refresh }) {
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(false)
  const [amount,setAmount]=useState('')
  const [confirmed,setConfirmed]=useState(false)
  const overpayment=Math.round(Number(amount.trim().replace(',','.'))*100)-Math.max(0,balance)
  return <Dialog open={open} onOpenChange={next=>{
    setOpen(next)
    if (next) {
      mutation.setError('')
      setAmount(balance>0?(balance/100).toFixed(2):'')
      setConfirmed(false)
    }
  }}>
    <DialogTrigger asChild><Button><Plus />Учесть оплату</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader><DialogTitle>Оплата счёта</DialogTitle>
        <DialogDescription>{balance<0?'Текущая переплата':'Остаток к оплате'} {rub(Math.abs(balance))}.</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send('payment',{id,...fields(event.currentTarget),overpayment_confirmed:confirmed},()=>{
          setOpen(false)
          refresh()
        })
      }}>
        <Field label="Сумма, ₽" name="amount" required inputMode="decimal" value={amount} onChange={event=>{
          setAmount(event.target.value)
          setConfirmed(false)
        }} />
        <Field label="Номер платежа" name="reference" maxLength={100} required />
        {overpayment>0&&<label className="flex items-center gap-2 text-sm">
          <Checkbox required checked={confirmed} onCheckedChange={value=>setConfirmed(value===true)} />
          Учесть {rub(overpayment)} как переплату
        </label>}
        <Problem>{mutation.error}</Problem>
        <DialogFooter><Button type="submit" disabled={mutation.pending||(overpayment>0&&!confirmed)}>Сохранить</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}

export function PaymentRefund({ id, financeVersion, limit, balance, csrf, refresh }) {
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(false)
  const [amount,setAmount]=useState('')
  const afterRefund=balance+Math.round(Number(amount.trim().replace(',','.'))*100)
  return <Dialog open={open} onOpenChange={next=>{
    setOpen(next)
    if (next) {
      mutation.setError('')
      setAmount('')
    }
  }}>
    <DialogTrigger asChild><Button variant="outline">Учесть возврат</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader><DialogTitle>Возврат оплаты по счёту</DialogTitle>
        <DialogDescription>Укажите уже проведённый возврат. Доступно {rub(limit)}.</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send('payment-refund',{id,finance_version:financeVersion,...fields(event.currentTarget)},()=>{
          setOpen(false)
          refresh()
        })
      }}>
        <Field label="Сумма, ₽" name="amount" required inputMode="decimal" value={amount} onChange={event=>setAmount(event.target.value)} />
        <Field label="Номер платежа возврата" name="reference" maxLength={100} required />
        <Field label="Основание возврата" name="reason" maxLength={400} required />
        {amount.trim()&&Number.isFinite(afterRefund)&&<p className="text-sm text-muted-foreground">
          {afterRefund<0?'Переплата после возврата':'Остаток к оплате после возврата'} {rub(Math.abs(afterRefund))}
        </p>}
        <Problem>{mutation.error}</Problem>
        <DialogFooter><Button type="submit" disabled={mutation.pending}>Учесть возврат</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}
