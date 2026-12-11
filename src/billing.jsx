import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useQuery } from './api'
import { Choice, Empty, Heading, Problem, Result, fields, rub } from './ui'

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

export function BillingPreparations() {
  const result=useQuery('billing-preparations')
  const [mode,setMode]=useState('per_order')
  const [period,setPeriod]=useState('all')
  return <><Heading title="Подготовка документов" back="#/documents" />
    <Result state={result}>{rows=>{
      const periods=[...new Set(rows.filter(row=>row.mode==='monthly').map(row=>row.period))]
      const visible=rows.filter(row=>row.mode===mode&&(mode!=='monthly'||period==='all'||period===row.period))
      const groups=new Map()
      for (const row of visible) {
        const key=row.clinic_id+'-'+row.period
        if (!groups.has(key)) groups.set(key,[])
        groups.get(key).push(row)
      }
      return <>
        <div className="mb-4 grid max-w-xl gap-3 sm:grid-cols-2">
          <Choice label="Комплекты" value={mode} onValueChange={setMode}
            options={[[ 'per_order','На заказ' ],[ 'monthly','За месяц' ]]} />
          {mode==='monthly'&&<Choice label="Период" value={period} onValueChange={setPeriod}
            options={[[ 'all','Все месяцы' ],...periods.map(value=>[value,value])]} />}
        </div>
        {!visible.length?<section className="panel"><Empty title="Комплектов для подготовки пока нет" /></section>:
          mode==='monthly'?[...groups].map(([key,orders])=><section className="panel mb-4" key={key}>
            <div className="flex flex-wrap justify-between gap-2 p-4"><strong>{orders[0].clinic} · {orders[0].period}</strong>
              <span>{rub(orders.reduce((total,row)=>total+Number(row.total),0))}</span></div>
            <PreparationTable rows={orders} />
          </section>):<section className="panel"><PreparationTable rows={visible} individual /></section>}
      </>
    }}</Result>
  </>
}

function PreparationTable({ rows,individual=false }) {
  return <Table>
    <TableHeader><TableRow><TableHead>Заказ</TableHead><TableHead>Клиника</TableHead>
      <TableHead>Стоимость работ и позиций</TableHead><TableHead>Действия</TableHead></TableRow></TableHeader>
    <TableBody>{rows.map(row=><TableRow key={row.order_id}>
      <TableCell>№ {row.number} · {row.title}</TableCell><TableCell>{row.clinic}</TableCell>
      <TableCell>{rub(row.total)}</TableCell>
      <TableCell>{individual?<Button variant="outline" size="sm" asChild>
        <a href={'#/documents/new?order='+row.order_id+'&prepared=1'}>Открыть комплект</a>
      </Button>:<a className="table-link" href={'#/orders/'+row.order_id}>Открыть заказ</a>}</TableCell>
    </TableRow>)}</TableBody>
  </Table>
}
