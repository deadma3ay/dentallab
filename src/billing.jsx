import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useMutation, useQuery } from './api'
import { DocumentPaper } from './document-preview'
import { Choice, Empty, Field, Heading, Problem, Result, billingDocLabels, fields, rub } from './ui'

const doctorKey = row => row.doctor_id ?? 'name:'+row.doctor

export function ClinicBillingRule({ clinic, mutation, onSave }) {
  return <form className="space-y-4" onSubmit={event=>{
    event.preventDefault()
    mutation.send('clinic-billing',{id:clinic.id,...fields(event.currentTarget)},onSave)
  }}>
    <Choice label="Как готовить комплект после готовности" name="mode" defaultValue={clinic.billing_mode}
      options={[[ 'manual','Вручную' ],[ 'per_order','На каждый заказ' ],[ 'monthly','За календарный месяц' ]]} />
    <Problem>{mutation.error}</Problem>
    <Button type="submit" disabled={mutation.pending}>Сохранить</Button>
  </form>
}

export function BillingPreparations({ csrf }) {
  const result=useQuery('billing-preparations')
  const [mode,setMode]=useState('per_order')
  const [period,setPeriod]=useState('all')
  const [doctor,setDoctor]=useState('all')
  return <><Heading title="Подготовка документов" back="#/documents" />
    <Result state={result}>{rows=>{
      const periods=[...new Set(rows.filter(row=>row.mode==='monthly').map(row=>row.period))]
      const byPeriod=rows.filter(row=>row.mode===mode&&(mode!=='monthly'||period==='all'||period===row.period))
      const doctors=new Map()
      for (const row of byPeriod) {
        const key=doctorKey(row)
        if (row.doctor&&!doctors.has(key)) doctors.set(key,row.doctor_id?row.doctor+' · '+row.clinic:row.doctor)
      }
      const doctorOptions=[...doctors].sort((a,b)=>a[1].localeCompare(b[1],'ru'))
      const visible=byPeriod.filter(row=>mode!=='monthly'||doctor==='all'||doctor===doctorKey(row))
      const groups=new Map()
      for (const row of visible) {
        const key=row.clinic_id+'-'+row.period
        if (!groups.has(key)) groups.set(key,[])
        groups.get(key).push(row)
      }
      return <>
        <div className="mb-4 grid max-w-3xl gap-3 sm:grid-cols-3">
          <Choice label="Комплекты" value={mode} onValueChange={setMode}
            options={[[ 'per_order','На заказ' ],[ 'monthly','За месяц' ]]} />
          {mode==='monthly'&&<Choice label="Период" value={period} onValueChange={value=>{setPeriod(value);setDoctor('all')}}
            options={[[ 'all','Все месяцы' ],...periods.map(value=>[value,value])]} />}
          {mode==='monthly'&&<Choice label="Врач" value={doctor} onValueChange={setDoctor}
            options={[[ 'all','Все врачи' ],...doctorOptions]} />}
        </div>
        {!visible.length?<section className="panel"><Empty title="Комплектов для подготовки пока нет" /></section>:
          mode==='monthly'?[...groups].map(([key,orders])=><MonthlyGroup key={key+'|'+doctor} rows={orders} csrf={csrf} />):
            <section className="panel"><PreparationTable rows={visible} individual /></section>}
      </>
    }}</Result>
  </>
}

function MonthlyGroup({ rows,csrf }) {
  const [chosen,setChosen]=useState(()=>new Set(rows.slice(0,50).map(row=>row.order_id)))
  const [open,setOpen]=useState(false)
  const selected=rows.filter(row=>chosen.has(row.order_id))
  const {clinic_id:clinic,period}=rows[0]
  function toggle(order,checked) {
    setChosen(current=>{
      const next=new Set(current)
      if (checked&&next.size<50) next.add(order)
      if (!checked) next.delete(order)
      return next
    })
  }
  return <section className="panel mb-4">
    <div className="flex flex-wrap items-center justify-between gap-3 p-4">
      <strong>{rows[0].clinic} · {period}</strong>
      <div className="flex flex-wrap items-center gap-3">
        <span className="text-sm">{selected.length} из {rows.length} · {rub(selected.reduce((total,row)=>total+Number(row.total),0))}</span>
        <Button type="button" disabled={!selected.length} onClick={()=>setOpen(true)}>Предпросмотр комплекта</Button>
      </div>
    </div>
    <PreparationTable rows={rows} selection={chosen} toggle={toggle} />
    <Dialog open={open} onOpenChange={setOpen}>
      {open&&<PeriodPreview csrf={csrf} params={{clinic,period,orders:selected.map(row=>row.order_id).join(',')}} />}
    </Dialog>
  </section>
}

function PeriodPreview({ csrf,params }) {
  const result=useQuery('period-document-preview',params)
  const mutation=useMutation(csrf)
  const [due,setDue]=useState('')
  return <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-[940px]">
    <DialogHeader><DialogTitle>Комплект за {params.period}</DialogTitle>
      <DialogDescription>Счёт, акт и детализация для выбранных заказов.</DialogDescription></DialogHeader>
    <Result state={result}>{draft=><>
      <Tabs defaultValue="invoice">
        <TabsList aria-label="Документы комплекта">{Object.entries(billingDocLabels).map(([kind,label])=><TabsTrigger key={kind} value={kind}>{label}</TabsTrigger>)}</TabsList>
        {Object.entries(billingDocLabels).map(([kind,label])=><TabsContent key={kind} value={kind}>
          <DocumentPaper snapshot={draft.snapshot} total={draft.total} kind={kind} title={label+' за '+params.period} />
        </TabsContent>)}
      </Tabs>
      <form className="space-y-3" onSubmit={event=>{
        event.preventDefault()
        mutation.send('period-document-issue',{...params,pay_due_on:due,preview_hash:draft.preview_hash},response=>{
          window.location.hash='/documents/'+response.id
        })
      }}>
        <Field label="Оплатить до" type="date" value={due} onChange={event=>setDue(event.target.value)} />
        <Problem>{mutation.error}</Problem>
        <DialogFooter><DialogClose asChild><Button type="button" variant="outline">Вернуться</Button></DialogClose>
          <Button type="submit" disabled={mutation.pending}>Выпустить комплект</Button></DialogFooter>
      </form>
    </>}</Result>
  </DialogContent>
}

function PreparationTable({ rows,individual=false,selection,toggle }) {
  return <Table>
    <TableHeader><TableRow>{selection&&<TableHead className="w-10"><span className="sr-only">Включить</span></TableHead>}
      <TableHead>Заказ</TableHead><TableHead>{selection?'Врач':'Клиника'}</TableHead>
      <TableHead>Стоимость работ и позиций</TableHead><TableHead>Действия</TableHead></TableRow></TableHeader>
    <TableBody>{rows.map(row=><TableRow key={row.order_id}>
      {selection&&<TableCell><Checkbox aria-label={'Включить заказ № '+row.number} checked={selection.has(row.order_id)}
        disabled={!selection.has(row.order_id)&&selection.size>=50} onCheckedChange={value=>toggle(row.order_id,value===true)} /></TableCell>}
      <TableCell>№ {row.number} · {row.title}</TableCell><TableCell>{selection?(row.doctor||'—'):row.clinic}</TableCell>
      <TableCell>{rub(row.total)}</TableCell>
      <TableCell>{individual?<Button variant="outline" size="sm" asChild>
        <a href={'#/documents/new?order='+row.order_id+'&prepared=1'}>Открыть комплект</a>
      </Button>:<a className="table-link" href={'#/orders/'+row.order_id}>Открыть заказ</a>}</TableCell>
    </TableRow>)}</TableBody>
  </Table>
}
