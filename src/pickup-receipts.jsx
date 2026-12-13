import { useState } from 'react'
import { ArrowLeft, ArrowRight, MessagesSquare, RefreshCw } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useMutation, useQuery } from './api'
import { Choice, date, Problem, Result } from './ui'

const tabs={review:'Сверить',open:'В работе',history:'История'}
const status={
  pending:'Ожидает отправки',sending:'Отправляется',sent:'Принят сервисом',
  failed:'Не отправлен',unknown:'Ответ не подтверждён',stalled:'Истекло время ожидания',
  received:'Получение подтверждено',informed:'Клиника уведомлена отдельно',
}
const causes={
  connect:'Нет соединения с мессенджером.',obsolete:'Изменились привязка, доступ или данные диалога.',
  disabled:'Настройки канала изменились.',uncertain:'Сервис не подтвердил приём ответа.',
}
const code=row=>row.request_id.slice(0,8).toUpperCase()
const waiting=m=>m<60?m+' мин':Math.floor(m/60)+' ч '+m%60+' мин'

function VerifyReceipt({row,save,pending}) {
  const [decision,setDecision]=useState('')
  const [confirmed,confirm]=useState(false)
  const failed=row.status==='failed'
  return <form className="mt-3 space-y-3 rounded-lg border bg-background p-3" onSubmit={e=>{
    e.preventDefault()
    if (confirmed&&decision) save({request_id:row.request_id,status:row.status,attempt:row.attempt,decision,confirmed})
  }}>
    <p>{causes[row.issue]||'Отправка не завершена.'} Заявка уже создана. Сверьте код с клиникой. Повторной отправки не будет.</p>
    <Choice label="Результат сверки" value={decision} onValueChange={v=>{setDecision(v);confirm(false)}}
      options={[...(!failed?[['received','Клиника получила ответ']]:[]),['informed','Код сообщили отдельно']]}/>
    <Label className="min-h-11 cursor-pointer leading-5">
      <Checkbox checked={confirmed} disabled={!decision||pending} onCheckedChange={v=>confirm(v===true)}/>
      Сверил заявку {code(row)} с клиникой
    </Label>
    <Button className="max-lg:min-h-11" type="submit" disabled={!decision||!confirmed||pending}>Завершить сверку</Button>
  </form>
}

export function PickupReceipts({csrf}) {
  const [open,setOpen]=useState(false)
  const [mode,setMode]=useState('review')
  const [page,setPage]=useState(1)
  const [target,setTarget]=useState('')
  const [notice,setNotice]=useState('')
  const mutation=useMutation(csrf)
  const list=useQuery('pickup-receipts',{mode,page},open||target?0:60000)
  const summary=list.data?.summary
  function select(next,p=1) {
    setMode(next)
    setPage(p)
    setTarget('')
    setNotice('')
    mutation.setError('')
  }
  function save(data) {
    mutation.send('pickup-receipt-review',data,()=>{
      setNotice('Сверка завершена. Решение сохранено в истории.')
      setTarget('')
      if (page>1&&list.data?.rows.length===1) setPage(page-1)
      else list.refresh()
    },failure=>{if(failure.status===409){setTarget('');list.refresh()}})
  }
  if (!open&&!list.error&&!Number(summary?.total)) return null
  return <Dialog open={open} onOpenChange={v=>{if(!mutation.pending){select('review');setOpen(v)}}}>
    <DialogTrigger asChild>
      <Button variant="outline" size="lg"><MessagesSquare/>Ответы ботов
        {Number(summary?.review)>0&&<Badge variant="secondary">{summary.review}</Badge>}
      </Button>
    </DialogTrigger>
    <DialogContent className="max-h-[92dvh] overflow-y-auto p-4 sm:max-w-2xl sm:p-6 [&>[data-slot=dialog-close]]:right-1 [&>[data-slot=dialog-close]]:top-1 [&>[data-slot=dialog-close]]:size-11">
      <DialogHeader className="pr-7 text-left">
        <DialogTitle>Ответы ботов</DialogTitle>
        <DialogDescription>Подтверждения заявок на забор в Telegram и MAX. Сверяет администратор или владелец лаборатории.</DialogDescription>
      </DialogHeader>
      <Problem>{mutation.error}</Problem>
      {notice&&<p role="status" className="text-sm">{notice}</p>}
      <Result state={list}>{({summary,rows})=><div className="min-w-0 space-y-3 text-sm [overflow-wrap:anywhere] max-lg:[&_button:not([role=checkbox])]:min-h-11">
        <div className="flex items-center justify-between gap-2">
          <div className="text-muted-foreground">
            <p>Последняя успешная отправка · {summary.last_sent?date(summary.last_sent,true):'Нет данных'}</p>
            {summary.oldest&&<p>В очереди с {date(summary.oldest,true)}</p>}
          </div>
          <Button size="icon" className="shrink-0 max-lg:min-w-11" variant="outline" aria-label="Обновить ответы" disabled={mutation.pending}
            onClick={()=>{select(mode,page);list.refresh()}}><RefreshCw/></Button>
        </div>
        <Tabs value={mode} onValueChange={value=>select(value)}>
          <TabsList className="line-tabs !max-w-none max-sm:!gap-1" aria-label="Состояние ответа">
            {Object.entries(tabs).map(([v,label])=><TabsTrigger className="max-sm:!px-1 max-sm:text-xs" disabled={mutation.pending}
              key={v} value={v}>{label} {summary[v]}</TabsTrigger>)}
          </TabsList>
        </Tabs>
        {!rows.length&&<p className="py-4 text-muted-foreground">{mode==='review'?'Все ответы сверены':'Записей пока нет'}</p>}
        {rows.map(row=><article key={row.request_id} aria-label={'Заявка '+code(row)} className="rounded-lg border bg-card p-3">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div className="min-w-0">
              <a className="table-link font-medium" href={'#/logistics/'+row.request_id}>Забор {code(row)} · {date(row.visit_date)}</a>
              <p>{row.clinic}</p>
            </div>
            <Badge variant={mode==='review'?'secondary':'outline'}>{status[row.status]}</Badge>
          </div>
          <p className="mt-2 text-muted-foreground">{row.channel==='telegram'?'Telegram':'MAX'} · {date(row.created_at,true)}
            {mode!=='history'&&<> · <span className="whitespace-nowrap">Ожидание {waiting(row.age)}</span></>}</p>
          {row.reviewed_at&&<p>{row.reviewer} · {date(row.reviewed_at,true)}</p>}
          {mode==='review'&&(target===row.request_id?<VerifyReceipt row={row} save={save} pending={mutation.pending}/>:
            <Button className="mt-2" size="sm" type="button" disabled={mutation.pending} variant="outline"
              onClick={()=>{setNotice('');setTarget(row.request_id)}}>Сверить с клиникой</Button>)}
        </article>)}
        {(page>1||summary[mode]>20)&&<div className="flex items-center justify-between gap-2">
          <Button variant="outline" disabled={mutation.pending||page===1} onClick={()=>select(mode,page-1)}><ArrowLeft/>Назад</Button>
          <span>{page} из {Math.max(page,Math.ceil(summary[mode]/20))}</span>
          <Button variant="outline" disabled={mutation.pending||page*20>=summary[mode]} onClick={()=>select(mode,page+1)}>Далее<ArrowRight/></Button>
        </div>}
      </div>}</Result>
    </DialogContent>
  </Dialog>
}
