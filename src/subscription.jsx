import { useState } from 'react'
import { Download } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { HeadingStatus } from './heading-status'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery } from './api'
import { Heading, Problem, Result, date, rub } from './ui'

const states={pilot:'Пилотный доступ',trial:'Пробный период',active:'Подписка активна',
  grace:'Льготный период',expired:'Доступ ограничен'}
const events={payment:'Оплата подписки',renewal_failed:'Неуспешная попытка продления',renewal_stopped:'Продление отменено'}

export function Subscription({ csrf, refreshSession }) {
  const result=useQuery('subscription')
  const mutation=useMutation(csrf)
  const [dialog,setDialog]=useState(false)
  return <>
    <Heading title="Подписка лаборатории" back="#/settings"
      besideTitle={result.data&&<HeadingStatus tone={{active:'done',grace:'wait',expired:'cancel'}[result.data.state]}>{states[result.data.state]}</HeadingStatus>}>
      <Button variant="outline" asChild><a href="/api.php?action=lab-export" download><Download />Скачать архив ZIP</a></Button>
      <Button variant="outline" asChild><a href="#/support">Обратиться в поддержку</a></Button>
    </Heading>
    <Result state={result}>{data=>{
      const deadline={trial:data.trial_until,active:data.paid_until,grace:data.grace_until}[data.state]
      return <>
        <Card className="mb-4 shadow-none">
          <CardContent className="space-y-2 text-sm">
            {deadline&&<p>Доступ до {date(deadline,true)}</p>}
            {data.state==='expired'&&<p>Доступны история, документы, экспорт и завершение текущих передач.</p>}
            <p>{data.price===null?'Цена тарифа ещё не установлена.':rub(data.price)+' за '+data.billing_days+' дн.'}</p>
            <p className="text-muted-foreground">Подтверждённые оплаты подписки учитывает оператор Dental.</p>
            {data.renewal_stopped_at&&<p>Продление отменено {date(data.renewal_stopped_at,true)}.</p>}
            {['active','grace'].includes(data.state)&&data.paid_until&&!data.renewal_stopped_at&&
              <Dialog open={dialog} onOpenChange={setDialog}>
                <DialogTrigger asChild><Button variant="outline">Отменить продление</Button></DialogTrigger>
                <DialogContent>
                  <DialogHeader><DialogTitle>Отменить продление подписки</DialogTitle>
                    <DialogDescription>Текущий доступ сохранится до {date(deadline,true)}.</DialogDescription></DialogHeader>
                  <Problem>{mutation.error}</Problem>
                  <DialogFooter>
                    <DialogClose asChild><Button variant="outline">Назад</Button></DialogClose>
                    <Button disabled={mutation.pending} onClick={()=>mutation.send('subscription-stop-renewal',{},async()=>{
                      setDialog(false)
                      result.refresh()
                      await refreshSession()
                    })}>Подтвердить отмену</Button>
                  </DialogFooter>
                </DialogContent>
              </Dialog>}
          </CardContent>
        </Card>
        {data.events.length>0&&<section className="panel" aria-label="История подписки">
          <Table className="min-w-[590px]" aria-label="История подписки">
            <TableHeader><TableRow><TableHead>Событие</TableHead><TableHead>Дата</TableHead><TableHead>Оплачено до</TableHead>
              <TableHead className="text-right">Сумма</TableHead></TableRow></TableHeader>
            <TableBody>{data.events.map(event=><TableRow key={event.kind+'-'+event.reference}>
              <TableCell>{events[event.kind]}{event.kind!=='renewal_stopped'&&
                <p className="text-sm text-muted-foreground">{event.reference}</p>}</TableCell>
              <TableCell>{date(event.created_at,true)}</TableCell>
              <TableCell>{event.paid_until?date(event.paid_until,true):'—'}</TableCell>
              <TableCell className="text-right">{event.amount===null?'—':rub(event.amount)}</TableCell>
            </TableRow>)}</TableBody>
          </Table>
        </section>}
      </>
    }}</Result>
  </>
}

export function SubscriptionNotice({ state,owner }) {
  if (!['expired','grace'].includes(state)) return null
  return <div role="status" className="no-print mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted p-3 text-sm">
    <span>{state==='expired'?'Подписка завершилась. Доступны история и завершение текущих передач.':'Для лаборатории действует льготный период подписки.'}</span>
    {owner&&<Button size="sm" variant="outline" asChild><a href="#/subscription">Подписка лаборатории</a></Button>}
  </div>
}
