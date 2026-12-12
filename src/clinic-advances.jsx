import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { clinicPath } from './clinic-sections'
import { Choice, Empty, Field, Heading, Problem, Result, date, fields, rub } from './ui'

const route='#/finance/advances'
const names={allocate:'Зачёт аванса',release:'Снятие зачёта',refund:'Возврат аванса'}

export function ClinicAdvances({ params, csrf, financeOnly=false }) {
  const clinics=useQuery('finance-clinics')
  const clinic=params.get('clinic')??''
  const page=Math.max(1,Number(params.get('page'))||1)
  return <>
    <Heading title="Авансы клиник" description="Поступления до выставления счёта, зачёт и возврат авансов"
      back={clinic&&!financeOnly?clinicPath(clinic,'finance'):'#/finance'} />
    <Result state={clinics}>{rows=>rows.length?
      <form className="panel mb-4 flex flex-wrap items-end gap-3 p-4" onSubmit={event=>{
        event.preventDefault()
        window.location.hash=route+'?'+new URLSearchParams(fields(event.currentTarget))
      }}>
        <Choice label="Клиника" name="clinic" defaultValue={clinic||undefined} required options={rows.map(row=>[row.id,row.name])} />
        <Button type="submit" variant="outline">Показать авансы</Button>
      </form>:<Empty title="Добавьте клинику для учёта авансов" />}</Result>
    {clinic&&<AdvanceRegister clinic={clinic} page={page} csrf={csrf} />}
  </>
}

function AdvanceRegister({ clinic,page,csrf }) {
  const result=useQuery('clinic-advances',{clinic,page})
  const [dialog,setDialog]=useState(null)
  const pageLink=value=>route+'?'+new URLSearchParams({clinic,page:value})
  const saved=()=>{setDialog(null);result.refresh()}
  return <>
    <Result state={result}>{data=><>
      <Card className="mb-4 shadow-none">
        <CardContent className="flex flex-wrap items-center justify-between gap-3">
          <div><p className="text-sm text-muted-foreground">Незачтённый остаток</p>
            <p className="text-xl font-semibold">{rub(data.available)}</p></div>
          <Button onClick={()=>setDialog({kind:'receive'})}>Учесть аванс</Button>
        </CardContent>
      </Card>
      {data.rows.length?<section className="panel">
        <Table aria-label="Авансы клиники" className="min-w-[590px]">
          <TableHeader><TableRow><TableHead>Поступление</TableHead><TableHead>Дата</TableHead>
            <TableHead className="text-right">Получено</TableHead><TableHead className="text-right">Доступно</TableHead>
            <TableHead className="text-right">Действия</TableHead>
          </TableRow></TableHeader>
          <TableBody>{data.rows.map(row=><TableRow key={row.id}>
            <TableCell><Button variant="link" className="h-auto p-0" onClick={()=>setDialog({kind:'history',row})}>{row.reference}</Button></TableCell>
            <TableCell>{date(row.created_at)}</TableCell>
            <TableCell className="text-right">{rub(row.amount)}</TableCell>
            <TableCell className="text-right">{rub(row.available)}</TableCell>
            <TableCell className="text-right">{row.available>0&&<Button size="sm" variant="outline"
              onClick={()=>setDialog({kind:'refund',row})}>Учесть возврат</Button>}</TableCell>
          </TableRow>)}</TableBody>
        </Table>
      </section>:<Empty title="Авансов на этой странице нет" />}
      {(page>1||page*25<data.count)&&<nav className="mt-4 flex gap-2" aria-label="Страницы авансов">
        {page>1&&<Button asChild variant="outline"><a href={pageLink(page-1)}>Назад</a></Button>}
        {page*25<data.count&&<Button asChild variant="outline"><a href={pageLink(page+1)}>Далее</a></Button>}
      </nav>}
    </>}</Result>
    <Dialog open={dialog!==null} onOpenChange={open=>{if (!open) setDialog(null)}}>
      {dialog?.kind==='receive'&&<AdvanceForm csrf={csrf} action="advance-receive" title="Полученный аванс"
        description="Зарегистрируйте поступивший платёж клиники." args={{clinic}} reference onSave={saved} />}
      {dialog?.kind==='refund'&&<AdvanceForm csrf={csrf} action="advance-refund" title="Возврат аванса"
        description={'Платёж '+dialog.row.reference+' · доступно '+rub(dialog.row.available)}
        args={{clinic,advance:dialog.row.id}} reference reason onSave={saved} />}
      {dialog?.kind==='history'&&<AdvanceHistory clinic={clinic} row={dialog.row} />}
    </Dialog>
  </>
}

function AdvanceHistory({ clinic,row }) {
  const result=useQuery('advance-moves',{clinic,id:row.id})
  return <DialogContent className="max-h-[85svh] overflow-y-auto sm:max-w-lg">
    <DialogHeader><DialogTitle>Аванс {row.reference}</DialogTitle>
      <DialogDescription>Поступило {rub(row.amount)} · доступно {rub(row.available)}</DialogDescription></DialogHeader>
    <Result state={result}>{moves=>moves.length?<ul className="divide-y text-sm">
      {moves.map(move=><li key={move.id} className="flex justify-between gap-3 py-2">
        <div><p>{names[move.kind]} {move.invoice_id?
          <a className="table-link" href={'#/documents/'+move.invoice_id}>№ {move.invoice_number}</a>:move.reference}</p>
          <p className="text-muted-foreground">{date(move.created_at)}{move.reason&&' · '+move.reason}</p></div>
        <strong>{rub(move.amount)}</strong>
      </li>)}
    </ul>:<p className="text-sm text-muted-foreground">Аванс пока не использован.</p>}</Result>
  </DialogContent>
}

function AdvanceForm({ csrf,action,title,description,args,reference=false,reason=false,options,balance,onSave }) {
  const mutation=useMutation(csrf)
  const [choice,setChoice]=useState('')
  const selected=options?.find(row=>row.id===choice)
  const limit=selected&&Math.min(Number(selected.available),balance)
  return <DialogContent>
    <DialogHeader><DialogTitle>{title}</DialogTitle><DialogDescription>{description}</DialogDescription></DialogHeader>
    {options?.length===0?<p className="text-sm text-muted-foreground">У клиники нет авансов, доступных для зачёта.</p>:
      <form className="space-y-4" onSubmit={event=>{
        event.preventDefault()
        mutation.send(action,{...args,...fields(event.currentTarget)},onSave)
      }}>
        {options&&<Choice label="Аванс" name="advance" required value={choice} onValueChange={setChoice}
          options={options.map(row=>[row.id,row.reference+' · '+rub(row.available)])} />}
        <Field key={choice} label="Сумма, ₽" name="amount" required inputMode="decimal"
          defaultValue={limit?(limit/100).toFixed(2):undefined} />
        {reference&&<Field label={reason?'Номер платежа возврата':'Номер платежа'} name="reference" maxLength={100} required />}
        {reason&&<Field label="Основание" name="reason" maxLength={400} required />}
        <Problem>{mutation.error}</Problem>
        <DialogFooter><Button type="submit" disabled={mutation.pending}>Сохранить</Button></DialogFooter>
      </form>}
  </DialogContent>
}

function AllocateAdvance({ invoice,balance,csrf,onSave }) {
  const options=useQuery('advance-options',{id:invoice})
  if (options.data) return <AdvanceForm csrf={csrf} action="advance-allocate" title="Зачесть аванс"
    description={'Остаток к оплате '+rub(balance)} args={{invoice}} options={options.data} balance={balance} onSave={onSave} />
  return <DialogContent><DialogHeader><DialogTitle>Зачесть аванс</DialogTitle>
    <DialogDescription>Доступные авансы клиники</DialogDescription></DialogHeader>
    <Result state={options}>{()=>null}</Result>
  </DialogContent>
}

export function InvoiceAdvances({ invoice,balance,csrf,refresh,editable }) {
  const [dialog,setDialog]=useState(null)
  const movements=invoice.advance_moves??[]
  const allocations=new Map()
  for (const move of movements) {
    const available=(allocations.get(move.advance_id)?.available??0)+Number(move.delta)
    allocations.set(move.advance_id,{id:move.advance_id,reference:move.reference,available})
  }
  const saved=()=>{setDialog(null);refresh()}
  return <>
    {editable&&balance>0&&<Button variant="outline" className="mb-2" onClick={()=>setDialog({kind:'allocate'})}>
      Зачесть аванс
    </Button>}
    {movements.length>0&&<ul className="divide-y border-t text-sm">
      {movements.map(move=><li key={move.id} className="flex justify-between gap-3 py-2">
        <div><p>{names[move.kind]} {move.reference} · {date(move.created_at)}</p>
          {move.reason&&<p className="text-muted-foreground">{move.reason}</p>}</div>
        <strong>{rub(move.delta)}</strong>
      </li>)}
    </ul>}
    {editable&&[...allocations.values()].filter(row=>row.available>0).map(row=>
      <Button key={row.id} variant="link" className="h-auto px-0 py-2"
        onClick={()=>setDialog({kind:'release',row})}>Снять зачёт аванса {row.reference}</Button>)}
    <Dialog open={dialog!==null} onOpenChange={open=>{if (!open) setDialog(null)}}>
      {dialog?.kind==='allocate'&&<AllocateAdvance invoice={invoice.id} balance={balance} csrf={csrf} onSave={saved} />}
      {dialog?.kind==='release'&&<AdvanceForm csrf={csrf} action="advance-release" title="Снять зачёт аванса"
        description={'Платёж '+dialog.row.reference+' · зачтено '+rub(dialog.row.available)}
        args={{invoice:invoice.id,advance:dialog.row.id}} reason onSave={saved} />}
    </Dialog>
  </>
}
