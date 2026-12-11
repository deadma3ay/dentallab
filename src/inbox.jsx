import { Eye, MessageSquare, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useQuery } from './api'
import { clinicPath } from './clinic-sections'
import { Actions, Empty, Heading, Result, date } from './ui'

export function Inbox({ clinic }) {
  const result=useQuery('inbox',{clinic})
  const back=clinic?clinicPath(clinic,'messages'):'#/messages'
  return <>
    {!clinic&&<Heading title="Сообщения" description="Последние сообщения по заказам">
      <Button variant="outline" onClick={result.refresh}><RefreshCw />Обновить</Button>
    </Heading>}
    <section className="panel" aria-label="Переписка">
      <Result state={result}>{rows=>rows.length?<Table className="min-w-[590px]">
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
      </Table>:<Empty icon={MessageSquare} title="Переписки пока нет" message="Напишите первое сообщение в карточке заказа." />}</Result>
    </section>
  </>
}
