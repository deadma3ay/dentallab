import { useState } from 'react'
import { History, Split } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { clinicPath } from './clinic-sections'
import { paymentMethods, ReceiptDialog, ReceiptPurpose } from './receipt-allocation'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, date, fields, rub } from './ui'

const route='#/finance/advances'
const names={allocate:'Зачёт аванса',release:'Снятие зачёта',refund:'Возврат остатка'}

export function ClinicAdvances({ params, csrf, financeOnly=false }) {
  const clinics=useQuery('finance-clinics')
  const clinic=params.get('clinic')??''
  const [selection,choose]=useState(clinic)
  const page=Math.max(1,Number(params.get('page'))||1)
  return <>
    <Heading title="Платежи и авансы" description="Распределение поступлений между нарядами, зачёт и возврат остатка"
      back={clinic&&!financeOnly?clinicPath(clinic,'finance'):'#/finance'} />
    <Result state={clinics}>{rows=>rows.length?
      <form className="panel mb-4 flex flex-wrap items-end gap-3 p-4" onSubmit={event=>{
        event.preventDefault()
        window.location.hash=route+'?'+new URLSearchParams(fields(event.currentTarget))
      }}>
        <Choice label="Клиника" name="clinic" value={selection||undefined} onValueChange={choose} required options={rows.map(row=>[row.id,row.name])} />
        <Button type="submit" variant="outline">Показать платежи</Button>
      </form>:<Empty title="Добавьте клинику для учёта авансов" />}</Result>
    {clinic&&clinic===selection&&<AdvanceRegister clinic={clinic} clinicName={clinics.data?.find(c=>c.id===clinic)?.name} page={page} csrf={csrf} owner={!financeOnly} />}
  </>
}

function AdvanceRegister({ clinic,clinicName,page,csrf,owner }) {
  const result=useQuery('clinic-advances',{clinic,page})
  const [dialog,setDialog]=useState(null)
  const access=result.data?.finance_access
  const pageLink=value=>route+'?'+new URLSearchParams({clinic,page:value})
  const saved=()=>{setDialog(null);result.refresh()}
  return <>
    <Result state={result}>{data=><>
      <Card className="mb-4 shadow-none">
        <CardContent className="flex flex-wrap items-center justify-between gap-3">
          <div><p className="text-sm text-muted-foreground">Незачтённый остаток</p>
            <p className="text-xl font-semibold">{rub(data.available)}</p></div>
          <Button onClick={()=>setDialog({kind:'receive'})}>Учесть платёж</Button>
        </CardContent>
      </Card>
      {data.rows.length?<section className="panel">
        <Table aria-label="Поступления клиники" className="min-w-[650px]">
          <TableHeader><TableRow><TableHead>Поступление</TableHead><TableHead>Дата</TableHead>
            <TableHead className="text-right">Получено</TableHead><TableHead className="text-right">Доступно</TableHead>
            <TableHead className="text-right">Действия</TableHead>
          </TableRow></TableHeader>
          <TableBody>{data.rows.map(row=><TableRow key={row.id}>
            <TableCell><Button data-row-link="" type="button" variant="link" className="h-auto p-0" onClick={()=>setDialog({kind:'history',row})}>{row.reference}</Button>
              <p className="text-xs text-muted-foreground">{row.voided_at?'Сторнировано':row.opening?'Начальный остаток':row.origin_invoice?'Перенос оплаты':paymentMethods[row.method]||'Аванс'}</p>
            </TableCell>
            <TableCell>{date(row.received_on||row.created_at)}</TableCell>
            <TableCell className="text-right">{rub(row.amount)}</TableCell>
            <TableCell className="text-right">{rub(row.available)}</TableCell>
            <TableCell className="text-right">
              <Actions label={'Действия поступления '+row.reference} items={[
                ...(row.available>0?[{text:'Распределить',icon:Split,onSelect:()=>setDialog({kind:'allocate',row})}]:[]),
                {text:'История',icon:History,onSelect:()=>setDialog({kind:'history',row})},
              ]}/>
            </TableCell>
          </TableRow>)}</TableBody>
        </Table>
      </section>:<Empty title="Поступлений на этой странице нет" />}
      {(page>1||page*25<data.count)&&<nav className="mt-4 flex gap-2" aria-label="Страницы авансов">
        {page>1&&<Button asChild variant="outline"><a href={pageLink(page-1)}>Назад</a></Button>}
        {page*25<data.count&&<Button asChild variant="outline"><a href={pageLink(page+1)}>Далее</a></Button>}
      </nav>}
    </>}</Result>
    <Dialog open={dialog!==null} onOpenChange={open=>{if (!open) setDialog(null)}}>
      {['receive','allocate'].includes(dialog?.kind)&&<ReceiptDialog csrf={csrf} clinic={clinic} clinicName={clinicName} credit={dialog.row} onSave={saved} />}
      {dialog?.kind==='refund'&&<AdvanceForm csrf={csrf} action="advance-refund" title="Возврат аванса"
        description={'Платёж '+dialog.row.reference+' · доступно '+rub(dialog.row.available)}
        args={{clinic,advance:dialog.row.id,finance_version:access?.version}} reference reason onSave={saved} />}
      {dialog?.kind==='history'&&<AdvanceHistory clinic={clinic} row={dialog.row} canReverse={owner||access?.reversal} canRefund={owner||access?.refund} setDialog={setDialog} />}
      {dialog?.kind==='reverse'&&<ReverseReceipt financeVersion={access?.version} clinic={clinic} row={dialog.row} move={dialog.move} csrf={csrf} onSave={saved} />}
    </Dialog>
  </>
}

function ReverseReceipt({ financeVersion,clinic,row,move,csrf,onSave }) {
  const mutation=useMutation(csrf)
  return <DialogContent>
    <DialogHeader><DialogTitle>{move?'Отмена зачёта':'Сторно ошибочного поступления'}</DialogTitle>
      <DialogDescription>{row.reference} от {date(row.received_on||row.created_at)}. {move?
        rub(move.amount)+(move.kind==='opening'?' из начального долга':' по наряду № '+move.order_number)+' вернутся на баланс клиники.':
        'Сумма поступлений уменьшится на '+rub(row.amount)+'. Фактический возврат денег оформляется отдельно.'}</DialogDescription>
    </DialogHeader>
    <form className="space-y-4" onSubmit={event=>{
      event.preventDefault()
      mutation.send(move?'allocation-reverse':'receipt-void',
        {clinic,advance:row.id,finance_version:financeVersion,...(move?{allocation:move.id}:{}),...fields(event.currentTarget)},onSave)
    }}>
      <Field label="Причина сторно" name="reason" required maxLength={400} />
      <Problem>{mutation.error}</Problem>
      <DialogFooter><Button type="submit" disabled={mutation.pending}>Подтвердить сторно</Button></DialogFooter>
    </form>
  </DialogContent>
}

function AdvanceHistory({ clinic,row,canReverse,canRefund,setDialog }) {
  const result=useQuery('advance-moves',{clinic,id:row.id})
  return <DialogContent className="max-h-[85svh] overflow-y-auto sm:max-w-lg">
    <DialogHeader><DialogTitle>Платёж {row.reference}</DialogTitle>
      <DialogDescription>{date(row.received_on||row.created_at)} · {row.opening?'Начальный остаток':row.origin_invoice?'Перенос оплаты':paymentMethods[row.method]||'Аванс'} · {rub(row.amount)} · доступно {rub(row.available)}</DialogDescription></DialogHeader>
    {row.origin_invoice&&<a className="table-link text-sm" href={'#/documents/'+row.origin_invoice}>Открыть отменённый счёт</a>}
    {row.note&&<p className="text-sm">{row.note}</p>}
    <ReceiptPurpose value={row.payment_purpose} history/>
    {row.voided_at&&<p className="text-sm">Сторнировано {date(row.voided_at)} · {row.void_reason}</p>}
    <Result state={result}>{moves=>moves.length?<ul className="divide-y text-sm">
      {moves.map(move=><li key={move.id} className="flex justify-between gap-3 py-2">
        <div><p>{move.kind==='order'?'Наряд № '+move.order_number+' · '+move.item:move.kind==='opening'?move.item:names[move.kind]} {move.invoice_id?
          <a className="table-link" href={'#/documents/'+move.invoice_id}>Счёт № {move.invoice_number}</a>:move.reference}</p>
          <p className="text-muted-foreground">{date(move.created_at)}{move.reversed_at&&' · отменён '+date(move.reversed_at)}{move.reason&&' · '+move.reason}</p>
          {canReverse&&['order','opening'].includes(move.kind)&&!move.reversed_at&&<Button className="px-0" variant="link" size="sm"
            onClick={()=>setDialog({kind:'reverse',row,move})}>Отменить зачёт</Button>}</div>
        <strong>{rub(move.amount)}</strong>
      </li>)}
    </ul>:<p className="text-sm text-muted-foreground">Распределений нет.</p>}</Result>
    {row.available>0&&<DialogFooter>
      {canReverse&&!row.opening&&!row.origin_invoice&&Number(row.available)===Number(row.amount)&&<Button variant="outline" onClick={()=>setDialog({kind:'reverse',row})}>Сторнировать</Button>}
      {canRefund&&<Button variant="outline" onClick={()=>setDialog({kind:'refund',row})}>Учесть возврат</Button>}
    </DialogFooter>}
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
  const assigned=invoice.order_allocations??[]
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
    {assigned.length>0&&<ul className="divide-y border-t text-sm">
      {assigned.map(x=><li key={x.id} className="flex justify-between gap-3 py-2">
        <div>Зачёт платежа {x.reference} · {date(x.created_at)}<p className="text-muted-foreground">{x.item}</p></div>
        <strong>{rub(x.amount)}</strong>
      </li>)}
    </ul>}
    {movements.length>0&&<ul className="divide-y border-t text-sm">
      {movements.map(move=><li key={move.id} className="flex justify-between gap-3 py-2">
        <div><p>{names[move.kind]} {move.reference} · {date(move.created_at)}</p>
          {move.reason&&<p className="text-muted-foreground">{move.reason}</p>}</div>
        <strong>{rub(move.delta)}</strong>
      </li>)}
    </ul>}
    {editable&&(!invoice.finance_access||invoice.finance_access.reversal)&&[...allocations.values()].filter(row=>row.available>0).map(row=>
      <Button key={row.id} variant="link" className="h-auto px-0 py-2"
        onClick={()=>setDialog({kind:'release',row})}>Снять зачёт аванса {row.reference}</Button>)}
    <Dialog open={dialog!==null} onOpenChange={open=>{if (!open) setDialog(null)}}>
      {dialog?.kind==='allocate'&&<AllocateAdvance invoice={invoice.id} balance={balance} csrf={csrf} onSave={saved} />}
      {dialog?.kind==='release'&&<AdvanceForm csrf={csrf} action="advance-release" title="Снять зачёт аванса"
        description={'Платёж '+dialog.row.reference+' · зачтено '+rub(dialog.row.available)}
        args={{invoice:invoice.id,advance:dialog.row.id,finance_version:invoice.finance_access?.version}} reason onSave={saved} />}
    </Dialog>
  </>
}
