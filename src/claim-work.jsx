import { useState } from 'react'
import { RefreshCw } from 'lucide-react'
import { useQuery } from './api'
import { Choice, Field, Problem, Result, fields, rub, sourceLabels } from './ui'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'

const prices={catalog:'Базовый прайс',doctor:'Тариф врача',contract:'Прайс клиники'}
const inputs=Object.entries({...sourceLabels,both:'Файл и образец'})

function cents(value) {
  const match=String(value??'').trim().match(/^(\d{1,8})(?:[.,](\d{1,2}))?$/)
  if (!match) return 0
  const n=Number(match[1])*100+Number((match[2]||'').padEnd(2,'0'))
  return n<=1000000000?n:0
}

export function ClaimWork({claim,responsibility,mutation,onSave}) {
  const result=useQuery('warranty-quote',{id:claim.id})
  const [values,setValues]=useState({})
  const [approved,confirm]=useState('')
  function edit(patch) {
    confirm('')
    setValues(before=>({...before,...patch}))
  }
  return <Result state={result}>{quote=>{
    const manual=quote.rows.filter(row=>row.manual)
    const ready=manual.every(row=>cents(values[row.id])>0)&&
      (!quote.journal||quote.rows.every(row=>row.input_kind!=='none'||values['source-'+row.id]))
    const total=quote.subtotal+manual.reduce((sum,row)=>sum+row.quantity*cents(values[row.id]),0)
    const agreed=approved===quote.version+responsibility
    const branch=quote.branches.some(b=>b.id===values.branch)?values.branch:quote.branch||''
    const mode=quote.branches.length?values.mode||quote.handover_mode:'self'
    return <form className="space-y-4 rounded-lg border p-4" aria-label="Расчёт новой работы" onSubmit={event=>{
      event.preventDefault()
      if(!ready||!agreed||total<=0||mutation.pending) return
      const {due_on,note}=fields(event.currentTarget)
      mutation.send('warranty-decision',{id:claim.id,decision:'billable',responsibility,due_on,note,
        version:quote.version,confirmed:agreed,confirmed_total:total,branch:branch||null,handover_mode:mode,
        manual_prices:Object.fromEntries(manual.map(row=>[row.id,values[row.id]])),
        input_kinds:quote.rows.map(row=>quote.journal?values['source-'+row.id]||row.input_kind:values.source||'digital')
      },onSave)
    }}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="break-words font-semibold">{[quote.clinic,quote.doctor].filter(Boolean).join(' · ')}</h3>
        <Button type="button" size="sm" variant="outline" disabled={mutation.pending}
          onClick={()=>{confirm('');mutation.setError('');result.refresh()}}><RefreshCw/>Обновить расчёт</Button>
      </div>
      <p className="text-sm text-muted-foreground">В новый заказ попадут только изделия из рекламации. Потребуются новые исходники. Старые оплаты, документы и остаток долга сохранятся в исходном заказе.</p>
      <ul className="divide-y border-y">{quote.rows.map(row=>{
        const key='source-'+row.id
        const title=[row.name,row.teeth,row.shade].filter(Boolean).join(' · ')
        return <li key={row.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
          <div className="min-w-0 flex-1 basis-56 space-y-1 break-words text-sm">
            <h4 className="font-semibold">{title}</h4>
            <p className="text-muted-foreground">{[row.material,row.implant_system,row.work_content].filter(Boolean).join(' · ')}</p>
            {row.manual?<Field label={'Цена за '+row.unit+', ₽'} required inputMode="decimal" value={values[row.id]||''}
              onChange={event=>edit({[row.id]:event.target.value})} />:<p>{prices[row.source]} · {rub(row.price)} за {row.unit}</p>}
            {row.adjustment!==0&&<p>{row.adjustment<0?'Скидка':'Надбавка'} · {rub(Math.abs(row.adjustment))}</p>}
            {row.needs_plan&&<p className="text-amber-800">После приёмки нужно задать план работ.</p>}
          </div>
          {quote.journal&&<Choice className="w-full sm:w-48" label={'Исходник'+(row.teeth?' · '+row.teeth:'')}
            value={values[key]||(row.input_kind==='none'?'':row.input_kind)} required options={inputs} onValueChange={v=>edit({[key]:v})}/>}
          <div className="text-sm sm:text-right"><p>{row.quantity} {row.unit}</p>
            <strong>{row.manual&&!cents(values[row.id])?'Нужна цена':rub(row.manual?cents(values[row.id])*row.quantity:row.amount)}</strong>
          </div>
        </li>
      })}</ul>
      <div className="form-grid">
        {quote.branches.length>0&&<Choice label="Филиал" required options={quote.branches.map(b=>[b.id,b.name])}
          value={branch} onValueChange={v=>edit({branch:v})}/>}
        {quote.journal?<Choice label="Способ выдачи" value={mode} onValueChange={v=>edit({mode:v})}
          options={quote.branches.length?[['self','Самовывоз'],['delivery','Доставка в филиал']]:[['self','Самовывоз']]} />:
          <Choice label="Исходник заказа" value={values.source||'digital'} options={Object.entries(sourceLabels)} onValueChange={v=>edit({source:v})}/>}
        <Field label="Срок новой работы" name="due_on" required type="date" value={values.due||''} onChange={e=>edit({due:e.target.value})}/>
      </div>
      {branch&&<p className="text-sm text-muted-foreground">{quote.branches.find(b=>b.id===branch)?.address}</p>}
      <Field label="Основание платной работы" name="note" maxLength={600} required value={values.note||''} onChange={e=>edit({note:e.target.value})}/>
      <div aria-live="polite">
        <p className="font-semibold">Итого · {ready?rub(total):'Укажите цены'}</p>
        <p className="text-sm text-muted-foreground">{quote.basis==='ready'?'Начисление после контроля всего наряда.':
          quote.basis==='handoff'?'Начисление по факту выдачи.':'Оплата учитывается в новом заказе.'}</p>
      </div>
      <Label className="items-start leading-normal"><Checkbox className="mt-0.5 shrink-0" disabled={!ready||!total}
        checked={agreed} onCheckedChange={v=>confirm(v===true?quote.version+responsibility:'')}/>
        Стоимость и условия новой работы согласованы с клиникой</Label>
      <Problem>{mutation.error}</Problem>
      <Button type="submit" disabled={!agreed||!ready||!total||mutation.pending||Boolean(quote.branches.length&&!branch)}>Создать платный заказ</Button>
    </form>
  }}</Result>
}
