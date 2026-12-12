import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, SearchBox, date, fields, rub } from './ui'

export const paymentMethods={bank:'Банковский перевод',cash:'Наличные',card:'Карта',other:'Другой способ'}
const today=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Yekaterinburg'}).format(new Date())
const amountText=cents=>(Number(cents)/100).toFixed(2)
const workTitle=r=>[r.number&&'№ '+r.number,r.clinic_reference,r.name,r.teeth,
  Number(r.adjustment)!==0&&'с учётом корректировки наряда'].filter(Boolean).join(' · ')

export function ReceiptDialog({ clinic,credit,csrf,onSave }) {
  return <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
    <DialogHeader>
      <DialogTitle>{credit?'Распределить остаток':'Поступление от клиники'}</DialogTitle>
      <DialogDescription>{credit?credit.reference+' · доступно '+rub(credit.available):
        'Укажите назначение или оставьте сумму на балансе клиники. Перед записью проверьте разбивку.'}</DialogDescription>
    </DialogHeader>
    <ReceiptForm clinic={clinic} credit={credit} csrf={csrf} onSave={onSave} />
  </DialogContent>
}

function WorkPicker({ clinic,order,lines,choose }) {
  const [term,setTerm]=useState('')
  const [page,setPage]=useState(1)
  const result=useQuery('receipt-targets',{clinic,...(order?{order:order.id}:{}),
    ...(order?.receipt_revision?{receipt_revision:order.receipt_revision}:{}),q:term,page})
  return <div className="space-y-2">
    {!order&&<SearchBox label="Найти наряд" placeholder="Номер, бланк или работа" value={term} onChange={v=>{setTerm(v);setPage(1)}} />}
    <Result state={result}>{data=><>
      <div className="max-h-52 divide-y overflow-y-auto rounded-lg border px-3 text-sm">
        {data.rows.map(r=><Label key={r.item_id} className="flex items-start gap-3 py-3 leading-normal">
          <Checkbox className="mt-1" checked={Boolean(lines[r.item_id])} onCheckedChange={v=>choose(r,v===true)} />
          <span className="min-w-0 flex-1 break-words">{workTitle(r)}
            <span className="block text-xs text-muted-foreground">{r.opening?'Начальный долг на ':
              (r.invoice_number?'Счёт № '+r.invoice_number:'Без счёта')+' · '+(r.due_on===r.charged_on?(r.charge_kind==='readiness'?'ОТК ':'сдача '):'срок оплаты ')}{date(r.due_on)}</span>
          </span>
          <span className="whitespace-nowrap">{rub(r.outstanding)}</span>
        </Label>)}
        {!data.rows.length&&<p className="py-3 text-muted-foreground">Нет подходящих работ с остатком к оплате.</p>}
      </div>
      {(page>1||data.count>25)&&<div className="flex items-center justify-between gap-2 text-sm">
        <Button type="button" size="sm" variant="outline" disabled={page===1} onClick={()=>setPage(page-1)}>Назад</Button>
        <span>Работ {data.count}</span>
        <Button type="button" size="sm" variant="outline" disabled={page*25>=data.count} onClick={()=>setPage(page+1)}>Далее</Button>
      </div>}
    </>}</Result>
  </div>
}

export function ReceiptForm({ clinic,credit,order,charge,csrf,onSave }) {
  const mutation=useMutation(csrf)
  const [preview,setPreview]=useState(null)
  const [lines,setLines]=useState({})
  const [auto,setAuto]=useState(Boolean(order))
  const [showPicker,setShowPicker]=useState(!order&&!charge)
  const [amount,setAmount]=useState(charge?amountText(charge.outstanding):order?amountText(order.balance):'')
  const changeLine=(row,value)=>{
    const next={...lines}
    if (value===null) delete next[row.item_id]
    else next[row.item_id]={row,value}
    setLines(next)
  }
  const choose=(row,on)=>{
    if (order&&on&&!Object.keys(lines).length) {
      setAuto(false)
      if (amount===amountText(order.balance)) setAmount(amountText(row.outstanding))
    }
    const limit=Number(amount.replace(',','.'))
    changeLine(row,on?(order&&limit>0?Math.min(limit,row.outstanding/100).toFixed(2):amountText(row.outstanding)):null)
  }
  const review=event=>{
    event.preventDefault()
    const body={clinic,...(credit?{advance:credit.id}:fields(event.currentTarget)),auto,
      ...(order?.receipt_revision?{receipt_revision:order.receipt_revision}:{}),
      ...(order?{order:order.id}:{}),lines:Object.values(lines).map(({row,value})=>({item_id:row.item_id,amount:value}))}
    if(charge) {
      body.order=charge.order_id
      body.lines=[{item_id:charge.item_id,amount:Number(amount.replace(',','.'))>charge.outstanding/100?
        amountText(charge.outstanding):amount}]
    }
    mutation.send('receipt-plan',body,plan=>setPreview({body,plan}))
  }
  const plan=preview?.plan
  return <>
    <form hidden={Boolean(plan)} onSubmit={review}>
      <fieldset disabled={mutation.pending} className="min-w-0 space-y-4">
        {!credit&&<>
          {order?.receipt_revision&&<p className="text-sm text-muted-foreground">
            Можно принять до {rub(order.balance)} по наряду № {order.number}. Авансы и переплату оформляет бухгалтер.
          </p>}
          {charge&&<p className="text-sm text-muted-foreground">По работе осталось {rub(charge.outstanding)}. Излишек останется на балансе клиники.</p>}
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Сумма оплаты, ₽" name="amount" required inputMode="decimal" value={amount} onChange={e=>setAmount(e.target.value)} />
            <Field label="Дата оплаты" type="date" name="received_on" defaultValue={today()} max={today()} required />
            <Choice label="Способ оплаты" name="method" defaultValue="bank" options={Object.entries(paymentMethods)} />
            <Field label="Номер или основание" name="reference" maxLength={100} required />
          </div>
          <Field label="Комментарий" name="note" maxLength={400} />
        </>}
        {order&&<Button type="button" variant="outline" onClick={()=>{
          if (showPicker) { setLines({});setAuto(true);setAmount(amountText(order.balance)) }
          setShowPicker(!showPicker)
        }}>{showPicker?'Оплатить весь наряд':'Выбрать работы'}</Button>}
        {showPicker&&<>
          <WorkPicker clinic={clinic} order={order} lines={lines} choose={choose} />
          {Object.values(lines).map(({row,value})=><div key={row.item_id} className="flex items-end gap-2">
            <Field label={workTitle(row)+' · ₽'} className="min-w-0 flex-1" required inputMode="decimal" value={value}
              onChange={e=>changeLine(row,e.target.value)} />
            <Button type="button" variant="outline" onClick={()=>changeLine(row,null)}>Убрать</Button>
          </div>)}
          <Label className="items-start leading-normal">
            <Checkbox className="mt-0.5" checked={auto} onCheckedChange={v=>setAuto(v===true)} />
            {order?'Остаток распределить по другим работам этого наряда':'Остаток распределить по другим работам в порядке срока оплаты'}
          </Label>
          {!auto&&!order&&<p className="text-sm text-muted-foreground">Неназначенная сумма останется на балансе клиники.</p>}
        </>}
        <Button type="submit" disabled={mutation.pending}>Проверить распределение</Button>
      </fieldset>
    </form>
    {plan&&<div className="space-y-4 text-sm">
      <div className="flex flex-wrap justify-between gap-2 text-base font-semibold">
        <span>{plan.reference}</span><span>{rub(plan.amount)}</span>
      </div>
      {!credit&&<p className="text-muted-foreground">{date(preview.body.received_on)} · {paymentMethods[preview.body.method]}{preview.body.note&&' · '+preview.body.note}</p>}
      <div className="max-h-[38svh] divide-y overflow-y-auto border-y">
        {plan.rows.map(r=><div key={r.item_id} className="flex items-start justify-between gap-3 py-3">
          <div>{workTitle(r)}
            <p className="text-xs text-muted-foreground">{r.explicit?'По назначению':'По сроку'} · останется к оплате {rub(r.outstanding-r.amount)}</p>
          </div>
          <strong className="whitespace-nowrap">{rub(r.amount)}</strong>
        </div>)}
      </div>
      <p>Зачтено по работам <strong>{rub(plan.amount-plan.free)}</strong></p>
      {plan.free>0&&<p className="rounded-lg bg-muted p-3">На балансе клиники останется <strong>{rub(plan.free)}</strong>. Возврат оформляется отдельно.</p>}
      <div className="flex flex-wrap justify-end gap-2">
        <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>{setPreview(null);mutation.setError('')}}>Изменить</Button>
        <Button type="button" disabled={mutation.pending} onClick={()=>mutation.send('receipt-confirm',
          {...preview.body,version:plan.version},onSave)}>{credit?'Подтвердить зачёт':'Записать оплату'}</Button>
      </div>
    </div>}
    <Problem>{mutation.error}</Problem>
  </>
}
