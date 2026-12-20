import { useState } from 'react'
import { Archive, ArchiveRestore, Pencil, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery, useRegisterQuery } from './api'
import { ClinicSections } from './clinic-sections'
import { RegisterTools } from './register-tools'
import { workerMatch } from './worker-search'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, date, fields, statusLabels } from './ui'

export function DoctorChoice({ clinic,onChange,initial,initialName='',onName,onMode }) {
  const doctors=useQuery(clinic?'clinic-doctors':null,clinic?{clinic}:{})
  const [selected,setSelected]=useState(initial||'none')
  if (!clinic) return null
  return <Result state={doctors}>{rows=>rows.length?
    <div className="space-y-2">
      <Choice label="Врач" value={selected} onValueChange={value=>{
        setSelected(value)
        onMode?.(value==='manual')
        onChange?.(value==='manual'||value==='none'?'':value)
      }} options={[
        ['none','Не указан'],...rows.map(row=>[row.id,[row.name,row.specialty].filter(Boolean).join(' · ')]),
        ['manual','Указать вручную'],
      ]} />
      {selected==='manual'?<Field label="ФИО врача" name="doctor" defaultValue={initialName} onChange={e=>onName?.(e.target.value)} maxLength={100} required />:
        selected!=='none'&&<input type="hidden" name="doctor_id" value={selected} />}
    </div>:<Field label="Врач" name="doctor" defaultValue={initialName} onChange={e=>onName?.(e.target.value)} maxLength={100} />}</Result>
}

function DoctorReview({ clinic,row,csrf,owner,done }) {
  const review=useQuery('clinic-doctor-review',{clinic:clinic.id,id:row.id})
  const mutation=useMutation(csrf)
  const [work,setWork]=useState(false)
  const [access,setAccess]=useState(false)
  const archive=row.active
  const action=archive?'Отправить в архив':'Восстановить врача'
  function reload() {
    setAccess(false)
    setWork(false)
    mutation.setError('')
    review.refresh()
  }
  return <DialogContent className="doctor-review max-h-[90svh] overflow-y-auto sm:max-w-xl">
    <DialogHeader><DialogTitle>{archive?'Архив врача':'Восстановление врача'}</DialogTitle>
      <DialogDescription className="break-words">{clinic.name} · {review.data?.doctor.name||row.name}</DialogDescription>
    </DialogHeader>
    <Result state={review}>{data=>{
      if (archive!==data.doctor.active) return <><Problem>Статус врача уже изменён.</Problem><Button onClick={done}>Обновить список</Button></>
      const blocked=data.owner_required&&!owner
      return <>
        <section className="space-y-2 text-sm" aria-label="Незавершённые наряды">
          <h3 className="font-semibold">Незавершённые наряды · {data.open_count}</h3>
          <p className="text-muted-foreground">История и привязка нарядов к врачу сохранятся. {archive?'Для новых нарядов врача выбрать будет нельзя.':'Врача снова можно будет выбрать в новом наряде.'}</p>
          {data.orders.length>0&&<div className="divide-y rounded-lg border px-3">{data.orders.map(order=>
            <a key={order.id} href={'#/orders/'+order.id} className="flex min-h-11 flex-wrap items-center justify-between gap-2 py-2 hover:underline">
              <span className="font-semibold text-primary">Наряд № {order.number}</span>
              <span>{statusLabels[order.status]} · до {date(order.due_on)}</span>
            </a>)}</div>}
          {data.open_count>data.orders.length&&<a className="block text-primary hover:underline" href={'#/orders?doctor_id='+row.id+'&status=active'}>Все незавершённые наряды</a>}
        </section>
        <section className="space-y-2 border-t pt-4 text-sm" aria-label="Персональный доступ">
          <h3 className="font-semibold">Личные кабинеты · {data.account_count}</h3>
          {data.accounts.map(account=><div key={account.id} className="break-words">{account.name}
            <span className="block text-muted-foreground [overflow-wrap:anywhere]">{account.email}</span></div>)}
          <p>Действующие приглашения · {data.invitations}</p>
          {data.owner_required&&<p className="text-muted-foreground">{archive?
            'Доступ к кабинету этого врача приостановится. Его неиспользованные приглашения перестанут действовать.':
            'Указанные сотрудники снова получат доступ к кабинету врача. Старые приглашения останутся недействительными.'} Другие кабинеты не изменятся.</p>}
        </section>
        {blocked?<p role="status" className="rounded-lg border bg-muted p-3 text-sm">У врача есть персональный доступ или приглашения. Завершить проверку может только владелец лаборатории.</p>:
          <div className="space-y-3">
            {archive&&data.open_count>0&&<Label className="items-start leading-normal"><Checkbox className="mt-0.5" checked={work} onCheckedChange={v=>setWork(v===true)}/>Проверил незавершённые наряды</Label>}
            {data.owner_required&&<Label className="items-start leading-normal"><Checkbox className="mt-0.5" checked={access} onCheckedChange={v=>setAccess(v===true)}/>
              {archive?'Подтверждаю приостановку доступа и отмену приглашений':'Подтверждаю возобновление персонального доступа'}</Label>}
          </div>}
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <DialogClose asChild><Button disabled={mutation.pending} variant="outline">{blocked?'Закрыть':'Отмена'}</Button></DialogClose>
          {!blocked&&(mutation.error?<Button onClick={reload}>Проверить заново</Button>:
            <Button disabled={mutation.pending||(archive&&data.open_count>0&&!work)||(data.owner_required&&!access)}
              onClick={()=>mutation.send('clinic-doctor-active',{clinic:clinic.id,id:row.id,active:!archive,version:data.version,
                review_work:work,review_access:access},done)}>{action}</Button>)}
        </DialogFooter>
      </>
    }}</Result>
  </DialogContent>
}

export function ClinicDoctors({ id,csrf,owner=true }) {
  const clinics=useQuery('clinics')
  const doctors=useRegisterQuery('clinic-doctors',{clinic:id,all:'1'})
  const [query,search]=useState('')
  const [status,setStatus]=useState('all')
  const match=workerMatch(query)
  const visible=(doctors.data||[]).filter(row=>
    (status==='all'||(status==='active')===row.active)&&
    (!query.trim()||match([row.name,row.specialty].join(' '))))
  const mutation=useMutation(csrf)
  const [editing,setEditing]=useState(null)
  const [review,setReview]=useState(null)
  function edit(row) {
    mutation.setError('')
    setEditing(row)
  }
  return <Result state={clinics}>{rows=>{
    const clinic=rows.find(row=>row.id===id)
    if (!clinic) return <Empty title="Клиника не найдена" />
    return <>
      <Heading title="Врачи" description={clinic.name} back="#/clinics">
        <ClinicSections id={id} current="doctors" owner={owner} />
      </Heading>
      {!editing&&<Problem>{mutation.error}</Problem>}
      <section className="panel clinic-directory doctor-directory" data-register="">
        <RegisterTools label="Найти врача" placeholder="ФИО или специальность" query={query} onSearch={search}
          values={{status}} onApply={next=>setStatus(next.status)}
          groups={[{key:'status',label:'Статус',options:[['all','Все'],['active','Действующие'],['archived','В архиве']]}]}
          columns={<span data-register-columns="" className="empty:hidden"/>}>
          <Button className="register-create" onClick={()=>edit({})}><Plus />Добавить врача</Button>
        </RegisterTools>
        <Result state={doctors}>{list=>visible.length?<Table className="register-table" aria-label="Врачи клиники">
          <TableHeader><TableRow><TableHead>Врач</TableHead><TableHead>Специальность</TableHead>
            <TableHead>Заказы</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
          <TableBody>{visible.map(row=><TableRow key={row.id}>
            <TableCell>{row.name}{!row.active&&<small className="block text-muted-foreground">В архиве</small>}</TableCell>
            <TableCell>{row.specialty||'—'}</TableCell>
            <TableCell><a className="table-link" href={'#/orders?doctor_id='+row.id}>Заказы врача</a></TableCell>
            <TableCell className="text-right"><Actions label={'Действия: '+row.name} disabled={mutation.pending} items={[
              {text:'Редактировать',icon:Pencil,onSelect:()=>edit(row)},
              {text:row.active?'В архив':'Восстановить',icon:row.active?Archive:ArchiveRestore,onSelect:()=>setReview(row)},
            ]} /></TableCell>
          </TableRow>)}</TableBody>
        </Table>:<Empty title={list.length?'Врачи не найдены':'У клиники пока нет врачей'} />}</Result>
      </section>
      <Dialog open={Boolean(review)} onOpenChange={open=>{if(!open)setReview(null)}}>
        {review&&<DoctorReview clinic={clinic} row={review} csrf={csrf} owner={owner} done={()=>{setReview(null);doctors.refresh()}}/>}
      </Dialog>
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
