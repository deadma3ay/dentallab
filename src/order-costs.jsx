import { useState } from 'react'
import { Ban, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation } from './api'
import { Actions, Choice, Field, Problem, date, fields, rub } from './ui'

const categories={material:'Материалы',labor:'Труд',equipment:'Оборудование',contractor:'Подрядчики',other:'Прочие расходы'}
const manualCategories=Object.entries(categories).filter(([key])=>key!=='material')
const cost=value=>value==null?'—':rub(value)
const percent=new Intl.NumberFormat('ru-RU',{style:'percent',maximumFractionDigits:2})

export function OrderCosts({ order, csrf, refresh }) {
  const { categories:totals,entries,commercial,commercial_source,planned_total,actual_total,profit,margin,gaps,material_extra_planned }=order.costs
  const materialDelta=totals.material.planned!=null&&totals.material.actual!=null&&!gaps.material_planned&&!gaps.material_actual
    ?Number(totals.material.actual)-Number(totals.material.planned):null
  const [dialog,setDialog]=useState(null)
  const mutation=useMutation(csrf)
  const row=dialog?.entry
  const planGaps=[gaps.material_planned&&'закупочная цена материала',gaps.labor_planned&&'тариф труда',
    gaps.equipment_planned&&'тариф оборудования'].filter(Boolean)
  const actualGaps=[gaps.material_actual&&'цена списанных партий',gaps.labor_actual>order.costs.awaiting_piecework&&'тариф труда',
    gaps.equipment_actual&&'тариф оборудования',gaps.manual_operations&&'труд и оборудование по ручным операциям',
    gaps.legacy_work&&'затраты на завершённые до переноса операции',
    ...(order.costs.missing_actuals||[]).map(key=>categories[key].toLowerCase()+' по плановым расходам')].filter(Boolean)
  function open(value) {
    mutation.setError('')
    setDialog(value)
  }
  function submit(event) {
    event.preventDefault()
    const data=fields(event.currentTarget)
    mutation.send(row?'order-cost-void':'order-cost-add',{id:order.id,...data,...(row&&{entry_id:row.id})},()=>{
      setDialog(null)
      refresh()
    })
  }
  return <section className="space-y-5 p-5">
    {order.costs.incomplete&&<div className="space-y-1 rounded-lg border bg-muted/40 p-3 text-sm" role="status">
      <p className="font-semibold">{actual_total==null?'Нет данных о фактических расходах':'Предварительно'}</p>
      {order.costs.unfinished&&<p>Остались незавершённые задания.</p>}
      {order.costs.awaiting_piecework>0&&<p>Ожидают подтверждения выработки · {order.costs.awaiting_piecework} оп.</p>}
      {actualGaps.length>0&&<p>Не указаны {actualGaps.join(', ')}.</p>}
      <p>Прибыль и рентабельность появятся после уточнения расходов.</p>
    </div>}
    <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      {[[commercial_source==='invoice'?'Коммерческая сумма по счёту':'Коммерческая сумма заказа',rub(commercial)],
        ['Учтённые расходы',cost(actual_total)],['Прибыль',cost(profit)],
        ['Рентабельность',margin==null?'—':percent.format(margin/100)]].map(([label,value])=>
        <div className="rounded-lg border p-3" key={label}>
          <dt className="text-sm text-muted-foreground">{label}</dt><dd className="mt-1 text-lg font-semibold proportional-nums">{value}</dd>
        </div>)}
    </dl>
    <div className="rounded-lg border">
      <Table aria-label="Себестоимость по видам расходов">
        <TableHeader><TableRow><TableHead>Вид расхода</TableHead><TableHead className="text-right">План</TableHead>
          <TableHead className="text-right">Факт</TableHead></TableRow></TableHeader>
        <TableBody>{Object.entries(categories).map(([key,label])=><TableRow key={key}>
          <TableCell>{label}</TableCell><TableCell className="text-right">{cost(totals[key].planned)}</TableCell>
          <TableCell className="text-right">{cost(totals[key].actual)}</TableCell>
        </TableRow>)}
        <TableRow className="font-semibold"><TableCell>Итого</TableCell><TableCell className="text-right">{cost(planned_total)}</TableCell>
          <TableCell className="text-right">{cost(actual_total)}</TableCell></TableRow></TableBody>
      </Table>
    </div>
    {materialDelta!=null&&<p className="text-sm">Отклонение от нормы по материалам · <strong>{materialDelta>0?'+':''}{rub(materialDelta)}</strong></p>}
    {order.costs.piecework_actual!=null&&<p className="text-sm text-muted-foreground">
      В труд включена <a className="table-link" href="#/piecework">сдельная выработка</a> · {rub(order.costs.piecework_actual)}.
      Часовая ставка для этих операций используется только в плане.
    </p>}
    {Number(material_extra_planned)>0&&<p className="text-sm text-muted-foreground">
      Оценка согласованного материала сверх нормы · {rub(material_extra_planned)}
    </p>}
    {(planGaps.length>0||gaps.manual_operations)&&<div className="space-y-1 text-sm text-muted-foreground">
      {planGaps.length>0&&<p>В плане не указаны {planGaps.join(', ')}.</p>}
      {gaps.manual_operations&&<p>Труд и оборудование по ручным операциям учитываются через добавленные расходы.</p>}
    </div>}
    <section data-register="" className="space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        <h2 className="mr-auto font-semibold">Дополнительные расходы</h2>
        <span data-register-columns="" className="empty:hidden"/>
        <Button type="button" className="register-create" variant="outline" onClick={()=>open({})}><Plus />Добавить расход</Button>
      </div>
      {entries.length>0&&<div className="rounded-lg border"><Table className="register-table" aria-label="Дополнительные расходы">
        <TableHeader><TableRow><TableHead>Расход</TableHead><TableHead className="text-right">План</TableHead>
          <TableHead className="text-right">Факт</TableHead><TableHead>Учёт</TableHead></TableRow></TableHeader>
        <TableBody>{entries.map(entry=><TableRow key={entry.id}>
          <TableCell><p>{entry.name}</p><p className="text-xs text-muted-foreground">{categories[entry.category]} · {entry.author} · {date(entry.created_at)}</p></TableCell>
          <TableCell className="text-right">{cost(entry.planned)}</TableCell><TableCell className="text-right">{cost(entry.actual)}</TableCell>
          <TableCell>{entry.voided_at?<><p>Отменён · {entry.void_author}</p><p className="text-xs text-muted-foreground">{entry.void_reason}</p></>:
            entry.contract_job?<span className="text-sm">{entry.received_at?'Принято у подрядчика':'Ожидает приёмки'}</span>:
            <Actions label={'Действия · '+entry.name} items={[{text:'Отменить расход',icon:Ban,danger:true,onSelect:()=>open({entry})}]}/>}</TableCell>
        </TableRow>)}</TableBody>
      </Table></div>}
    </section>
    <Dialog open={dialog!==null} onOpenChange={value=>{if(!value&&!mutation.pending)setDialog(null)}}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{row?'Отменить расход':'Добавить расход'}</DialogTitle>
          <DialogDescription>{row?row.name:'Заполните плановую, фактическую или обе суммы.'}</DialogDescription>
        </DialogHeader>
        <form className="space-y-4" onSubmit={submit}>
          {row?<Field name="reason" label="Причина отмены" required maxLength={240} />:<>
            <Choice name="category" label="Вид расхода" options={manualCategories} defaultValue="contractor" required />
            <Field name="name" label="За что" required maxLength={120} />
            <div className="form-grid">
              <Field name="planned" label="План, ₽" inputMode="decimal" />
              <Field name="actual" label="Факт, ₽" inputMode="decimal" />
            </div>
          </>}
          <Problem>{mutation.error}</Problem>
          <DialogFooter>
            <DialogClose asChild><Button type="button" variant="outline" disabled={mutation.pending}>Закрыть</Button></DialogClose>
            <Button type="submit" disabled={mutation.pending}>{row?'Подтвердить отмену':'Сохранить'}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  </section>
}
