import { useState } from 'react'
import { Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, fields, rub } from './ui'
import { labDay } from './lab-time'
import { paymentCents, paymentMethods, ReceiptForm } from './receipt-allocation'

export function canPayOrder(row,onPay) {
  const bill=row.settlement
  return !!onPay&&bill?.balance>0&&(!bill.by_work||bill.journal_enabled)
}

export function OrderPaymentButton({row,onPay}) {
  if (!canPayOrder(row,onPay)) return null
  return <Button size="sm" className="max-lg:min-h-11" variant="outline" onClick={()=>onPay(row)}>Оплата</Button>
}

// Do not carry payment rights, handoff totals or the suggested amount across
// the click. The journal and the register use the same receipt and replay logic.
function WorkPaymentDialog({row,csrf,close,refresh,onRecorded}) {
  const card=useQuery('journal',{id:row.id})
  const [posting,setPosting]=useState(false)
  function dismiss() {
    if (posting) return
    close()
    refresh()
  }
  return <Dialog open onOpenChange={open=>{if(!open)dismiss()}}>
    <DialogContent className="order-receipt max-h-[92dvh] overflow-y-auto sm:max-w-2xl">
      <DialogHeader>
        <DialogTitle>Оплата наряда № {row.number}</DialogTitle>
        <DialogDescription className="break-words">{row.clinic}</DialogDescription>
      </DialogHeader>
      <Result state={card}>{order=>{
        if (order.balance==null||!order.handover_mode||order.warranty||order.status==='canceled'||order.balance<=0)
          return <><p role="status">{order.balance===0?'У наряда нет долга.':'Приём оплаты по этому наряду недоступен.'}</p>
            <DialogFooter><Button variant="outline" onClick={dismiss}>Вернуться</Button></DialogFooter></>
        const active=order.item_count-order.canceled_count
        const partial=order.handed_count>0&&order.handed_count<active
        const due=order.items.filter(item=>item.outstanding>0)
        const saved=(_,plan)=>{
          onRecorded({id:order.id,number:order.number,amount:plan.amount,invoice:row.settlement.invoice_id===order.invoice_id?order.invoice_id:null,
            settled:plan.amount-plan.free===order.balance})
          close()
          refresh()
        }
        return <>
          <div className="space-y-1 rounded-lg border bg-muted/40 p-3 text-sm">
            {partial&&<p>Сдано {order.handed_count} из {active} · Весь наряд {rub(order.total)}</p>}
            {due.length===1&&<p className="break-words">{[due[0].name,due[0].teeth].filter(Boolean).join(' · ')}</p>}
            <p>{partial&&order.accrual_basis==='handoff'?'Долг за сданные работы':'Долг по наряду'} <strong>{rub(order.balance)}</strong></p>
            {order.balance!==row.settlement.balance&&<p role="status">Остаток изменился. Проверьте сумму перед записью.</p>}
          </div>
          <ReceiptForm order={order} clinic={order.clinic_id} csrf={csrf} onSave={saved} onPosting={setPosting}
            dismiss={dismiss} refresh={card.refresh}/>
        </>
      }}</Result>
    </DialogContent>
  </Dialog>
}

export function OrderPaymentDialog(props) {
  return props.row.settlement.by_work?<WorkPaymentDialog {...props}/>:<InvoiceOrderPaymentDialog {...props}/>
}

// Keep the opened bill stable while the register refreshes in the background.
// The server rechecks the amount and revision before recording the payment.
function InvoiceOrderPaymentDialog({row,csrf,close,refresh,onRecorded}) {
  const bill=row.settlement
  const mutation=useMutation(csrf)
  const [amount,setAmount]=useState((bill.balance/100).toFixed(2).replace('.',','))
  const [method,setMethod]=useState('bank')
  const [stale,setStale]=useState(false)
  const paid=paymentCents(amount)
  const today=labDay(new Date())
  const valid=paid>0&&paid<=bill.balance
  const dismiss=()=>{
    if (mutation.pending) return
    close()
    if (stale) refresh()
  }
  const submit=event=>{
    event.preventDefault()
    if (!valid||stale) return
    mutation.send('office-order-payment',{...fields(event.currentTarget),method,id:row.id,
      invoice_id:bill.invoice_id,version:bill.version,confirmed:true},()=>{
      onRecorded({id:row.id,number:row.number,amount:paid,invoice:bill.invoice_id})
      close()
      refresh()
    },error=>{if(error.status===409)setStale(true)})
  }
  return <Dialog open onOpenChange={open=>{if(!open)dismiss()}}>
    <DialogContent className="max-h-[92dvh] overflow-y-auto">
      <DialogHeader>
        <DialogTitle>Оплата наряда № {row.number}</DialogTitle>
        <DialogDescription className="break-words">{row.clinic} · {bill.grouped?'Сводный счёт':'Счёт'} № {bill.invoice_number}</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={submit}>
        <div className="rounded-lg border bg-muted/40 p-3 text-sm">
          <div className="flex flex-wrap justify-between gap-1"><span>Долг по наряду</span><strong>{rub(bill.balance)}</strong></div>
          {bill.grouped&&<p className="mt-1 text-muted-foreground">По всему счёту осталось {rub(bill.invoice_due)}. Деньги зачтутся только за наряд № {row.number}.</p>}
        </div>
        <PaymentFields amount={amount} onAmount={setAmount} method={method} setMethod={setMethod} today={today}/>
        {!valid?<Problem>{paid>bill.balance?'Сумма больше долга по наряду. Для оплаты нескольких нарядов откройте счёт.':'Укажите сумму больше нуля с точностью до копейки.'}</Problem>:
          <p className="text-sm" role="status">После оплаты {paid===bill.balance?'долг по наряду будет погашен':'останется '+rub(bill.balance-paid)}.</p>}
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={mutation.pending} onClick={dismiss}>{stale?'Обновить список':'Отмена'}</Button>
          <Button type="submit" disabled={!valid||stale||mutation.pending}>Подтвердить оплату</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}

function PaymentFields({amount,onAmount,method,setMethod,today,fixed=false}) {
  return <>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Сумма оплаты, ₽" name="amount" required inputMode="decimal" value={amount} readOnly={fixed}
            onFocus={e=>e.target.select()} onChange={e=>onAmount(e.target.value)}/>
          <Field label="Дата оплаты" type="date" name="received_on" defaultValue={today} max={today} required/>
          <Choice label="Способ оплаты" value={method} options={Object.entries(paymentMethods)} onValueChange={setMethod}/>
          <Field label="Номер или основание" name="reference" maxLength={100} required/>
        </div>
        <details className="text-sm">
          <summary className="cursor-pointer font-medium text-primary">Добавить комментарий</summary>
          <Field className="mt-2" label="Комментарий для лаборатории" name="note" maxLength={400}/>
        </details>
  </>
}

export function InvoicePayment({ id, balance, revision, csrf, refresh, statusChange, onClose }) {
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(Boolean(statusChange))
  const [amount,setAmount]=useState('')
  const [method,setMethod]=useState(statusChange?'cash':'bank')
  const [bill,setBill]=useState({balance,revision})
  const [previous,setPrevious]=useState(null)
  const [confirmed,setConfirmed]=useState(false)
  const [retry,setRetry]=useState(null)
  const full=statusChange==='paid'
  const partial=statusChange==='partial'
  const displayed=full&&bill.balance>0?(bill.balance/100).toFixed(2).replace('.',','):amount
  const paid=paymentCents(displayed)
  const excess=remaining=>Math.max(0,paid-Math.max(0,remaining))
  const overpayment=excess(bill.balance)
  const valid=!!paid&&(!overpayment||confirmed)&&(!partial||paid<bill.balance)
  function changeOpen(next) {
    if (mutation.pending) return
    setOpen(next)
    if (next) {
      mutation.setError('')
      setBill({balance,revision})
      setAmount(balance>0?(balance/100).toFixed(2).replace('.',','):'')
      setMethod('bank')
      setPrevious(null)
      setConfirmed(false)
      setRetry(null)
    } else {
      onClose?.()
      if (previous||retry) refresh()
    }
  }
  function submit(event) {
    event.preventDefault()
    if (!valid||mutation.pending) return
    const body=retry??{id,...fields(event.currentTarget),method,expected_balance:bill.balance,
      invoice_revision:bill.revision,confirmed_excess:overpayment,overpayment_confirmed:confirmed}
    mutation.send('payment',body,()=>{
      setOpen(false)
      onClose?.()
      refresh()
    },failure=>{
      if (!failure.status||failure.status>=500) {
        setRetry(body)
        mutation.setError('Нет ответа о записи. Повторите тот же запрос или проверьте платёж в сверке.')
        return
      }
      setRetry(null)
      if (failure.invoiceState) {
        setPrevious({...bill,excess:overpayment})
        setBill(failure.invoiceState)
        setConfirmed(false)
        mutation.setError('')
      }
    })
  }
  return <Dialog open={open} onOpenChange={changeOpen}>
    {!statusChange&&<DialogTrigger asChild><Button><Plus />Учесть оплату</Button></DialogTrigger>}
    <DialogContent className="max-h-[92dvh] overflow-y-auto">
      <DialogHeader><DialogTitle>{full?'Полная оплата счёта':partial?'Частичная оплата счёта':'Оплата счёта'}</DialogTitle>
        <DialogDescription>{bill.balance<0?'Текущая переплата':'Остаток к оплате'} {rub(Math.abs(bill.balance))}.</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={submit}>
        <fieldset className="min-w-0 space-y-4" disabled={mutation.pending||!!retry}>
          <PaymentFields amount={displayed} fixed={full} method={method} setMethod={setMethod} today={labDay(new Date())}
            onAmount={value=>{setAmount(value);setConfirmed(false);mutation.setError('')}}/>
          {previous&&<div role="alert" className="space-y-1 rounded-lg border p-3 text-sm">
            <p className="font-semibold">Счёт изменился. Платёж не записан.</p>
            <p>Было к оплате {rub(Math.max(0,previous.balance))}, переплата {rub(previous.excess)}.</p>
            <p>Сейчас к оплате {rub(Math.max(0,bill.balance))}, переплата {rub(overpayment)}.</p>
            {previous.revision!==bill.revision&&<p>Редакция счёта изменилась с № {previous.revision} на № {bill.revision}.</p>}
          </div>}
          {!!amount&&!paid&&<Problem>Укажите положительную сумму с точностью до копейки.</Problem>}
          {partial&&!!paid&&paid>=bill.balance&&<Problem>Для частичной оплаты введите сумму меньше остатка.</Problem>}
          {!partial&&overpayment>0&&<label className="flex items-center gap-2 text-sm">
            <Checkbox required checked={confirmed} onCheckedChange={value=>setConfirmed(value===true)} />
            Учесть {rub(overpayment)} как переплату
          </label>}
        </fieldset>
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>changeOpen(false)}>Отмена</Button>
          <Button type="submit" disabled={mutation.pending||!valid}>{retry?'Повторить запрос':'Подтвердить оплату'}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}

export function RecordedPayment({payment,clear}) {
  if (!payment) return null
  return <div role="status" className="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-xl border bg-card px-4 py-2 text-sm">
    <span>Оплата учтена · Наряд № {payment.number} · <strong>{rub(payment.amount)}</strong></span>
    {payment.invoice&&<a className="table-link" href={'#/documents/'+payment.invoice+'?from='+encodeURIComponent(location.hash)}>Открыть счёт</a>}
    <Button size="sm" className="ml-auto" variant="ghost" onClick={clear}>Скрыть</Button>
  </div>
}

export function PaymentRefund({ id, financeVersion, limit, balance, csrf, refresh, onClose }) {
  const mutation=useMutation(csrf)
  const [open,setOpen]=useState(Boolean(onClose))
  const [amount,setAmount]=useState('')
  const afterRefund=balance+Math.round(Number(amount.trim().replace(',','.'))*100)
  return <Dialog open={open} onOpenChange={next=>{
    if (mutation.pending) return
    setOpen(next)
    if (!next) onClose?.()
    if (next) {
      mutation.setError('')
      setAmount('')
    }
  }}>
    {!onClose&&<DialogTrigger asChild><Button variant="outline">Учесть возврат</Button></DialogTrigger>}
    <DialogContent>
      <DialogHeader><DialogTitle>Возврат оплаты по счёту</DialogTitle>
        <DialogDescription>Укажите уже проведённый возврат. Доступно {rub(limit)}.</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send('payment-refund',{id,finance_version:financeVersion,...fields(event.currentTarget)},()=>{
          setOpen(false)
          onClose?.()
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
        <DialogFooter>{onClose&&<Button type="button" variant="outline" disabled={mutation.pending} onClick={onClose}>Отмена</Button>}<Button type="submit" disabled={mutation.pending}>Учесть возврат</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}
