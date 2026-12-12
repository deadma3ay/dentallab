import { useState } from 'react'
import { Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { useMutation, useQuery } from './api'
import { ClinicSections } from './clinic-sections'
import { RouteCoordinates } from './routing-inputs'
import { Choice, Empty, Field, Heading, Problem, Result, fields } from './ui'

export function BranchChoice({ clinic, value, onChange }) {
  const result = useQuery(clinic ? 'clinic-branches' : 'session', clinic ? {clinic} : {})
  if (!clinic) return null
  return <Result state={result}>{rows=>Array.isArray(rows)&&rows.length>0&&<Choice required label="Филиал" name="branch"
    value={value?.id??''} options={rows.map(branch=>[branch.id,branch.name+' · '+branch.address])}
    onValueChange={id=>onChange(rows.find(branch=>branch.id===id))} />}</Result>
}

export function ClinicBranches({ id, csrf,owner=true }) {
  const clinics=useQuery('clinics')
  const branches=useQuery('clinic-branches',{clinic:id,all:'1'})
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
      <Heading title="Филиалы" description={clinic.name} back="#/clinics">
        <Button onClick={()=>edit({})}><Plus />Добавить филиал</Button>
      </Heading>
      <ClinicSections id={id} current="branches" owner={owner} />
      {!editing&&<Problem>{mutation.error}</Problem>}
      {editing&&<Card className="mb-4 shadow-none">
        <CardHeader><CardTitle>{editing.id?'Редактирование филиала':'Новый филиал'}</CardTitle></CardHeader>
        <CardContent><form key={editing.id??'new'} className="space-y-4" onSubmit={event=>{
          event.preventDefault()
          mutation.send('clinic-branch',{...fields(event.currentTarget),clinic:id,id:editing.id},()=>{
            setEditing(null);branches.refresh()
          })
        }}>
          <div className="form-grid">
            <Field label="Название филиала" name="name" required maxLength={100} defaultValue={editing.name} />
            <Field label="Адрес" name="address" required maxLength={240} defaultValue={editing.address} />
            <Field label="Контакт на точке" name="contact" maxLength={140} defaultValue={editing.contact} />
            <Field label="Телефон" name="phone" type="tel" maxLength={40} defaultValue={editing.phone} />
            <Field label="Открывается" name="opens_at" type="time" defaultValue={editing.opens_at?.slice(0,5)} />
            <Field label="Закрывается" name="closes_at" type="time" defaultValue={editing.closes_at?.slice(0,5)} />
          </div>
          <RouteCoordinates point={{lat:editing.latitude,lon:editing.longitude}} />
          <Field label="Комментарий курьеру" name="courier_note" maxLength={500} defaultValue={editing.courier_note} />
          <Problem>{mutation.error}</Problem>
          <div className="flex gap-2"><Button type="submit" disabled={mutation.pending}>Сохранить</Button>
            <Button type="button" variant="outline" onClick={()=>setEditing(null)}>Отмена</Button></div>
        </form></CardContent>
      </Card>}
      <Result state={branches}>{list=>list.length?<ul className="panel divide-y">{list.map(row=><li key={row.id}
        className="flex flex-wrap items-center justify-between gap-3 p-4">
        <div><p className="font-semibold">{row.name}{!row.active&&<small className="ml-2 text-muted-foreground">В архиве</small>}</p>
          <p className="text-sm text-muted-foreground">{row.address}</p>
          <p className="text-sm text-muted-foreground">{[row.contact,row.phone,
            row.opens_at&&row.opens_at.slice(0,5)+'–'+row.closes_at.slice(0,5)].filter(Boolean).join(' · ')}</p></div>
        <div className="flex gap-2">
          <Button size="sm" variant="outline" onClick={()=>edit(row)}>Редактировать</Button>
          <Button size="sm" variant="ghost" disabled={mutation.pending} onClick={()=>{
            mutation.send('clinic-branch-active',{id:row.id,clinic:id,active:!row.active},branches.refresh)
          }}>{row.active?'В архив':'Восстановить'}</Button>
        </div>
      </li>)}</ul>:<div className="panel"><Empty title="У клиники пока нет филиалов" /></div>}</Result>
    </>
  }}</Result>
}
