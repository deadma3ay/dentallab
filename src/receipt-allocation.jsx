import { labDay } from './lab-time'
import { useEffect, useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { api, useMutation, useQuery } from './api'
import { DeleteButton, Choice, Field, FilterGroup, Problem, Result, SearchBox, date, fields, rub } from './ui'

export const paymentMethods={bank:'Банковский перевод',cash:'Наличные',card:'Карта',other:'Другой способ'}
const today=()=>labDay(new Date())
const amountText=cents=>(Number(cents)/100).toFixed(2)
// Same precision and limit as money() on the server. Never round a typed payment.
export function paymentCents(value) {
  const m=value.trim().match(/^(\d{1,8})(?:[.,](\d{1,2}))?$/)
  if (!m) return 0
  const n=Number(m[1])*100+Number((m[2]||'').padEnd(2,'0'))
  return n<=1000000000?n:0
}
const workTitle=r=>[r.number&&'№ '+r.number,r.clinic_reference,r.name,r.teeth,
  Number(r.adjustment)!==0&&'с учётом корректировки наряда'].filter(Boolean).join(' · ')

export function ReceiptPurpose({value,history=false}) {
  if (!value) return null
  const remaining=value.matches.reduce((total,row)=>total+row.balance-row.applied,0)
  const prior=value.matches.filter(m=>m.kind==='opening').length
  const count=value.count-prior
  const word=count%10===1&&count%100!==11?'наряд':count%10>=2&&count%10<=4&&(count%100<12||count%100>14)?'наряда':'нарядов'
  return <section aria-label="Назначение платежа" className="min-w-0 space-y-2 rounded-lg border bg-muted/40 p-3 text-sm">
    <h3 className="font-semibold">{history?'При регистрации':'По назначению'}{count>0&&' · '+count+' '+word}{prior>0&&' · начальных долгов '+prior}</h3>
    <p className="text-muted-foreground [overflow-wrap:anywhere]">{value.text}</p>
    <ul className="max-h-44 divide-y overflow-y-auto">
      {value.matches.map(m=><li key={m.kind+m.number} className="flex flex-wrap justify-between gap-x-3 py-1.5">
        <span className="min-w-0">{m.label}{m.date?' от '+m.date:''}
          {m.kind==='invoice'&&<small className="block text-muted-foreground">Наряды · {m.orders.join(', ')}</small>}
        </span>
        <span className={m.applied<m.balance?'text-amber-900':''}>{rub(m.applied)} из {rub(m.balance)}</span>
      </li>)}
    </ul>
    {remaining>0&&!history&&<p className="text-amber-900">По указанным позициям останется {rub(remaining)}. Сумма распределена в порядке перечисления.</p>}
  </section>
}

export function ReceiptDialog({ clinic,clinicName,credit,csrf,onSave }) {
  return <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
    <DialogHeader>
      <DialogTitle>{credit?'Распределить остаток':'Поступление от клиники'}</DialogTitle>
      <DialogDescription>{clinicName&&<strong className="mb-1 block text-foreground">{clinicName}</strong>}{credit?credit.reference+' · доступно '+rub(credit.available):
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
    {!order&&<SearchBox label="Найти наряд" placeholder="Номер, бланк или работа" value={term} onChange={event=>{setTerm(event.target.value);setPage(1)}} />}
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

function AllocationRows({plan,hidden=false}) {
  return <div hidden={hidden} className="max-h-[38svh] divide-y overflow-y-auto border-y">
    {plan.rows.map(r=><div key={r.item_id} className="flex flex-wrap items-start justify-between gap-3 py-3">
      <div className="min-w-0 [overflow-wrap:anywhere]">{workTitle(r)}
        <p className="text-xs text-muted-foreground">{r.purpose_label||(r.explicit?'По назначению':'По сроку')} · останется к оплате {rub(r.outstanding-r.amount)}</p>
      </div>
      <strong className="whitespace-nowrap">{rub(r.amount)}</strong>
    </div>)}
  </div>
}

// The form stays editable while the server calculates a non-posting plan.
// A change unmounts the previous result, including any pending request.
function OrderReceiptPlan({body,csrf,mutation,onSave,refresh,retry,setRetry,dismiss}) {
  const serialized=JSON.stringify(body)
  const [result,setResult]=useState(null)
  const [attempt,setAttempt]=useState(0)
  useEffect(()=>{
    const controller=new AbortController()
    const {signal}=controller
    const timer=setTimeout(async()=>{
      try {
        const plan=await api('receipt-plan',{},{data:JSON.parse(serialized),csrf,signal})
        if (!signal.aborted) setResult({plan})
      } catch (error) {
        if (!signal.aborted) setResult({error})
      }
    },350)
    return ()=>{clearTimeout(timer);controller.abort()}
  },[serialized,csrf,attempt])

  if (!result) return <p role="status" className="text-sm text-muted-foreground">Проверяем распределение…</p>
  if (result.error) {
    const stale=[401,403,409].includes(result.error.status)
    return <div className="space-y-2">
      <Problem>{result.error.message}</Problem>
      <Button type="button" variant="outline" onClick={stale?refresh:()=>{setResult(null);setAttempt(n=>n+1)}}>
        {stale?'Обновить наряд':'Проверить ещё раз'}
      </Button>
    </div>
  }
  const {plan}=result
  const single=dismiss&&plan.rows.length===1&&plan.rows[0].outstanding===body.expected_balance
  function confirm() {
    mutation.send('receipt-confirm',{...body,version:plan.version},result=>onSave(result,plan),error=>{
      // An interrupted response may mean the receipt is already registered.
      // Keep exactly this payload and request ID until the server answers.
      if (!error.status||error.status>=500) {
        setRetry(true)
        mutation.setError('Нет подтверждения записи. Повторите запрос с тем же основанием или проверьте платёж в сверке.')
      } else {
        setRetry(false)
        mutation.setError('')
        setResult({error})
      }
    })
  }
  return <section aria-label="Распределение оплаты" className="min-w-0 space-y-3 text-sm">
    {single?<div className="flex flex-wrap items-baseline justify-between gap-2 border-y py-3">
      <span className="min-w-0 [overflow-wrap:anywhere]">{workTitle(plan.rows[0])}</span>
      <strong className="whitespace-nowrap">{rub(plan.amount)}</strong>
    </div>:<>
      <div className="flex flex-wrap justify-between gap-2 font-semibold">
        <h4>По работам</h4><span>{rub(plan.amount)}</span>
      </div>
      <AllocationRows plan={plan}/>
    </>}
    <p>Останется по наряду <strong>{rub(body.expected_balance-plan.amount)}</strong></p>
    <DialogFooter>
      {dismiss&&<Button type="button" variant="outline" disabled={mutation.pending} onClick={dismiss}>Отмена</Button>}
      <Button type="button" className="max-sm:w-full" disabled={mutation.pending} onClick={confirm}>
        {retry?'Повторить запрос':'Записать оплату'}
      </Button>
    </DialogFooter>
  </section>
}

export function ReceiptForm({ clinic,credit,order,charge,csrf,onSave,refresh,onPosting,dismiss }) {
  const mutation=useMutation(csrf)
  useEffect(()=>{onPosting?.(mutation.pending)},[onPosting,mutation.pending])
  const [preview,setPreview]=useState(null)
  const [lines,setLines]=useState({})
  const [auto,setAuto]=useState(Boolean(order))
  const [showPicker,setShowPicker]=useState(!order&&!charge)
  const [method,setMethod]=useState('bank')
  const [retry,setRetry]=useState(false)
  const [details,setDetails]=useState(()=>({received_on:today(),reference:'',note:''}))
  const bind=name=>({name,value:details[name],onChange:e=>{
    setDetails({...details,[name]:e.target.value})
    mutation.setError('')
  }})
  const [mode,setMode]=useState('manual')
  const [purpose,setPurpose]=useState('')
  const purposeId=useId()
  const canMatch=!credit&&!order&&!charge&&method==='bank'
  const matching=canMatch&&mode==='purpose'
  function chooseMode(value) {
    setMode(value)
    setAuto(false)
    mutation.setError('')
  }
  // An untouched order total follows the selection. Only a typed payment is a limit.
  const [entered,setEntered]=useState(null)
  const picking=Boolean(order&&showPicker)
  const selected=Object.values(lines)
  const parts=selected.map(({value})=>paymentCents(value))
  const allocated=parts.reduce((sum,n)=>sum+n,0)
  const bySelection=picking&&entered===null
  const amount=entered??(picking?(allocated&&!parts.includes(0)?amountText(allocated):''):
    order?amountText(order.balance):charge?amountText(charge.outstanding):'')
  const paid=paymentCents(amount)
  // Receipts with a free balance, named works or a clinic-wide allocation
  // keep their separate review step.
  const direct=Boolean(order&&!picking&&(paid<=order.balance||order.receipt_revision))
  const scope=order?{order:order.id,expected_balance:Number(order.balance),
    ...(order.receipt_revision?{receipt_revision:order.receipt_revision}:{})}:{}
  const draft=direct?{clinic,...scope,...details,method,amount,auto:true,lines:[]}:null
  function directProblem() {
    if (!paid) return 'Укажите от 0,01 до 10 000 000 ₽ с точностью до копейки.'
    if (paid>order.balance) return 'Сумма превышает долг по наряду. Аванс оформляет бухгалтер.'
    if (!details.received_on||details.received_on>today()) return 'Укажите фактическую дату оплаты.'
    if (!details.reference.trim()) return 'Введите номер или основание, чтобы увидеть распределение по работам.'
    return ''
  }
  const hint=direct&&directProblem()
  const remainder=paid-allocated
  const otherDue=picking?order.balance-selected.reduce((sum,{row})=>sum+Number(row.outstanding),0):0
  function selectionProblem() {
    if (!picking) return ''
    if (!selected.length) return 'Выберите работу или вернитесь к оплате всего наряда.'
    if (parts.includes(0)) return 'Укажите по каждой работе положительную сумму с точностью до копейки.'
    const excess=selected.findIndex(({row},i)=>parts[i]>row.outstanding)
    if (excess>=0) return 'По работе '+workTitle(selected[excess].row)+' можно зачесть до '+rub(selected[excess].row.outstanding)+'.'
    if (!paid) return 'Проверьте сумму оплаты. Укажите от 0,01 до 10 000 000 ₽ с точностью до копейки.'
    if (remainder<0) return 'Распределено на '+rub(-remainder)+' больше суммы оплаты.'
    if (order.receipt_revision&&paid>order.balance) return 'Сумма превышает долг по наряду. Аванс оформляет бухгалтер.'
    if (remainder>otherDue) return 'Остаток платежа больше долга по остальным работам. Сверьте суммы.'
    if (remainder>0&&!auto) return 'Осталось распределить '+rub(remainder)+'.'
    return ''
  }
  const problem=selectionProblem()
  const changeLine=(row,value)=>{
    const next={...lines}
    if (value===null) delete next[row.item_id]
    else next[row.item_id]={row,value}
    setLines(next)
    mutation.setError('')
  }
  const choose=(row,on)=>{
    const next=picking&&!bySelection?Math.min(remainder,row.outstanding):row.outstanding
    changeLine(row,on?(next>0?amountText(next):''):null)
  }
  const review=event=>{
    event.preventDefault()
    if (direct||problem) return
    const body={clinic,...(credit?{advance:credit.id}:fields(event.currentTarget)),auto,
      ...scope,lines:matching?[]:Object.values(lines).map(({row,value})=>({item_id:row.item_id,amount:value}))}
    if (matching&&!purpose.trim()) return mutation.setError('Введите назначение платежа или выберите работы вручную.')
    if(charge) {
      body.order=charge.order_id
      body.lines=[{item_id:charge.item_id,amount:Number(amount.replace(',','.'))>charge.outstanding/100?
        amountText(charge.outstanding):amount}]
    }
    mutation.send('receipt-plan',body,plan=>{
      if (matching&&!plan.purpose) return mutation.setError('Не удалось проверить назначение. Обновите страницу.')
      setPreview({body,plan})
    })
  }
  const plan=preview?.plan
  const [expanded,showRows]=useState(false)
  return <>
    <form hidden={Boolean(plan)} onSubmit={review} className="space-y-4">
      <fieldset disabled={mutation.pending||retry} className="min-w-0 space-y-4">
        {!credit&&<>
          {!dismiss&&order?.receipt_revision&&<p className="text-sm text-muted-foreground">
            Можно принять до {rub(order.balance)} по наряду № {order.number}. Авансы и переплату оформляет бухгалтер.
          </p>}
          {charge&&<p className="text-sm text-muted-foreground">По работе осталось {rub(charge.outstanding)}. Излишек останется на балансе клиники.</p>}
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Сумма оплаты, ₽" name="amount" required inputMode="decimal" value={amount}
              onChange={e=>{setEntered(e.target.value);mutation.setError('')}} />
            <Field label="Дата оплаты" type="date" {...bind('received_on')} max={today()} required />
            <Choice label="Способ оплаты" name="method" value={method} options={Object.entries(paymentMethods)}
              onValueChange={value=>{setMethod(value);mutation.setError('');if (matching) chooseMode('manual')}} />
            <Field label="Номер или основание" {...bind('reference')} maxLength={100} required />
          </div>
          {dismiss?<details className="text-sm">
            <summary className="cursor-pointer font-medium text-primary max-lg:py-3">Добавить комментарий</summary>
            <Field label="Комментарий" {...bind('note')} maxLength={400} />
          </details>:<Field label="Комментарий" {...bind('note')} maxLength={400} />}
        </>}
        {order&&(!dismiss||order.items.filter(i=>i.outstanding>0).length!==1)&&<Button type="button" variant="outline" onClick={()=>{
          if (showPicker) { setLines({});setEntered(null) }
          setAuto(showPicker)
          mutation.setError('')
          setShowPicker(!showPicker)
        }}>{showPicker?'Оплатить весь наряд':'Выбрать работы'}</Button>}
        {showPicker&&<>
          {canMatch&&<FilterGroup label="Распределение" value={mode} onChange={chooseMode}
            values={[['manual','Выбрать работы'],['purpose','По назначению']]}/>}
          {matching?<div className="field">
            <Label htmlFor={purposeId}>Назначение платежа</Label>
            <Textarea id={purposeId} name="purpose" rows={2} maxLength={600} required value={purpose}
              onChange={e=>setPurpose(e.target.value)} placeholder="Счёт № 12, наряды № 31 и 32"/>
            <p className="text-sm text-muted-foreground">Укажите номера в порядке оплаты. Для начального долга введите «Долг № 0017». Если нужны конкретные суммы, выберите работы вручную.</p>
            {Object.keys(lines).length>0&&<p className="text-sm text-amber-900">В этом режиме ручной выбор не применяется.</p>}
          </div>:<WorkPicker clinic={clinic} order={order} lines={lines} choose={choose} />}
          {!matching&&Object.values(lines).map(({row,value})=><div key={row.item_id} className="flex items-end gap-2">
            <Field label={workTitle(row)+' · ₽'} className="min-w-0 flex-1" required inputMode="decimal" value={value}
              onChange={e=>changeLine(row,e.target.value)} />
            <DeleteButton onClick={()=>changeLine(row,null)}>Убрать</DeleteButton>
          </div>)}
          {picking&&!bySelection&&selected.length>0&&<div className="flex flex-wrap items-center justify-between gap-2 text-sm">
            <span>Распределено вручную · <strong>{rub(allocated)}</strong></span>
            <Button type="button" size="sm" variant="outline" onClick={()=>{setEntered(null);setAuto(false);mutation.setError('')}}>
              Взять сумму работ
            </Button>
          </div>}
          {(!picking||(!bySelection&&otherDue>0&&selected.length>0))&&<Label className="items-start leading-normal">
            <Checkbox className="mt-0.5" checked={auto} onCheckedChange={v=>setAuto(v===true)} />
            {order?'Остаток распределить по другим работам этого наряда':'Остаток распределить по другим работам в порядке срока оплаты'}
          </Label>}
          {!auto&&!order&&<p className="text-sm text-muted-foreground">Неназначенная сумма останется на балансе клиники.</p>}
        </>}
        {!direct&&<div className="sticky bottom-0 bg-background py-2">
          {picking&&<div role="status" className="mb-2 text-sm">
            {problem?<span className="text-amber-900">{problem}</span>:<>Сумма оплаты · <strong>{rub(paid)}</strong>
              {remainder>0&&' · распределить автоматически '+rub(remainder)}</>}
          </div>}
          <Button type="submit" disabled={mutation.pending||Boolean(problem)}>Проверить распределение</Button>
        </div>}
      </fieldset>
      {direct&&(hint?<p role="status" className="text-sm text-muted-foreground">{hint}</p>:
        <OrderReceiptPlan key={JSON.stringify(draft)} body={draft} csrf={csrf} onSave={onSave} refresh={refresh}
          mutation={mutation} retry={retry} setRetry={setRetry} dismiss={dismiss}/>)}
    </form>
    {plan&&<div className="space-y-4 text-sm">
      <div className="flex flex-wrap justify-between gap-2 text-base font-semibold">
        <span>{plan.reference}</span><span>{rub(plan.amount)}</span>
      </div>
      {!credit&&<p className="text-muted-foreground">{date(preview.body.received_on)} · {paymentMethods[preview.body.method]}{preview.body.note&&' · '+preview.body.note}</p>}
      <ReceiptPurpose value={plan.purpose}/>
      {plan.purpose&&<>
        {plan.amount-plan.free>plan.purpose.assigned&&<p>По другим работам в порядке срока оплаты · <strong>{rub(plan.amount-plan.free-plan.purpose.assigned)}</strong></p>}
        <Button type="button" size="sm" variant="outline" aria-expanded={expanded} onClick={()=>showRows(!expanded)}>
          {expanded?'Скрыть разбивку':'Показать по работам'} · {plan.rows.length}
        </Button>
      </>}
      <AllocationRows plan={plan} hidden={!!plan.purpose&&!expanded}/>
      <p>Зачтено по работам <strong>{rub(plan.amount-plan.free)}</strong></p>
      {plan.free>0&&<p className="rounded-lg bg-muted p-3">На балансе клиники останется <strong>{rub(plan.free)}</strong>. Возврат оформляется отдельно.</p>}
      <DialogFooter className="sticky bottom-0 bg-background py-1 sm:flex-wrap">
        <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>{setPreview(null);showRows(false);mutation.setError('')}}>Изменить</Button>
        <Button type="button" disabled={mutation.pending} onClick={()=>mutation.send('receipt-confirm',
          {...preview.body,version:plan.version},result=>onSave(result,plan))}>{credit?'Подтвердить зачёт':'Записать оплату'}</Button>
      </DialogFooter>
    </div>}
    <Problem>{mutation.error}</Problem>
  </>
}
