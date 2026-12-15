import { useState } from 'react'
import { Building2, PackageCheck } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { HistorySummary, Choice, Field, Problem, Result, date, fields, rub } from './ui'

const labels={place:'Передать подрядчику',receive:'Принять работу',cancel:'Отменить передачу'}

export function ContractDeadline({task,due=task.contract?.due_on}) {
  const limit=[task.agreed_due_on,task.finish_by?.slice(0,10),task.due_on].filter(Boolean).sort()[0]
  if (!limit||!due||due<=limit) return null
  return <p role="status" className="max-w-sm whitespace-normal text-sm font-medium text-amber-900">
    Подрядчик вернёт изделие позже срока {date(limit)}. Согласуйте новую дату.
  </p>
}

function Vendor() {
  const suppliers=useQuery('suppliers')
  return <Result state={suppliers}>{rows=>rows.length?
    <Choice label="Подрядчик" name="supplier_id" required options={rows.map(v=>[v.id,v.name])}/>:
    <a className="table-link" href="#/suppliers/new">Добавить контрагента лаборатории</a>}</Result>
}

function ContractDialog({task,action,close,csrf,refresh}) {
  const mutation=useMutation(csrf)
  const [confirmed,confirm]=useState(false)
  const [due,setDue]=useState('')
  const job=task.contract
  const place=action==='place'
  const cancel=action==='cancel'
  function submit(e) {
    e.preventDefault()
    mutation.send('contract-'+action,{...fields(e.currentTarget),confirmed,
      order_id:task.order_id,id:task.id,job_id:job?.id,contract_revision:task.contract_revision,
      start_version:task.start_version,assignment_revision:task.assignment_revision,material_revision:task.material_revision},
    ()=>{close();refresh()})
  }
  return <Dialog open onOpenChange={open=>{if (!open&&!mutation.pending) close()}}>
    <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg">
      <DialogHeader>
        <DialogTitle>{labels[action]}</DialogTitle>
        <DialogDescription className="break-words">{['Наряд № '+task.number,task.name,task.item_teeth,job?.supplier_name,job&&'№ '+job.reference].filter(Boolean).join(' · ')}</DialogDescription>
      </DialogHeader>
      <form className="min-w-0 space-y-4" onSubmit={submit}>
        {place?<><Vendor/>
          <Field label="Номер заказа подрядчика" name="reference" maxLength={80} required/>
          <Field label="Код модели или комплекта" name="model_ref" maxLength={120} required/>
          <div className="form-grid">
            <Field label="Срок получения" name="due_on" type="date" value={due} onChange={event=>setDue(event.target.value)} required/>
            <Field label="Плановая стоимость, ₽" name="planned" inputMode="decimal" required/>
          </div>
          <ContractDeadline task={task} due={due}/>
          <p className="text-sm text-muted-foreground">Запись фиксирует передачу. Система не отправляет файлы или письма. Резерв этапа вернётся на склад.</p>
        </>:cancel?<><Field label="Причина отмены" name="reason" maxLength={240} required/>
          <p className="text-sm text-muted-foreground">Плановый расход будет отменён. Если этап был внутренним, система заново проверит остатки и восстановит доступный резерв.</p>
        </>:<>
          <p className="break-words text-sm">Комплект · {job.model_ref} · План {rub(job.planned)}</p>
          <Field label="Основание приёмки" name="receipt" maxLength={160} required/>
          <Field label="Фактическая стоимость, ₽" name="actual" inputMode="decimal" required/>
          <p className="text-sm text-muted-foreground">Этап завершится. Расход попадёт в себестоимость, цена для клиники останется прежней. Контроль качества проходит отдельно.</p>
        </>}
        {!cancel&&<Label className="gap-2"><Checkbox checked={confirmed} onCheckedChange={v=>confirm(v===true)}/>
          {place?'Подтверждаю передачу подрядчику':'Работа получена и сверена с заказом'}</Label>}
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <Button type="button" variant="outline" onClick={close} disabled={mutation.pending}>Назад</Button>
          <Button type="submit" disabled={mutation.pending||(!cancel&&!confirmed)}>{labels[action]}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}

export function ContractWork({task,active,csrf,refresh}) {
  const [action,open]=useState(null)
  const job=task.contract
  const eligible=active&&!task.item_canceled_at&&!task.started_at&&!task.finished_at&&task.billing_included&&task.work_basis!=='order'
  const ready=eligible&&!task.order_paused&&!task.cad_blocked&&task.source_ready&&!task.prior_open&&!task.fitting_blocked&&!task.batch_waiting
  if (!job&&!ready&&!task.contract_history?.length) return null
  return <div className="min-w-0 space-y-3 break-words text-sm">
    {job&&<section className="space-y-2 rounded-lg border bg-muted/40 p-4">
      <p className="font-semibold">{job.supplier_name} · № {job.reference}</p>
      <p>Комплект · {job.model_ref} · Передал {job.placed_by} · {date(job.placed_at,true)}</p>
      <p className={job.overdue&&!job.received_at?'text-destructive':''}>{job.overdue&&!job.received_at?'Просрочено':'Срок получения'} · {date(job.due_on)} · План {rub(job.planned)}</p>
      {!job.received_at&&<ContractDeadline task={task}/>}
      {job.received_at&&<p>Принял {job.received_by} · {date(job.received_at,true)} · {job.receipt} · Факт {rub(job.actual)}</p>}
    </section>}
    {eligible&&<div className="flex flex-wrap gap-2">
      {ready&&!job&&<Button size="sm" variant="outline" onClick={()=>open('place')}><Building2/>{labels.place}</Button>}
      {ready&&job&&<Button size="sm" onClick={()=>open('receive')}><PackageCheck/>{labels.receive}</Button>}
      {job&&<Button size="sm" variant="outline" onClick={()=>open('cancel')}>{labels.cancel}</Button>}
    </div>}
    {!!task.contract_history?.length&&<details>
      <HistorySummary count={task.contract_history.length}>Отменённые передачи</HistorySummary>
      {task.contract_history.map(j=><p key={j.id} className="mt-2 text-muted-foreground">{j.supplier_name} · № {j.reference} · {j.model_ref} · {j.canceled_by} · {date(j.canceled_at,true)} · {j.reason}</p>)}
    </details>}
    {action&&<ContractDialog action={action} close={()=>open(null)} task={task} csrf={csrf} refresh={refresh}/>}
  </div>
}
