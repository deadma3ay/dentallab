import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, date, fields } from './ui'

const accessOptions=doctors=>[['clinic','Все заказы клиники'],...doctors.filter(doctor=>doctor.active).map(doctor=>[doctor.id,doctor.name])]

function InviteLink({ link }) {
  const [copied,setCopied]=useState(false)
  return <div className="space-y-2">
    <Field label="Одноразовая ссылка на 24 часа" readOnly value={link} onFocus={event=>event.target.select()} />
    <Button variant="outline" onClick={async()=>{
      try { await navigator.clipboard.writeText(link);setCopied(true) }
      catch { setCopied(false) }
    }}>{copied?'Скопировано':'Копировать ссылку'}</Button>
  </div>
}

export function ClinicNewInvite({ clinic,csrf }) {
  const doctors=useQuery('clinic-doctors',{clinic:clinic.id,all:'1'})
  const mutation=useMutation(csrf)
  const [link,setLink]=useState('')
  return <DialogContent>
    <DialogHeader><DialogTitle>Приглашение для «{clinic.name}»</DialogTitle>
      <DialogDescription>Для врача выберите его карточку. Врач увидит только назначенные ему заказы.</DialogDescription>
    </DialogHeader>
    <Result state={doctors}>{rows=><form className="space-y-3" onSubmit={event=>{
      event.preventDefault()
      mutation.send('invite',{id:clinic.id,...fields(event.currentTarget)},response=>setLink(location.origin+'/#/activate/'+response.token))
    }}>
      <Choice label="Доступ к заказам" name="clinic_doctor_id" defaultValue="clinic" options={accessOptions(rows)} onValueChange={()=>setLink('')} />
      <Button type="submit" disabled={mutation.pending}>Создать приглашение</Button>
    </form>}</Result>
    {link&&<InviteLink key={link} link={link} />}
    <Problem>{mutation.error}</Problem>
  </DialogContent>
}

export function ClinicMemberships({ clinic,csrf }) {
  const result=useQuery('clinic-workspace-members',{id:clinic.id})
  const doctors=useQuery('clinic-doctors',{clinic:clinic.id,all:'1'})
  const mutation=useMutation(csrf)
  const [link,setLink]=useState('')
  const [editing,setEditing]=useState(null)
  function doctorName(id) {
    const doctor=doctors.data?.find(row=>row.id===id)
    return doctor?.active===false?doctor.name+' · в архиве, доступ приостановлен':doctor?.name??'Врач'
  }
  return <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-lg">
    <DialogHeader><DialogTitle>Подключённые кабинеты</DialogTitle>
      <DialogDescription>Пригласите сотрудника «{clinic.name}», у которого уже есть учётная запись клиники в Dental.</DialogDescription>
    </DialogHeader>
    <Result state={doctors}>{rows=><form className="space-y-3" onSubmit={event=>{
      event.preventDefault()
      mutation.send('clinic-workspace-invite',{clinic:clinic.id,...fields(event.currentTarget)},response=>{
        setLink(location.origin+'/#/join-clinic/'+response.token);result.refresh()
      })
    }}>
      <Field label="Почта аккаунта клиники" name="email" type="email" required maxLength={254} />
      <Choice label="Доступ к заказам" name="clinic_doctor_id" defaultValue="clinic" options={accessOptions(rows)} onValueChange={()=>setLink('')} />
      <Button type="submit" disabled={mutation.pending}>Создать приглашение</Button>
    </form>}</Result>
    {link&&<InviteLink key={link} link={link} />}
    <Problem>{mutation.error}</Problem>
    <Result state={result}>{data=><>
      {data.members.length>0&&<section aria-label="Подключённые сотрудники" className="space-y-2">
        <h2 className="text-sm font-semibold">Подключённые сотрудники</h2>
        <ul className="divide-y rounded-lg border px-3">{data.members.map(member=><li key={member.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
          <div className="text-sm">{member.name}<div className="text-muted-foreground">{member.email}</div>
            <div className="text-muted-foreground">{member.clinic_doctor_id?doctorName(member.clinic_doctor_id):'Все заказы клиники'}</div></div>
          {member.disabled_at?<span className="text-sm text-muted-foreground">Доступ отозван</span>:
            <div className="flex flex-wrap gap-2">
              <Button size="sm" variant="outline" disabled={mutation.pending||!doctors.data} onClick={()=>setEditing(member.id)}>Изменить доступ</Button>
              {member.linked&&<Button size="sm" variant="outline" disabled={mutation.pending} onClick={()=>
                mutation.send('clinic-workspace-revoke',{clinic:clinic.id,id:member.id},result.refresh)}>Отозвать доступ</Button>}
            </div>}
          {editing===member.id&&doctors.data&&<form className="w-full space-y-3" onSubmit={event=>{
            event.preventDefault()
            mutation.send('clinic-workspace-profile',{clinic:clinic.id,id:member.id,...fields(event.currentTarget)},()=>{
              setEditing(null);result.refresh()
            })
          }}>
            <Choice label="Доступ сотрудника" name="clinic_doctor_id" required
              defaultValue={member.clinic_doctor_id||'clinic'} options={accessOptions(doctors.data)} />
            <div className="flex gap-2">
              <Button size="sm" type="submit" disabled={mutation.pending}>Сохранить</Button>
              <Button size="sm" type="button" variant="ghost" onClick={()=>setEditing(null)}>Отмена</Button>
            </div>
          </form>}
        </li>)}</ul>
      </section>}
      {data.pending.length>0&&<section aria-label="Приглашения" className="space-y-2">
        <h2 className="text-sm font-semibold">Приглашения</h2>
        <ul className="divide-y rounded-lg border px-3">{data.pending.map(invite=><li key={invite.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
          <div className="text-sm">{invite.email}<div className="text-muted-foreground">До {date(invite.expires_at,true)}
            {invite.clinic_doctor_id&&' · '+doctorName(invite.clinic_doctor_id)}</div></div>
          <Button size="sm" variant="outline" disabled={mutation.pending} onClick={()=>
            mutation.send('clinic-workspace-invite-revoke',{clinic:clinic.id,id:invite.id},()=>{setLink('');result.refresh()})}>
            Отменить приглашение</Button>
        </li>)}</ul>
      </section>}
    </>}</Result>
  </DialogContent>
}

export function ClinicWorkspaceJoin({ token,session,refresh }) {
  const result=useQuery('workspace-invite',{token})
  const mutation=useMutation(session.csrf)
  return <main className="mx-auto max-w-lg p-5"><Card className="shadow-none">
    <CardHeader><CardTitle>Приглашение в кабинет клиники</CardTitle>
      <CardDescription>{session.user.email}</CardDescription>
    </CardHeader>
    <CardContent className="space-y-3">
      <Result state={result}>{target=><>
        <p>Лаборатория {target.lab_name} приглашает вас в кабинет «{target.clinic_name}».</p>
        {target.clinic_doctor_id&&<p className="text-sm text-muted-foreground">Доступ врача к своим заказам.</p>}
        <Button disabled={mutation.pending} onClick={()=>mutation.send('workspace-accept',{token},async()=>{
          window.history.replaceState(null,'','/#/orders')
          await refresh()
        })}>Принять приглашение</Button>
      </>}</Result>
      <Problem>{mutation.error}</Problem>
      <div className="flex flex-wrap gap-2">
        <Button variant="outline" asChild><a href="#/">Вернуться в кабинет</a></Button>
        <Button variant="ghost" disabled={mutation.pending}
          onClick={()=>mutation.send('logout',{},refresh)}>Войти под другой учётной записью</Button>
      </div>
    </CardContent>
  </Card></main>
}
