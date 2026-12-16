import { useState } from 'react'
import { Ban, CircleCheck, Percent, ShieldCheck, UserPlus, Wallet } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useRegisterQuery } from './api'
import { LocalRegister } from './register-tools'
import { percentText } from './journal-amounts'
import { WaitRules } from './order-waits'
import { Actions, Choice, Empty, Field, Heading, Problem, Result, date, fields, staffRoleLabels } from './ui'

const invitationRoles=['administrator','dispatcher','controller','accountant','storekeeper','purchaser'].map(role=>[role,staffRoleLabels[role]])

const financialRights=[
  ['issue','Выпуск счетов','По одному наряду или по начислениям за месяц.'],
  ['correction','Корректировка начислений','Изменение суммы наряда в сводном счёте отдельной записью.'],
  ['refund','Возвраты','Регистрация возврата оплаты по счёту и остатка аванса.'],
  ['reversal','Сторно','Отмена ошибочного поступления, зачёта или переноса оплаты.'],
]

function FinanceRights({person,change,mutation,close}) {
  const [rights,setRights]=useState(()=>Object.fromEntries(financialRights.map(([key])=>[key,person[key]])))
  return <Dialog open onOpenChange={open=>{if(!open&&!mutation.pending)close()}}>
    <DialogContent className="max-h-[92svh] overflow-y-auto">
      <DialogHeader>
        <DialogTitle>Права бухгалтера</DialogTitle>
        <DialogDescription className="break-all">{person.name} · {person.email}</DialogDescription>
      </DialogHeader>
      <p className="text-sm text-muted-foreground">Учёт поступлений и сверка доступны по роли. Выберите дополнительные действия.</p>
      <div className="divide-y rounded-lg border px-4">
        {financialRights.map(([key,title,description])=><Label key={key} className="flex cursor-pointer items-start gap-3 py-3 leading-normal">
          <Checkbox className="mt-0.5" aria-label={title} checked={rights[key]} disabled={mutation.pending}
            onCheckedChange={value=>setRights(prev=>({...prev,[key]:value===true}))}/>
          <span>{title}<span className="block font-normal text-muted-foreground">{description}</span></span>
        </Label>)}
      </div>
      <Problem>{mutation.error}</Problem>
      <DialogFooter>
        <Button variant="outline" disabled={mutation.pending} onClick={close}>Отмена</Button>
        <Button disabled={mutation.pending||financialRights.every(([key])=>rights[key]===person[key])}
          onClick={()=>change('staff-finance-access',{id:person.id,finance_version:person.finance_version,...rights})}>Сохранить права</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
}

export function Staff({ csrf }) {
  const mutation=useMutation(csrf)
  const [link,setLink]=useState(null)
  const [grant,setGrant]=useState(null)
  const [receiver,setReceiver]=useState(null)
  const [discounter,setDiscounter]=useState(null)
  const [accountant,setAccountant]=useState(null)
  const result=useRegisterQuery('staff',{},30000,null,!!grant||mutation.pending)
  function change(action,data) {
    mutation.send(action,data,response=>{
      setLink(response.token?{url:location.origin+'/#/activate/'+response.token,email:data.email.toLowerCase()}:null)
      setGrant(null)
      setReceiver(null)
      setDiscounter(null)
      setAccountant(null)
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
      <p className="text-sm text-muted-foreground">Диспетчер согласует адреса и окна визитов, назначает смены и публикует рейсы. Доступа к финансам и файлам нарядов у него нет.</p>
      <p className="text-sm text-muted-foreground">Контролёр видит изделия на проверке и их исходники. Он может подтвердить качество или вернуть изделие на доработку. Цены и расчёты скрыты.</p>
      <form className="flex flex-wrap items-end gap-3" onSubmit={event=>{
        event.preventDefault()
        change('invite-staff',fields(event.currentTarget))
      }}>
        <Choice label="Роль" name="role" options={invitationRoles} required />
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
          <div><p>{invite.email}</p><p className="text-sm text-muted-foreground">{staffRoleLabels[invite.role]} · До {date(invite.expires_at,true)}</p></div>
          <Button size="sm" variant="outline" disabled={mutation.pending}
            onClick={()=>change('staff-invite-revoke',{id:invite.id})}>Отозвать приглашение</Button>
        </li>)}</ul>
      </section>}
      <section className="panel" aria-label="Учётные записи" data-register="">
        <h2 className="px-5 pt-3 font-semibold">Учётные записи</h2>
        <LocalRegister rows={data.accounts} label="Найти сотрудника" placeholder="Имя, почта или роль"
          searchText={person=>[person.name,person.email,staffRoleLabels[person.role]]}
          groups={[
            {key:'role',label:'Роль сотрудника',select:true,options:[['all','Все'],...Object.entries(staffRoleLabels).filter(([role])=>data.accounts.some(p=>p.role===role))]},
            {key:'access',label:'Доступ',options:[['all','Все'],['enabled','Активен'],['disabled','Приостановлен']]},
          ]}
          matches={(person,{role,access})=>(role==='all'||person.role===role)&&(access==='all'||(access==='disabled')===!!person.disabled_at)}
          empty={<Empty title="Сотрудники ещё не подключились" />}>
          {accounts=><Table className="register-table min-w-[530px]" aria-label="Сотрудники">
          <TableHeader><TableRow><TableHead>Имя</TableHead><TableHead>Почта</TableHead><TableHead>Роль</TableHead><TableHead>Доступ</TableHead>
            <TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
          <TableBody>{accounts.map(person=>{
            const assigned=data.accounts.filter(row=>row.account_id===person.account_id).map(row=>row.role)
            const available=Object.entries(staffRoleLabels).filter(([role])=>role!=='owner'&&!assigned.includes(role))
            const actions=[
              person.finance_version&&{text:'Права бухгалтера',icon:ShieldCheck,onSelect:()=>{mutation.setError('');setAccountant(person)}},
              person.receipt_revision!=null&&{text:person.receipt_enabled?'Отозвать приём оплат':'Разрешить приём оплат',
                icon:Wallet,onSelect:()=>{mutation.setError('');setReceiver(person)}},
              person.discount_revision!=null&&{text:'Лимит скидки',icon:Percent,onSelect:()=>{mutation.setError('');setDiscounter(person)}},
              person.id===person.account_id&&!person.disabled_at&&available.length>0&&grant!==person.id&&
                {text:'Добавить роль',icon:UserPlus,onSelect:()=>setGrant(person.id)},
              person.role!=='owner'&&{text:person.disabled_at?'Восстановить доступ':'Приостановить доступ',
                icon:person.disabled_at?CircleCheck:Ban,danger:!person.disabled_at,
                onSelect:()=>change('staff-access',{id:person.id,enabled:Boolean(person.disabled_at)})},
            ].filter(Boolean)
            return <TableRow key={person.id}>
            <TableCell>{person.name}</TableCell><TableCell>{person.email}</TableCell><TableCell>{staffRoleLabels[person.role]}</TableCell>
            <TableCell><Badge variant="outline">{person.disabled_at?'Приостановлен':'Активен'}</Badge>
              {person.receipt_enabled&&<span className="mt-1 block text-xs font-medium text-primary">Приём оплат</span>}
              {!!person.max_discount&&<span className="mt-1 block text-xs font-medium text-primary">Скидка до {percentText(person.max_discount)}</span>}
              {person.finance_version&&<span className="mt-1 block text-xs font-medium text-primary">
                {financialRights.filter(([key])=>person[key]).map(([,label])=>label).join(' · ')||'Без дополнительных прав'}
              </span>}
            </TableCell>
            <TableCell className="text-right">
              {actions.length>0&&<Actions label={'Действия · '+person.name+' · '+staffRoleLabels[person.role]}
                disabled={mutation.pending} items={actions}/>}
              {grant===person.id&&<form className="mt-2 grid gap-2 text-left" onSubmit={event=>{
                event.preventDefault()
                change('staff-role-add',{id:person.id,...fields(event.currentTarget)})
              }}>
                <Choice label="Дополнительная роль" name="role" options={available} required />
                <div className="flex justify-end gap-2">
                  <Button type="button" variant="ghost" size="sm" onClick={()=>setGrant(null)}>Отмена</Button>
                  <Button type="submit" size="sm" disabled={mutation.pending}>Назначить</Button>
                </div>
              </form>}
            </TableCell>
          </TableRow>})}</TableBody>
        </Table>}</LocalRegister>
      </section>
      {data.wait_rules&&<WaitRules rules={data.wait_rules} accounts={data.accounts} csrf={csrf} refresh={result.refresh}/>}
    </>}</Result>
    {accountant&&<FinanceRights person={accountant} mutation={mutation} change={change}
      close={()=>{setAccountant(null);mutation.setError('');result.refresh()}}/>}
    <Dialog open={!!discounter} onOpenChange={open=>{if(!open&&!mutation.pending){setDiscounter(null);mutation.setError('');result.refresh()}}}>
      {discounter&&<DialogContent>
        <DialogHeader>
          <DialogTitle>Скидки по нарядам</DialogTitle>
          <DialogDescription>{discounter.name} · {discounter.email}</DialogDescription>
        </DialogHeader>
        <form className="space-y-4" onSubmit={event=>{
          event.preventDefault()
          change('staff-discount-access',{id:discounter.id,revision:discounter.discount_revision,...fields(event.currentTarget)})
        }}>
          <p className="text-sm">Сотрудник сможет увеличить скидку на общий прайс до указанного процента. В каждом наряде нужно указать причину. Специальные тарифы, надбавки и приём оплат остаются без изменений.</p>
          <Field label="Максимальная скидка, %" name="limit" inputMode="decimal" required defaultValue={discounter.max_discount/100||''} />
          <Problem>{mutation.error}</Problem>
          <DialogFooter>
            {!!discounter.max_discount&&<Button type="button" variant="outline" disabled={mutation.pending}
              onClick={()=>change('staff-discount-access',{id:discounter.id,revision:discounter.discount_revision,limit:0})}>Отозвать право</Button>}
            <Button type="submit" disabled={mutation.pending}>Сохранить лимит</Button>
          </DialogFooter>
        </form>
      </DialogContent>}
    </Dialog>
    <Dialog open={!!receiver} onOpenChange={open=>{if(!open&&!mutation.pending){setReceiver(null);mutation.setError('');result.refresh()}}}>
      {receiver&&<DialogContent>
        <DialogHeader>
          <DialogTitle>{receiver.receipt_enabled?'Отозвать право принимать оплаты?':'Разрешить приём оплат по нарядам?'}</DialogTitle>
          <DialogDescription>{receiver.name} · {receiver.email} · Администратор</DialogDescription>
        </DialogHeader>
        <p className="text-sm">{receiver.receipt_enabled?
          'Сотрудник больше не сможет записать оплату, даже если уже открыл форму. Проведённые платежи сохранятся.':
          'В журнале, списке «Наряды» и карточке сотрудник увидит остаток по нарядам журнала и сможет записать оплату в пределах долга. Авансы, возвраты и финансовые отчёты останутся недоступны. Лимит скидки задаётся отдельно.'}</p>
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <Button variant="outline" disabled={mutation.pending} onClick={()=>{setReceiver(null);mutation.setError('');result.refresh()}}>Отмена</Button>
          <Button disabled={mutation.pending} onClick={()=>change('staff-receipt-access',
            {id:receiver.id,revision:receiver.receipt_revision,enabled:!receiver.receipt_enabled})}>
            {receiver.receipt_enabled?'Отозвать право':'Разрешить'}</Button>
        </DialogFooter>
      </DialogContent>}
    </Dialog>
  </>
}
