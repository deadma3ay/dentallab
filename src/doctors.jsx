import { useState } from 'react'
import { Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { ClinicSections } from './clinic-sections'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, fields } from './ui'

export function DoctorChoice({ clinic,onChange,initial }) {
  const doctors=useQuery(clinic?'clinic-doctors':'session',clinic?{clinic}:{})
  const [selected,setSelected]=useState(initial||'none')
  if (!clinic) return null
  return <Result state={doctors}>{rows=>rows.length?
    <div className="space-y-2">
      <Choice label="Врач" value={selected} onValueChange={value=>{
        setSelected(value)
        onChange?.(value==='manual'||value==='none'?'':value)
      }} options={[
        ['none','Не указан'],...rows.map(row=>[row.id,[row.name,row.specialty].filter(Boolean).join(' · ')]),
        ['manual','Указать вручную'],
      ]} />
      {selected==='manual'?<Field label="ФИО врача" name="doctor" maxLength={100} required />:
        selected!=='none'&&<input type="hidden" name="doctor_id" value={selected} />}
    </div>:<Field label="Врач" name="doctor" maxLength={100} />}</Result>
}

export function ClinicDoctors({ id,csrf,owner=true }) {
  const clinics=useQuery('clinics')
  const doctors=useQuery('clinic-doctors',{clinic:id,all:'1'})
  const mutation=useMutation(csrf)
  const [editing,setEditing]=useState(null)
  function edit(row) {
    mutation.setError('')
    setEditing(row)
  }
  return <Result state={clinics}>{rows=>{
    const clinic=rows.find(row=>row.id===id)
    if (!clinic) return <Empty title="Клиника не найдена" />
    return <>
      <Heading title="Врачи" description={clinic.name} back="#/clinics">
        <Button onClick={()=>edit({})}><Plus />Добавить врача</Button>
      </Heading>
      <ClinicSections id={id} current="doctors" owner={owner} />
      {!editing&&<Problem>{mutation.error}</Problem>}
      <section className="panel">
        <Result state={doctors}>{list=>list.length?<Table aria-label="Врачи клиники">
          <TableHeader><TableRow><TableHead>Врач</TableHead><TableHead>Специальность</TableHead>
            <TableHead>Заказы</TableHead><TableHead>Действия</TableHead></TableRow></TableHeader>
          <TableBody>{list.map(row=><TableRow key={row.id}>
            <TableCell>{row.name}{!row.active&&<small className="block text-muted-foreground">В архиве</small>}</TableCell>
            <TableCell>{row.specialty||'—'}</TableCell>
            <TableCell><a className="table-link" href={'#/orders?doctor_id='+row.id}>Заказы врача</a></TableCell>
            <TableCell><Actions label={'Действия: '+row.name} disabled={mutation.pending} items={[
              {text:'Редактировать',onSelect:()=>edit(row)},
              {text:row.active?'В архив':'Восстановить',onSelect:()=>{
                mutation.send('clinic-doctor-active',{clinic:id,id:row.id,active:!row.active},doctors.refresh)
              }},
            ]} /></TableCell>
          </TableRow>)}</TableBody>
        </Table>:<Empty title="У клиники пока нет врачей" />}</Result>
      </section>
      <Dialog open={Boolean(editing)} onOpenChange={open=>{if(!open)setEditing(null)}}>
        {editing&&<DialogContent>
          <DialogHeader><DialogTitle>{editing.id?'Редактирование врача':'Новый врач'}</DialogTitle>
            <DialogDescription>{clinic.name}</DialogDescription></DialogHeader>
          <form className="space-y-4" onSubmit={event=>{
            event.preventDefault()
            mutation.send('clinic-doctor',{...fields(event.currentTarget),clinic:id,id:editing.id},()=>{
              setEditing(null);doctors.refresh()
            })
          }}>
            <Field label="ФИО врача" name="name" required maxLength={100} defaultValue={editing.name} />
            <Field label="Специальность" name="specialty" maxLength={120} defaultValue={editing.specialty} />
            <Problem>{mutation.error}</Problem>
            <DialogFooter><DialogClose asChild><Button type="button" variant="outline">Отмена</Button></DialogClose>
              <Button type="submit" disabled={mutation.pending}>Сохранить</Button></DialogFooter>
          </form>
        </DialogContent>}
      </Dialog>
    </>
  }}</Result>
}
