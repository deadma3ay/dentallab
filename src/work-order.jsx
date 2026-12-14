import { labDay } from './lab-time'
import { createPortal } from 'react-dom'
import { useEffect, useId, useRef, useState } from 'react'
import { Eye, Printer } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Textarea } from '@/components/ui/textarea'
import { useMutation, useQuery } from './api'
import { Field, Heading, Problem, Result, date } from './ui'
import { LabelCode } from './labels'
import { inputLabels } from './samples'

export function WorkOrderPaper({ snapshot, title }) {
  const { seller,client,items,operations }=snapshot
  const metadata=[['Лаборатория',seller.legal_name||seller.name],['Клиника',client.legal_name||client.name],
    ['Филиал',snapshot.branch],['Врач',snapshot.doctor],
    [snapshot.tag||/^DL-[A-F0-9]{12}$/.test(snapshot.case_code)?'Код наряда':'Номер работы в клинике',snapshot.case_code],
    ['Номер работы в клинике',snapshot.clinic_reference],
    ['Главный техник',snapshot.lead_name],
    ['Срок',date(snapshot.due_on)],['От клиники',({digital:'Скан или файл',physical:'Слепок или модель',mixed:'Скан и слепок',none:'Без исходника'})[snapshot.source]],
    ['Приоритет',snapshot.priority==='urgent'?'Срочный':'Обычный']].filter(([,value])=>value)
  return <Card className="print-document w-full shadow-none">
    <CardHeader className="border-b"><CardTitle className="flex items-center justify-between gap-2 text-xl">{title}
      {snapshot.tag&&<LabelCode value={snapshot.tag} />}</CardTitle>
      <p className="text-sm text-muted-foreground">Заказ № {snapshot.order_number} · {snapshot.title}</p>
    </CardHeader>
    <CardContent className="space-y-5">
      <dl className="grid gap-3 text-sm sm:grid-cols-2">{metadata.map(([label,value])=><div key={label}>
        <dt className="text-muted-foreground">{label}</dt><dd className="font-medium [overflow-wrap:anywhere]">{value}</dd>
      </div>)}</dl>
      {snapshot.instructions&&<div className="whitespace-pre-wrap break-words text-sm"><strong>Примечание</strong><p>{snapshot.instructions}</p></div>}
      {snapshot.arches&&<div className="overflow-x-auto text-sm"><strong>Схема FDI</strong>
        <table className="mt-2 w-full table-fixed text-center text-xs">
          <tbody>{snapshot.arches.map((arch,i)=><tr key={i}>{arch.map(cell=><td key={cell.tooth}
            className={'border py-1 '+(cell.selected?'bg-foreground font-bold text-white [print-color-adjust:exact]':'')}>{cell.tooth}</td>)}</tr>)}</tbody>
        </table>
      </div>}
      {snapshot.fittings?.length>0&&<div className="space-y-2 text-sm"><strong>Примерки</strong>
        <Table aria-label="Примерки">
          <TableHeader><TableRow><TableHead>Дата и время</TableHead><TableHead>Изделия и этап</TableHead>
            <TableHead>Передача</TableHead><TableHead>Результат</TableHead></TableRow></TableHeader>
          <TableBody>{snapshot.fittings.map((fit,index)=><TableRow key={index}>
            <TableCell>{date(fit.day)}<br/>{fit.slot}</TableCell><TableCell className="whitespace-normal">{fit.contents}</TableCell>
            <TableCell>{fit.handoff}</TableCell><TableCell>{fit.result}</TableCell>
          </TableRow>)}</TableBody>
        </Table>
      </div>}
      <Table aria-label="Конструкции">
        <TableHeader><TableRow><TableHead>Конструкция</TableHead><TableHead>Зубы FDI</TableHead>
          <TableHead>Материал</TableHead><TableHead>Оттенок</TableHead><TableHead className="text-right">Количество</TableHead>
        </TableRow></TableHeader>
        <TableBody>{items.map((item,index)=><TableRow key={index}>
          <TableCell className="whitespace-normal">{item.name}{item.sku&&<small className="block text-muted-foreground">{item.sku}</small>}
            {item.input_kind&&<small className="block text-muted-foreground">{[inputLabels[item.input_kind],item.no_input_reason].filter(Boolean).join(' · ')}</small>}
            {item.implant_system&&<small className="block break-words">Система импланта · {item.implant_system}</small>}
            {item.work_content&&<small className="block break-words">{item.work_content}</small>}
            {item.technical_note&&<small className="block whitespace-pre-wrap break-words">{item.technical_note}</small>}</TableCell>
          <TableCell>{item.teeth||'—'}</TableCell><TableCell className="whitespace-normal">{item.material||'—'}</TableCell>
          <TableCell>{item.shade||'—'}</TableCell><TableCell className="text-right">{item.quantity} {item.unit}</TableCell>
        </TableRow>)}</TableBody>
      </Table>
      {operations.length>0&&<Table aria-label="Операции заказ-наряда">
        <TableHeader><TableRow><TableHead>Операция</TableHead><TableHead className="text-right">План</TableHead>
          <TableHead className="text-right">Факт</TableHead></TableRow></TableHeader>
        <TableBody>{operations.map((task,index)=><TableRow key={index}>
          <TableCell className="whitespace-normal">{task.name}{task.item_name&&<small className="block text-muted-foreground">
            {[task.item_name,task.teeth,task.assignee].filter(Boolean).join(' · ')}</small>}</TableCell>
          <TableCell className="text-right">{task.planned_minutes==null?'—':task.planned_minutes+' мин.'}</TableCell>
          <TableCell className="text-right">{task.actual_minutes==null?'—':task.actual_minutes+' мин.'}</TableCell>
        </TableRow>)}</TableBody>
      </Table>}
    </CardContent>
  </Card>
}

export function canPrint(row) {
  return ['accepted','modeling','production','quality','ready','transferred','delivered','closed'].includes(row.status)
}

export function PrintButton({row,print,office=false}) {
  if (!canPrint(row)) return null
  return <Button size="icon-sm" type="button" className="journal-icon" variant="outline"
    aria-label={'Напечатать наряд № '+row.number} title="Технический наряд без цен"
    onClick={event=>print({id:row.id,number:row.number,trigger:event.currentTarget,office})}><Printer/></Button>
}

// A working copy uses the same read-only snapshot as batch printing.
// Never issue a numbered document or auto-print on navigation or reload.
export function SinglePrint({request,close}) {
  const result=useQuery(request.office?'document-preview':'journal-batch',request.office
    ?{id:request.id,kind:'work_order',copy:1}
    :{orders:request.id,papers:1})
  const row=request.office?result.data:result.data?.orders.find(r=>r.id===request.id)
  const started=useRef(false)
  useEffect(()=>{
    if (!row?.paper) return
    let disposed=false
    const frame=requestAnimationFrame(async()=>{
      await document.fonts.ready
      if (disposed||started.current||document.hidden) return
      started.current=true
      window.print()
    })
    window.addEventListener('afterprint',close)
    return ()=>{
      disposed=true
      cancelAnimationFrame(frame)
      window.removeEventListener('afterprint',close)
    }
  },[row,close])
  const sheet=row?.paper&&<WorkOrderPaper title={'Технический наряд № '+request.number} snapshot={row.paper}/>
  return <Dialog open onOpenChange={open=>{if(!open)close()}}>
    <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-3xl"
      onCloseAutoFocus={event=>{
        if (!request.trigger.isConnected) return
        event.preventDefault()
        request.trigger.focus({preventScroll:true})
      }}>
      <DialogHeader>
        <DialogTitle>Печать наряда № {request.number}</DialogTitle>
        <DialogDescription>Рабочий экземпляр без цен. Номер и версия документа сохраняются.</DialogDescription>
      </DialogHeader>
      <Result state={result}>{()=>sheet?<>
        <div className="min-w-0 overflow-auto">{sheet}</div>
        {createPortal(<div aria-hidden="true" className="batch-paper single-paper"><article>{sheet}</article></div>,document.body)}
        <Button onClick={()=>window.print()}><Printer/>Распечатать</Button>
      </>:<p role="status">{row?.status==='canceled'?'Наряд отменён.':'Печать доступна после приёмки наряда.'}</p>}</Result>
    </DialogContent>
  </Dialog>
}

function WorkOrderNote({ value,onChange }) {
  const id=useId()
  return <div className="space-y-2"><Label htmlFor={id}>Примечание к заказу-наряду</Label>
    <Textarea id={id} value={value} onChange={event=>onChange(event.target.value)} maxLength={1200} />
  </div>
}

export function IssueWorkOrder({ orderId,csrf,from }) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild><Button type="button" variant="outline"><Eye />Предпросмотр заказ-наряда</Button></DialogTrigger>
    {open&&<WorkOrderDialog orderId={orderId} csrf={csrf} from={from} />}
  </Dialog>
}

function WorkOrderDialog({ orderId,csrf,from }) {
  const preview=useQuery('document-preview',{id:orderId,kind:'work_order'})
  const mutation=useMutation(csrf)
  const [instructions,setInstructions]=useState('')
  return <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-[896px]">
    <DialogHeader><DialogTitle>Перед выпуском заказ-наряда</DialogTitle>
      <DialogDescription>Проверьте конструкции, срок и операции из заказа.</DialogDescription></DialogHeader>
    <Result state={preview}>{data=><>
      <WorkOrderNote value={instructions} onChange={setInstructions} />
      <WorkOrderPaper snapshot={{...data.snapshot,instructions}} title="Заказ-наряд" />
      <Problem>{mutation.error}</Problem>
      <DialogFooter>
        <DialogClose asChild><Button type="button" variant="outline">Закрыть</Button></DialogClose>
        {mutation.error&&<Button variant="outline" onClick={()=>{mutation.setError('');preview.refresh()}}>Обновить предпросмотр</Button>}
        <Button type="button" disabled={mutation.pending} onClick={()=>mutation.send(
          'issue',{id:orderId,kind:'work_order',preview_hash:data.preview_hash,instructions},response=>{
            window.location.hash='/documents/'+response.id+(from?'?from='+encodeURIComponent(from):'')
          })}>Выпустить заказ-наряд</Button>
      </DialogFooter>
    </>}</Result>
  </DialogContent>
}

export function WorkOrderEditor({ current,csrf,back }) {
  const preview=useQuery('document-preview',{id:current.order_id,kind:'work_order'})
  const mutation=useMutation(csrf)
  const [instructions,setInstructions]=useState(current.snapshot.instructions??'')
  const [issued,setIssued]=useState(current.issued_on??labDay(new Date(current.created_at)))
  const full='#/documents/'+current.id+'?from='+encodeURIComponent(back)
  return <>
    <Heading title={'Редактирование заказ-наряда № '+current.number}
      description="Новая редакция сохранит актуальные данные заказа и ваше примечание." back={full} />
    <Result state={preview}>{data=><div className="document-editor-layout">
      <Card className="shadow-none"><CardContent><form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send('document-revise',{id:current.id,revision:current.revision,instructions,issued_on:issued,
          preview_hash:data.preview_hash},()=>{window.location.hash=full})
      }}>
        <Field label="Дата документа" type="date" value={issued} onChange={event=>setIssued(event.target.value)} required />
        <WorkOrderNote value={instructions} onChange={setInstructions} />
        <Problem>{mutation.error}</Problem>
        <div className="flex flex-wrap gap-2">
          {mutation.error&&<Button type="button" variant="outline" onClick={()=>{mutation.setError('');preview.refresh()}}>Обновить данные заказа</Button>}
          <Button type="submit" disabled={mutation.pending}>Сохранить редакцию</Button>
        </div>
      </form></CardContent></Card>
      <aside className="document-preview-panel" aria-label="Предпросмотр">
        <WorkOrderPaper title={'Заказ-наряд № '+current.number+' от '+date(issued)} snapshot={{...data.snapshot,instructions}} />
      </aside>
    </div>}</Result>
  </>
}
