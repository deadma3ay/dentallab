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

export function OrderCosts({ order, csrf, refresh }) {
  const {categories:totals,entries,commercial,commercial_source,actual_total}=order.costs
  const [dialog,setDialog]=useState(null)
  const mutation=useMutation(csrf)
  const row=dialog?.entry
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
    <dl className="grid gap-3 sm:grid-cols-2">
      {[[commercial_source==='invoice'?'Сумма по счёту':'Сумма наряда',rub(commercial)],
        ['Учтённые расходы',cost(actual_total)]].map(([label,value])=>
        <div className="rounded-lg border p-3" key={label}>
          <dt className="text-sm text-muted-foreground">{label}</dt><dd className="mt-1 text-lg font-semibold">{value}</dd>
        </div>)}
    </dl>
    <div data-register="" className="rounded-lg border">
      <div className="toolbar"><h2 className="mr-auto font-semibold">Фактические расходы</h2><span data-register-columns="" className="empty:hidden"/></div>
      <Table className="register-table" aria-label="Себестоимость по видам расходов">
        <TableHeader><TableRow><TableHead>Вид расхода</TableHead><TableHead className="text-right">Учтено</TableHead></TableRow></TableHeader>
        <TableBody>{Object.entries(categories).map(([key,label])=><TableRow key={key}>
          <TableCell>{label}</TableCell><TableCell className="text-right">{cost(totals[key].actual)}</TableCell>
        </TableRow>)}
        <TableRow className="font-semibold"><TableCell>Итого</TableCell><TableCell className="text-right">{cost(actual_total)}</TableCell></TableRow></TableBody>
      </Table>
    </div>
    {order.costs.awaiting_piecework>0&&<p className="text-sm text-muted-foreground">Ожидают подтверждения выработки · {order.costs.awaiting_piecework}</p>}
    <section data-register="" className="space-y-3">
      <div data-table-title="" className="flex flex-wrap items-center gap-2">
        <h2 className="mr-auto font-semibold">Дополнительные расходы</h2>
        <span data-register-columns="" className="empty:hidden"/>
        <Button type="button" className="register-create" variant="outline" onClick={()=>open({})}><Plus />Добавить расход</Button>
      </div>
      {entries.length>0&&<div className="rounded-lg border"><Table className="register-table" aria-label="Дополнительные расходы">
        <TableHeader><TableRow><TableHead>Расход</TableHead>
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
          <DialogDescription>{row?row.name:'Добавьте фактически понесённый расход.'}</DialogDescription>
        </DialogHeader>
        <form className="space-y-4" onSubmit={submit}>
          {row?<Field name="reason" label="Причина отмены" required maxLength={240} />:<>
            <Choice name="category" label="Вид расхода" options={manualCategories} defaultValue="contractor" required />
            <Field name="name" label="За что" required maxLength={120} />
            <div className="form-grid">
              <Field name="actual" label="Сумма, ₽" inputMode="decimal" required />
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
