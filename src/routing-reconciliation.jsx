import { labTimeZone } from './lab-time'
import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation } from './api'
import { Choice, Field, Problem, rub } from './ui'

const moment = value => new Date(value).toLocaleString('ru-RU',{
  timeZone:labTimeZone(),day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit',
})

export function RouteUsage({ usage }) {
  if (!usage) return null
  return <p className="text-xs leading-relaxed text-muted-foreground">
    Запросов {usage.requests}{usage.limit ? ' из '+usage.limit : ''}
    {usage.reserved!=null && <> · Резерв {rub(usage.reserved)} из {rub(usage.budget)}.
      {' '}Фактическую стоимость уточните у сервиса.</>}
  </p>
}

function Submission({ item, csrf, refresh }) {
  const update=useMutation(csrf)
  const [open,setOpen]=useState(false)
  const [decision,decide]=useState('')
  const [checked,confirm]=useState(false)
  const [number,setNumber]=useState('')
  const [ticket,setTicket]=useState('')
  const accepted=decision==='accepted'
  function closeOrOpen(value) {
    if (update.pending) return
    if (value) {
      decide('')
      confirm(false)
      setTicket('')
      setNumber('')
      update.setError('')
    }
    setOpen(value)
  }
  function submit(e) {
    e.preventDefault()
    if (!decision||!checked) return
    update.send('routing-reconcile',{id:item.id,decision,reference:ticket,confirmed:checked,
      ...(accepted?{provider_id:number}:{})},()=>{
      setOpen(false)
      refresh()
    })
  }
  const time=moment(item.usage.sent_at||item.created_at)
  return <section aria-label="Сверка отправки" className="space-y-3 rounded-lg border p-3 text-sm">
    <h4 className="font-semibold">{item.active?'Ждём ответ сервиса':'Нужна сверка отправки'}</h4>
    <div className="space-y-1 break-words">
      <p>{item.courier||'Все курьеры'} · {time}</p>
      <p className="text-muted-foreground">{item.code?'Код отправки':'Запрос Dental'}{' '}
        <span className="break-all font-medium text-foreground select-all">{item.code||item.id}</span></p>
    </div>
    <RouteUsage usage={item.usage}/>
    {!item.active&&<>
      <p>Проверьте у сервиса, принят ли расчёт. До сверки повторная отправка приостановлена.
        Действующий маршрут и ручное назначение доступны.</p>
      <Dialog open={open} onOpenChange={closeOrOpen}>
        <DialogTrigger asChild><Button type="button" variant="outline" size="sm">Сверить отправку</Button></DialogTrigger>
        <DialogContent className="max-h-[90dvh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Сверка отправки</DialogTitle>
            <DialogDescription className="break-words">{item.courier||'Все курьеры'} · {time}.
              {item.code?' Код отправки '+item.code+'.':''} Укажите ответ сервиса. Если ответа пока нет, закройте окно.</DialogDescription>
          </DialogHeader>
          <form onSubmit={submit} className="min-w-0 space-y-4">
            <Choice label="Ответ сервиса" value={decision} disabled={update.pending}
              placeholder="Выберите результат сверки" onValueChange={v=>{decide(v); confirm(false)}}
              options={[['accepted','Расчёт принят'],['absent','Расчёт не принят']]}/>
            {accepted&&<Field label="Номер задачи в сервисе" required value={number} maxLength={100}
              disabled={update.pending} onChange={e=>{setNumber(e.target.value); confirm(false)}} autoComplete="off"/>}
            <Field label="Номер обращения" required maxLength={64} value={ticket} disabled={update.pending}
              onChange={e=>{setTicket(e.target.value); confirm(false)}} autoComplete="off"/>
            {decision&&<>
              <p className="text-sm text-muted-foreground">{accepted
                ? 'Сохраним номер для проверки статуса. Если план изменился, старый ответ останется в истории.'
                : 'Можно будет запросить новый расчёт. Автоматического повтора при сохранении не будет.'}</p>
              <label className="flex items-start gap-2 text-sm leading-5">
                <Checkbox className="mt-0.5" checked={checked} disabled={update.pending}
                  onCheckedChange={v=>confirm(v===true)}/>
                <span>Подтверждаю ответ сервиса. Изменить запись после сохранения нельзя.</span>
              </label>
            </>}
            <Problem>{update.error}</Problem>
            <DialogFooter className="gap-2">
              <DialogClose asChild><Button type="button" variant="outline" disabled={update.pending}>Отмена</Button></DialogClose>
              <Button type="submit" disabled={update.pending||!checked||!decision||!ticket.trim()||(accepted&&!number.trim())}>
                Сохранить результат
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>}
  </section>
}

export function RoutingReconciliation({ submissions, csrf, refresh }) {
  if (!submissions) return null
  return <>
    {submissions.pending.map(item=><Submission key={item.id} item={item} csrf={csrf} refresh={refresh}/>)}
    {submissions.history.length>0&&<details className="text-sm">
      <summary className="cursor-pointer font-medium">Последние сверки</summary>
      <ul className="mt-2 divide-y">{submissions.history.map(({id,courier,review})=>
        <li key={id} className="space-y-1 break-words py-2">
          <p>{moment(review.at)} · {courier||'Все курьеры'} · Обращение {review.reference}</p>
          <p className="text-muted-foreground">{review.decision==='accepted'
            ? <>Расчёт принят · <span className="break-all">{review.provider_id}</span></>
            : 'Расчёт не принят'}
            {review.status==='stale'&&' · Только для истории'}</p>
        </li>)}</ul>
    </details>}
  </>
}
