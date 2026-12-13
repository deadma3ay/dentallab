import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Field, Problem, date, fields } from './ui'

const number = new Intl.NumberFormat('ru-RU',{maximumFractionDigits:3})
const amount = (quantity,unit) => number.format(quantity/1000)+' '+unit

export function ReserveDelta({unit,request}) {
  const {norm_at_request:norm,required_at_request:before,quantity,allowance_at_request:limit}=request
  if (!(norm>0)||before==null||!(quantity>0)) return null
  const total=Number(before)+Number(quantity)
  const excess=total-norm
  return <p className="whitespace-normal text-sm leading-5 text-muted-foreground">
    Норма {amount(norm,unit)} · С учётом запроса {amount(total,unit)}
    {excess>0&&<> · Сверх нормы {amount(excess,unit)} (+{number.format(excess*100/norm)} %)</>}
    {limit!=null&&<> · Допуск на момент запроса {limit} %</>}
  </p>
}

export function ReserveReviewList({inbox,csrf,reload,setPage}) {
  const [snapshot,select]=useState(null)
  const mutation=useMutation(csrf)
  const row=snapshot
  function submit(event) {
    event.preventDefault()
    const decision=event.nativeEvent.submitter?.value
    if (!decision) return
    mutation.send('production-reserve-senior',{
      request_id:row.request_id,rule_revision:row.rule_revision,material_revision:row.material_revision,
      decision,note:fields(event.currentTarget).note,
    },()=>{
      select(null)
      const result=decision==='approved'?'Запрос согласован':'Запрос отклонён'
      reload('Наряд № '+row.number+' · '+row.material+' · '+result)
    })
  }
  return <section aria-label="Согласование материалов" className="panel mb-4 divide-y text-sm">
    <h2 className="px-4 py-3 font-semibold">Дополнительный материал · {inbox.count}</h2>
    {inbox.rows.map(r=><div key={r.request_id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
      <div className="min-w-0 flex-1 basis-72 space-y-1 break-words">
        <p className="font-medium">№ {r.number} · {r.item_name} {r.teeth} · {r.operation}</p>
        <p>{r.material} · {r.sku} · +{amount(r.quantity,r.unit)}</p>
        <p className="text-muted-foreground">{r.requester} · {r.reason}</p>
      </div>
      <div className="flex flex-wrap items-center gap-3">
        {r.priority==='urgent'&&<span className="font-medium text-destructive">Срочно</span>}
        {r.due_on&&<span className="text-muted-foreground">К {date(r.due_on)}</span>}
        <Button type="button" size="sm" variant="outline" disabled={r.paused} onClick={()=>{
          mutation.setError('')
          select(r)
        }}>{r.paused?'Наряд на паузе':'Рассмотреть'}</Button>
      </div>
    </div>)}
    {inbox.count>10&&<div className="flex items-center justify-between gap-2 p-3">
      <Button variant="outline" size="sm" disabled={inbox.page===1} onClick={()=>setPage(inbox.page-1)}>Назад</Button>
      <span>{inbox.page} из {Math.ceil(inbox.count/10)}</span>
      <Button variant="outline" size="sm" disabled={inbox.page*10>=inbox.count} onClick={()=>setPage(inbox.page+1)}>Далее</Button>
    </div>}
    <Dialog open={!!row} onOpenChange={open=>{if (!open&&!mutation.pending) select(null)}}>
      {row&&<DialogContent className="max-h-[92dvh] overflow-y-auto break-words">
        <DialogHeader>
          <DialogTitle>Дополнительный резерв</DialogTitle>
          <DialogDescription>Наряд № {row.number} · {row.item_name} {row.teeth} · {row.operation}</DialogDescription>
        </DialogHeader>
        <div className="space-y-2 rounded-lg border bg-card p-4 text-sm">
          <p className="font-semibold">{row.material} · {row.sku} · +{amount(row.quantity,row.unit)}</p>
          <p>Зарезервировано {amount(row.reserved_quantity,row.unit)} из {amount(row.required_quantity,row.unit)}</p>
          <ReserveDelta unit={row.unit} request={{...row,norm_at_request:row.norm,required_at_request:row.authorized_quantity??row.required_quantity}}/>
        </div>
        <div className="space-y-1 text-sm">
          <p className="text-muted-foreground">{row.requester} · {date(row.requested_at,true)}</p>
          <p>{row.reason}</p>
        </div>
        <form onSubmit={submit} className="space-y-4">
          <Field name="note" label="Комментарий к решению" placeholder="Обязателен при отказе" maxLength={300}/>
          <Problem>{mutation.error}</Problem>
          <DialogFooter>
            <Button type="submit" variant="outline" value="rejected" disabled={mutation.pending}>Отклонить</Button>
            <Button type="submit" value="approved" disabled={mutation.pending}>Согласовать</Button>
          </DialogFooter>
        </form>
      </DialogContent>}
    </Dialog>
  </section>
}
