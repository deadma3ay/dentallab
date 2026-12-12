import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { Choice, Empty, Field, Heading, Problem, Result, date, fields } from './ui'

const staffRoles={administrator:'Администратор',accountant:'Бухгалтер',storekeeper:'Кладовщик',purchaser:'Закупщик'}

export function Staff({ csrf }) {
  const result=useQuery('staff')
  const mutation=useMutation(csrf)
  const [link,setLink]=useState(null)
  function change(action,data) {
    mutation.send(action,data,response=>{
      setLink(response.token?{url:location.origin+'/#/activate/'+response.token,email:data.email.toLowerCase()}:null)
      result.refresh()
    })
  }
  return <>
    <Heading title="Сотрудники" description="Приглашения и доступ к кабинету лаборатории">
      <Button variant="outline" asChild><a href="#/technicians">Техники</a></Button>
      <Button variant="outline" asChild><a href="#/logistics/couriers">Курьеры</a></Button>
    </Heading>
    <section className="panel mb-4 space-y-3 p-5">
      <h2 className="font-semibold">Пригласить сотрудника</h2>
      <form className="flex flex-wrap items-end gap-3" onSubmit={event=>{
        event.preventDefault()
        change('invite-staff',fields(event.currentTarget))
      }}>
        <Choice label="Роль" name="role" options={Object.entries(staffRoles)} required />
        <Field label="Почта сотрудника" type="email" name="email" required maxLength={254} />
        <Button type="submit" disabled={mutation.pending}>Создать приглашение</Button>
      </form>
      {link&&<div className="max-w-2xl">
        <Field label={'Одноразовая ссылка для '+link.email+' · 24 часа'} readOnly value={link.url}
          onFocus={event=>event.target.select()} />
      </div>}
      <Problem>{mutation.error}</Problem>
    </section>
    <Result state={result}>{data=><>
      {data.invitations.length>0&&<section className="panel mb-4">
        <h2 className="px-5 py-3 font-semibold">Ожидают активации</h2>
        <ul className="divide-y border-t">{data.invitations.map(invite=><li key={invite.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
          <div><p>{invite.email}</p><p className="text-sm text-muted-foreground">{staffRoles[invite.role]} · До {date(invite.expires_at,true)}</p></div>
          <Button size="sm" variant="outline" disabled={mutation.pending}
            onClick={()=>change('staff-invite-revoke',{id:invite.id})}>Отозвать приглашение</Button>
        </li>)}</ul>
      </section>}
      <section className="panel" aria-label="Учётные записи">
        <h2 className="px-5 py-3 font-semibold">Учётные записи</h2>
        {data.accounts.length?<Table className="min-w-[530px]">
          <TableHeader><TableRow><TableHead>Имя</TableHead><TableHead>Почта</TableHead><TableHead>Роль</TableHead><TableHead>Доступ</TableHead>
            <TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
          <TableBody>{data.accounts.map(person=><TableRow key={person.id}>
            <TableCell>{person.name}</TableCell><TableCell>{person.email}</TableCell><TableCell>{staffRoles[person.role]}</TableCell>
            <TableCell><Badge variant="outline">{person.disabled_at?'Приостановлен':'Активен'}</Badge></TableCell>
            <TableCell className="text-right"><Button variant="outline" size="sm" disabled={mutation.pending}
              onClick={()=>change('staff-access',{id:person.id,enabled:Boolean(person.disabled_at)})}>
              {person.disabled_at?'Восстановить доступ':'Приостановить доступ'}</Button></TableCell>
          </TableRow>)}</TableBody>
        </Table>:<Empty title="Сотрудники ещё не подключились" />}
      </section>
    </>}</Result>
  </>
}
