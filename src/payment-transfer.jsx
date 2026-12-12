import { useState } from 'react'
import { ArrowRightLeft } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Choice, Empty, Field, Problem, Result, date, fields, rub } from './ui'

export function PaymentTransfer({ invoiceId,overpayment,csrf,refresh }) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild><Button><ArrowRightLeft />Перенести переплату</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>Перенос переплаты</DialogTitle>
        <DialogDescription>Доступно {rub(overpayment)}. Выберите другой счёт этой же клиники.</DialogDescription>
      </DialogHeader>
      {open&&<TransferForm invoiceId={invoiceId} overpayment={overpayment} csrf={csrf} onSave={()=>{
        setOpen(false)
        refresh()
      }} />}
    </DialogContent>
  </Dialog>
}

function TransferForm({ invoiceId,overpayment,csrf,onSave }) {
  const mutation=useMutation(csrf)
  const [term,setTerm]=useState('')
  const [targetId,setTargetId]=useState('')
  const result=useQuery('payment-transfer-targets',{id:invoiceId,q:term.trim()})
  return <form className="space-y-4" onSubmit={event=>{
    event.preventDefault()
    mutation.send('payment-transfer',{id:invoiceId,...fields(event.currentTarget)},onSave)
  }}>
    <Field label="Номер счёта для поиска" value={term} maxLength={20} onChange={event=>{
      setTerm(event.target.value)
      setTargetId('')
    }} />
    <Result state={result}>{rows=>{
      const target=rows.find(row=>row.id===targetId)
      return rows.length?<>
        <Choice label="Счёт к погашению" name="target_id" value={targetId} onValueChange={setTargetId} required
          options={rows.map(row=>[row.id,'№ '+row.number+' от '+date(row.issued_on??row.created_at)+' · '+rub(row.balance)])} />
        {target&&<Field key={target.id} label="Сумма переноса, ₽" name="amount" inputMode="decimal" required
          defaultValue={(Math.min(overpayment,Number(target.balance))/100).toFixed(2)} />}
      </>:<Empty title={term?'Счёт с остатком не найден':'У клиники нет других счетов к оплате'} />
    }}</Result>
    {targetId&&<Field label="Основание переноса" name="reason" maxLength={400} required />}
    <Problem>{mutation.error}</Problem>
    <DialogFooter>
      <DialogClose asChild><Button variant="outline">Отмена</Button></DialogClose>
      <Button type="submit" disabled={!targetId||result.loading||Boolean(result.error)||mutation.pending}>Перенести</Button>
    </DialogFooter>
  </form>
}
