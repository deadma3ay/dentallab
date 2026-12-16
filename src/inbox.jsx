import { Eye, MessageSquare } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { IncomingScans } from './incoming-scans'
import { useRegisterQuery } from './api'
import { LocalRegister } from './register-tools'
import { clinicPath } from './clinic-sections'
import { ClinicChatPage, ClinicChatThreads } from './clinic-chat'
import { Actions, Empty, Heading, Result, date } from './ui'

export function MessagesWorkspace({ id,user,csrf,params,refreshCount }) {
  if (user.clinic_doctor_id) return <Inbox />
  const general=params.get('view')==='clinic'
  const clinic=params.get('clinic')||user.clinic_id
  if (id==='clinic'&&clinic) return <ClinicChatPage clinic={clinic} user={user} csrf={csrf} refreshCount={refreshCount} />
  const scans=user.journal&&id==='incoming'
  const navigation=<nav className="mb-4 flex flex-wrap gap-2" aria-label="Тип переписки">
    <Button asChild variant={general||scans?'outline':'secondary'}><a href="#/messages">По заказам</a></Button>
    <Button asChild variant={general?'secondary':'outline'}><a href="#/messages?view=clinic">Общие чаты</a></Button>
    {user.journal&&<Button asChild variant={scans?'secondary':'outline'}><a href="#/messages/incoming">Входящие сканы</a></Button>}
  </nav>
  if (scans) return <IncomingScans key={params.toString()} csrf={csrf} params={params} navigation={navigation}/>
  return general?<><Heading title="Сообщения" />{navigation}<ClinicChatThreads user={user} /></>:
    <Inbox navigation={navigation} />
}

export function Inbox({ clinic,navigation }) {
  const result=useRegisterQuery('inbox',{clinic},20000)
  const back=clinic?clinicPath(clinic,'messages')+'&thread=orders':'#/messages'
  return <>
    {!clinic&&<Heading title="Сообщения" description="Последние сообщения по заказам"/>}
    {navigation}
    <section className="panel" aria-label="Переписка" data-register="">
      <Result state={result}>{messages=><LocalRegister rows={messages} label="Найти переписку"
        placeholder="Наряд, клиника, автор или последнее сообщение"
        searchText={row=>['№',row.number,row.title,row.clinic,row.body,row.author]}
        groups={[{key:'author',label:'Автор последнего сообщения',select:true,
          options:[['all','Все'],...Array.from(new Set(messages.map(m=>m.author).filter(Boolean))).sort((a,b)=>a.localeCompare(b,'ru')).map(name=>[name,name])]}]}
        matches={(row,{author})=>author==='all'||author===row.author}
        empty={<Empty icon={MessageSquare} title="Переписки пока нет" message="Напишите первое сообщение в карточке заказа." />}>
        {rows=><Table className="register-table min-w-[590px]" aria-label="Переписка по заказам">
        <TableHeader><TableRow><TableHead>Заказ</TableHead><TableHead>Последнее сообщение</TableHead>
          <TableHead>Дата и время</TableHead><TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
        <TableBody>{rows.map(row=>{
          const href='#/orders/'+row.id+'?tab=chat&from='+encodeURIComponent(back)
          return <TableRow key={row.id}><TableCell>
            <a href={href} className="table-link">№ {row.number} · {row.title}</a>
            <p className="mt-1 text-xs text-muted-foreground">{row.clinic}</p>
          </TableCell><TableCell><p className="max-w-72 truncate">{row.body}</p>
            <p className="mt-1 text-xs text-muted-foreground">{row.author}</p></TableCell>
            <TableCell className="text-xs text-muted-foreground">{date(row.created_at,true)}</TableCell>
            <TableCell className="text-right"><Actions label={'Действия заказа № '+row.number} items={[{text:'Открыть переписку',icon:Eye,href}]} /></TableCell></TableRow>
        })}</TableBody>
      </Table>}</LocalRegister>}</Result>
      {result.data?.length===100&&<p className="px-5 py-2 text-sm text-muted-foreground">Поиск по 100 последним перепискам.</p>}
    </section>
  </>
}
