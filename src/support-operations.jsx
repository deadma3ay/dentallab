import { RefreshCw } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { TableToolbar, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useQuery } from './api'
import { Choice, Empty, Field, Heading, Result, date, fields, rub } from './ui'

const route='#/support-desk/operations'
const tabs={overview:'Сводка',labs:'Лаборатории',audit:'Журнал'}
const states={pilot:'Пилот',trial:'Пробный период',active:'Активна',grace:'Льготный период',expired:'Истекла'}
const subscriptionEvents={payment:'Оплата подтверждена',renewal_failed:'Продление не удалось',renewal_stopped:'Продление отменено'}
const auditActions={grant:'Выдан доступ',revoke:'Отозван доступ',queue:'Открыта очередь обращений',read:'Открыто обращение',
  photo:'Открыто вложение обращения',reply:'Отправлен ответ',close:'Закрыто обращение',reopen:'Повторно открыто обращение',
  operations_overview:'Открыта сводка',operations_labs:'Открыт реестр лабораторий',operations_audit:'Открыт журнал'}
const queueNames={purchase_mail:'Письма поставщикам',purchase_inbox:'Входящие счета',routing:'Маршрутизация',
  bot_replies:'Ответы ботов',support:'Обращения в поддержку'}
const integrationNames={routing:'Яндекс Маршрутизация',cad:'ClamAV для CAD-файлов',telegram:'Telegram',max:'MAX',
  purchase_mail:'Отправка закупок',purchase_inbox:'Почта закупок IMAPS',cloudpayments:'CloudPayments'}
const configuration={configured:'Настройки найдены',unavailable:'Требует проверки',missing:'Не подключено'}

export function SupportOperations({ params }) {
  const selected=params.get('view')
  const tab=Object.hasOwn(tabs,selected)?selected:'overview'
  return <>
    <Heading title="Кабинет оператора" back="#/support-desk">
      <Button variant="outline" asChild><a href="#/support-desk">Обращения</a></Button>
    </Heading>
    <Tabs value={tab} onValueChange={value=>{window.location.hash=route+'?'+new URLSearchParams({view:value})}} className="gap-4">
      <TabsList aria-label="Разделы кабинета оператора">
        {Object.entries(tabs).map(([key,title])=><TabsTrigger key={key} value={key}>{title}</TabsTrigger>)}
      </TabsList>
      <TabsContent value="overview"><Overview /></TabsContent>
      <TabsContent value="labs"><Labs params={params} /></TabsContent>
      <TabsContent value="audit"><Audit params={params} /></TabsContent>
    </Tabs>
  </>
}

function Refresh({ refresh }) {
  return <Button variant="outline" onClick={refresh}><RefreshCw />Обновить</Button>
}

function Overview() {
  const result=useQuery('support-operations')
  return <Result state={result}>{data=><div className="space-y-4">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <p className="text-sm text-muted-foreground">Данные на {date(data.as_of,true)}</p>
      <Refresh refresh={result.refresh} />
    </div>
    <Card className="shadow-none">
      <CardHeader><CardTitle>Подписки лабораторий</CardTitle></CardHeader>
      <CardContent className="space-y-3">
        <dl className="grid grid-cols-2 gap-3 md:grid-cols-5">
          {Object.entries(states).map(([key,label])=><div key={key}>
            <dt className="text-sm text-muted-foreground">{label}</dt>
            <dd className="text-xl font-semibold">{data.subscriptions[key]??0}</dd>
          </div>)}
        </dl>
        <p className="text-sm text-muted-foreground">{data.plan.price===null?'Цена тарифа не задана':rub(data.plan.price)+' за '+data.plan.billing_days+' дн.'}
          {' · Пробный период '+data.plan.trial_days+' дн. · Льготный период '+data.plan.grace_days+' дн.'}</p>
      </CardContent>
    </Card>
    <section className="panel" aria-label="Очереди">
      <TableToolbar><h2 className="font-semibold">Очереди</h2></TableToolbar>
      <Table className="min-w-[670px]" aria-label="Очереди">
        <TableHeader><TableRow><TableHead>Очередь</TableHead><TableHead>Ожидают</TableHead><TableHead>В работе</TableHead>
          <TableHead>Ошибки за 7 дней</TableHead><TableHead>Требуют проверки</TableHead><TableHead>Самая ранняя заявка</TableHead>
        </TableRow></TableHeader>
        <TableBody>{data.queues.map(row=><TableRow key={row.queue}>
          <TableCell>{queueNames[row.queue]}</TableCell><TableCell>{row.pending}</TableCell><TableCell>{row.processing}</TableCell>
          <TableCell>{row.failed}</TableCell><TableCell>{row.review}</TableCell><TableCell>{row.oldest?date(row.oldest,true):'—'}</TableCell>
        </TableRow>)}</TableBody>
      </Table>
    </section>
    <Card className="shadow-none">
      <CardHeader><CardTitle>Интеграции</CardTitle></CardHeader>
      <CardContent>
        <p className="mb-2 text-sm text-muted-foreground">Статус настроек на сервере. Обмен с провайдерами проверяется при приёмке.</p>
        <dl className="grid gap-x-6 md:grid-cols-2">
          {Object.entries(data.integrations).map(([key,state])=><div key={key} className="flex items-center justify-between gap-2 border-b py-2">
            <dt>{integrationNames[key]}</dt><dd><Badge variant="outline">{configuration[state]}</Badge></dd>
          </div>)}
        </dl>
      </CardContent>
    </Card>
  </div>}</Result>
}

function Pages({ page,more,params }) {
  if (page===1&&!more) return null
  const link=next=>route+'?'+new URLSearchParams({...params,page:next})
  return <nav className="flex gap-2 border-t p-4" aria-label="Страницы">
    {page>1&&<Button variant="outline" asChild><a href={link(page-1)}>Предыдущая</a></Button>}
    {more&&<Button variant="outline" asChild><a href={link(page+1)}>Следующая</a></Button>}
  </nav>
}

function Labs({ params }) {
  const q=params.get('q')??''
  const state=params.get('state')??''
  const page=Math.min(10000,Math.max(1,Number(params.get('page'))||1))
  const result=useQuery('support-operations-labs',{q,state,page})
  return <section className="panel" aria-label="Лаборатории и подписки">
    <form className="flex flex-wrap items-end gap-3 p-4" key={q+'-'+state} onSubmit={event=>{
      event.preventDefault()
      const values=fields(event.currentTarget)
      window.location.hash=route+'?'+new URLSearchParams({view:'labs',q:values.q,state:values.state==='all'?'':values.state})
    }}>
      <Field label="Название лаборатории" name="q" maxLength={160} defaultValue={q} />
      <Choice label="Статус подписки" name="state" defaultValue={state||'all'} options={[['all','Все'],...Object.entries(states)]} />
      <Button type="submit" variant="outline">Показать</Button>
    </form>
    <Result state={result}>{data=><>
      {data.rows.length?<Table className="min-w-[720px]" aria-label="Лаборатории">
        <TableHeader><TableRow><TableHead>Лаборатория</TableHead><TableHead>Подписка</TableHead><TableHead>Пробный период до</TableHead>
          <TableHead>Оплачено до</TableHead><TableHead>Льготный период до</TableHead><TableHead>Последнее событие</TableHead>
        </TableRow></TableHeader>
        <TableBody>{data.rows.map(lab=><TableRow key={lab.id}>
          <TableCell className="font-medium">{lab.name}</TableCell><TableCell><Badge variant="outline">{states[lab.state]}</Badge></TableCell>
          <TableCell>{lab.trial_until?date(lab.trial_until,true):'—'}</TableCell>
          <TableCell>{lab.paid_until?date(lab.paid_until,true):'—'}</TableCell>
          <TableCell>{lab.grace_until?date(lab.grace_until,true):'—'}</TableCell>
          <TableCell>{lab.last_event?<>{subscriptionEvents[lab.last_event]}
            <p className="text-xs text-muted-foreground">{date(lab.last_event_at,true)}</p></>:'—'}</TableCell>
        </TableRow>)}</TableBody>
      </Table>:<Empty title="Лаборатории не найдены" />}
      <Pages page={page} more={data.more} params={{view:'labs',q,state}} />
    </>}</Result>
  </section>
}

function Audit({ params }) {
  const page=Math.min(10000,Math.max(1,Number(params.get('page'))||1))
  const result=useQuery('support-operations-audit',{page})
  return <section className="panel" aria-label="Журнал действий операторов">
    <TableToolbar><h2 className="font-semibold">Журнал действий операторов</h2><Refresh refresh={result.refresh}/></TableToolbar>
    <Result state={result}>{data=><>
      <Table className="min-w-[560px]" aria-label="Журнал действий операторов">
        <TableHeader><TableRow><TableHead>Время</TableHead><TableHead>Оператор</TableHead><TableHead>Действие</TableHead>
          <TableHead>Обращение</TableHead></TableRow></TableHeader>
        <TableBody>{data.rows.map(row=><TableRow key={row.id}>
          <TableCell>{date(row.occurred_at,true)}</TableCell><TableCell>{row.operator}</TableCell>
          <TableCell>{auditActions[row.action]}</TableCell>
          <TableCell>{row.ticket_id?<a className="table-link" href={'#/support-desk/'+row.ticket_id}>Открыть</a>:'—'}</TableCell>
        </TableRow>)}</TableBody>
      </Table>
      <Pages page={page} more={data.more} params={{view:'audit'}} />
    </>}</Result>
  </section>
}
