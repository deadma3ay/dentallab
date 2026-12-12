import { useState } from 'react'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { Choice, Field, Problem, Result, date } from './ui'

function InviteLink({ link }) {
  const [copied,setCopied]=useState(false)
  return <div className="space-y-2">
    <Field label="Одноразовая ссылка на 24 часа" readOnly value={link} onFocus={event=>event.target.select()} />
    <Button type="button" variant="outline" onClick={async()=>{
      try { await navigator.clipboard.writeText(link);setCopied(true) }
      catch { setCopied(false) }
    }}>{copied?'Скопировано':'Копировать ссылку'}</Button>
  </div>
}

function AccessChoice({doctors,choice,select,confirmed,confirm,label='Доступ к заказам'}) {
  const full=choice==='clinic'
  const options=doctors.filter(item=>item.active).map(item=>[item.id,[item.name,item.specialty].filter(Boolean).join(' · ')])
  options.push(['clinic','Администратор клиники'])
  return <>
    <Choice label={label} value={choice} onValueChange={select} options={options}
      placeholder="Выберите врача или администратора" required/>
    {full?<Label className="items-start rounded-lg border bg-muted/40 p-3 leading-normal">
      <Checkbox checked={confirmed} className="mt-0.5" onCheckedChange={v=>confirm(v===true)}/>
      Разрешаю доступ ко всем заказам и документам клиники
    </Label>:choice?<p className="text-sm text-muted-foreground">Врач увидит только свои наряды и связанные с ними данные.</p>:
      !doctors.some(row=>row.active)&&<p className="text-sm text-muted-foreground">Для личного доступа сначала добавьте врача в карточку клиники.</p>}
  </>
}

function useGrant(initial='') {
  const [choice,choose]=useState(initial)
  const [confirmed,confirm]=useState(false)
  function select(value) {
    confirm(false)
    choose(value)
  }
  return {choice,select,confirmed,confirm,ready:!!choice&&(choice!=='clinic'||confirmed)}
}

function InvitationForm({clinic,csrf,doctors,join=false,onCreate,link,setLink}) {
  const mutation=useMutation(csrf)
  const grant=useGrant()
  const [email,setEmail]=useState('')
  function reset() {
    setLink('')
    mutation.setError('')
    grant.confirm(false)
  }
  return <form className="space-y-3" onSubmit={event=>{
    event.preventDefault()
    if (!grant.ready||mutation.pending||link) return
    const target=join?{clinic:clinic.id,email:email.trim()}:{id:clinic.id}
    mutation.send(join?'clinic-workspace-invite':'invite',{...target,clinic_doctor_id:grant.choice},response=>{
      setLink(location.origin+(join?'/#/join-clinic/':'/#/activate/')+response.token)
      onCreate?.()
    })
  }}>
    <fieldset className="min-w-0 space-y-3" disabled={mutation.pending}>
      {join&&<Field label="Почта аккаунта клиники" name="email" type="email" required maxLength={254}
        value={email} onChange={event=>{reset();setEmail(event.target.value)}} />}
      <AccessChoice doctors={doctors} {...grant} select={value=>{reset();grant.select(value)}} />
    </fieldset>
    {link?<><InviteLink key={link} link={link} />
      <Button type="button" variant="ghost" onClick={()=>{reset();setEmail('');grant.select('')}}>Ещё приглашение</Button></>:
      <Button type="submit" disabled={!grant.ready||mutation.pending||(join&&!email.trim())}>Создать приглашение</Button>}
    <Problem>{mutation.error}</Problem>
  </form>
}

export function ClinicNewInvite({ clinic,csrf }) {
  const doctors=useQuery('clinic-doctors',{clinic:clinic.id,all:'1'})
  const [link,setLink]=useState('')
  return <DialogContent className="clinic-access max-h-[90svh] overflow-y-auto">
    <DialogHeader><DialogTitle>Приглашение для «{clinic.name}»</DialogTitle>
      <DialogDescription>Для первой регистрации. Если сотрудник уже в Dental, откройте «Подключённые кабинеты».</DialogDescription>
    </DialogHeader>
    <Result state={doctors}>{rows=><InvitationForm clinic={clinic} csrf={csrf} doctors={rows} link={link} setLink={setLink}/>}</Result>
  </DialogContent>
}

function MemberAction({clinic,member,doctors,csrf,mode,cancel,reload}) {
  const mutation=useMutation(csrf)
  const revoke=mode==='revoke'
  const restore=mode==='restore'
  const current=member.clinic_doctor_id||'clinic'
  const grant=useGrant(mode==='profile'&&(current==='clinic'||doctors.some(d=>d.active&&d.id===current))?current:'')
  const ready=revoke||(grant.ready&&(restore||grant.choice!==current))
  return <form className="w-full space-y-3 py-1" onSubmit={event=>{
    event.preventDefault()
    if (!ready||mutation.pending||mutation.error) return
    const data={clinic:clinic.id,id:member.id,version:member.version}
    if (!revoke) data.clinic_doctor_id=grant.choice
    mutation.send('clinic-workspace-'+mode,data,reload)
  }}>
    {revoke?<p className="rounded-lg border bg-muted/40 p-3 text-sm">Сотрудник потеряет доступ к «{clinic.name}» в этой лаборатории. Другие кабинеты и история нарядов сохранятся.</p>:
      <AccessChoice doctors={doctors} {...grant} label={restore?'Новый доступ сотрудника':'Доступ сотрудника'}/>}
    <Problem>{mutation.error}</Problem>
    <div className="flex flex-wrap gap-2">
      {mutation.error?<Button type="button" size="sm" onClick={reload}>Обновить список</Button>:
        <Button type="submit" size="sm" variant={revoke?'destructive':'default'} disabled={mutation.pending||!ready}>
          {revoke?'Подтвердить отзыв':restore?'Подтвердить восстановление':'Сохранить'}
        </Button>}
      <Button type="button" variant="ghost" size="sm" disabled={mutation.pending} onClick={cancel}>Отмена</Button>
    </div>
  </form>
}

export function ClinicMemberships({ clinic,csrf }) {
  const result=useQuery('clinic-workspace-members',{id:clinic.id})
  const doctors=useQuery('clinic-doctors',{clinic:clinic.id,all:'1'})
  const mutation=useMutation(csrf)
  const [link,setLink]=useState('')
  const [editing,setEditing]=useState(null)
  const [notice,setNotice]=useState('')
  function scope(id) {
    if (!id) return 'Администратор клиники'
    const doctor=doctors.data?.find(row=>row.id===id)
    return doctor?.active===false?doctor.name+' · в архиве':doctor?.name??'Врач'
  }
  function reload() {
    setEditing(null)
    setLink('')
    result.refresh()
    doctors.refresh()
  }
  function edit(member,mode) {
    setNotice('')
    setEditing({id:member.id,mode})
  }
  return <DialogContent className="clinic-access max-h-[90svh] overflow-y-auto sm:max-w-xl">
    <DialogHeader><DialogTitle>Подключённые кабинеты</DialogTitle>
      <DialogDescription>Для сотрудников «{clinic.name}», у которых уже есть учётная запись клиники в Dental.</DialogDescription>
    </DialogHeader>
    {!editing&&<Result state={doctors}>{rows=><InvitationForm clinic={clinic} csrf={csrf} doctors={rows} join
      onCreate={()=>{setNotice('');result.refresh()}} link={link} setLink={setLink}/>}</Result>}
    {notice&&<p role="status" className="rounded-lg border bg-muted p-3 text-sm">{notice}</p>}
    <Result state={result}>{data=><>
      {data.members.length>0&&<section aria-label="Подключённые сотрудники" className="space-y-2">
        <h2 className="text-sm font-semibold">Подключённые сотрудники</h2>
        <ul className="divide-y rounded-lg border px-3">{data.members.map(member=><li key={member.id} className="flex min-w-0 flex-wrap items-center justify-between gap-2 py-3">
          <div className="min-w-0 text-sm [overflow-wrap:anywhere]">{member.name}<div className="text-muted-foreground">{member.email}</div>
            <div className="text-muted-foreground">{member.disabled_at?'Доступ отозван':scope(member.clinic_doctor_id)}</div></div>
          {!editing&&<div className="flex flex-wrap gap-2">
            {member.disabled_at?<Button size="sm" variant="outline" disabled={!doctors.data} onClick={()=>edit(member,'restore')}>Восстановить доступ</Button>:<>
              <Button size="sm" variant="outline" disabled={!doctors.data} onClick={()=>edit(member,'profile')}>Изменить доступ</Button>
              <Button size="sm" variant="outline" disabled={!doctors.data} onClick={()=>edit(member,'revoke')}>Отозвать доступ</Button>
            </>}
          </div>}
          {editing?.id===member.id&&doctors.data&&<MemberAction member={member} clinic={clinic} doctors={doctors.data} csrf={csrf}
            mode={editing.mode} cancel={()=>setEditing(null)} reload={reload}/>}
        </li>)}</ul>
      </section>}
      {data.pending.length>0&&!editing&&<section aria-label="Приглашения" className="space-y-2">
        <h2 className="text-sm font-semibold">Приглашения</h2>
        <ul className="divide-y rounded-lg border px-3">{data.pending.map(invite=><li key={invite.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
          <div className="min-w-0 text-sm [overflow-wrap:anywhere]">{invite.email||'Первая регистрация'} · {scope(invite.clinic_doctor_id)}
            <div className="text-muted-foreground">До {date(invite.expires_at,true)}</div></div>
          <Button size="sm" variant="outline" disabled={mutation.pending} onClick={()=>
            mutation.send('clinic-workspace-invite-revoke',{clinic:clinic.id,id:invite.id,kind:invite.kind},()=>{
              setNotice('Приглашение отменено. Ссылка больше не действует.');reload()
            })}>Отменить приглашение</Button>
        </li>)}</ul>
      </section>}
    </>}</Result>
    <Problem>{mutation.error}</Problem>
  </DialogContent>
}

export function ClinicWorkspaceJoin({ token,session,refresh }) {
  const result=useQuery('workspace-invite',{token},0,session.csrf)
  const mutation=useMutation(session.csrf)
  return <main className="mx-auto max-w-lg p-5"><Card className="shadow-none">
    <CardHeader><CardTitle>Приглашение в кабинет клиники</CardTitle>
      <CardDescription>{session.user.email}</CardDescription>
    </CardHeader>
    <CardContent className="space-y-3">
      <Result state={result}>{target=><>
        <p>Лаборатория {target.lab_name} приглашает вас в кабинет «{target.clinic_name}».</p>
        <p className="text-sm text-muted-foreground">{target.clinic_doctor_id?'Доступ врача к своим заказам.':'Администратор клиники. Доступ ко всем заказам и документам.'}</p>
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
