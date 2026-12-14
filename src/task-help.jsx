import { useId, useState } from 'react'
import { MessageCircleQuestion } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { useMutation } from './api'
import { date, Problem } from './ui'

function Conversation({entry,technician}) {
  return <div className="space-y-1">
    <p className="text-xs text-muted-foreground">{technician?'Ваш вопрос':entry.author} · {date(entry.asked_at,true)}</p>
    <p className="whitespace-pre-wrap">{entry.question}</p>
    {entry.answer?<><p className="text-xs text-muted-foreground">
      {technician?'Ответ владельца':entry.responder} · {date(entry.answered_at,true)}
    </p><p className="whitespace-pre-wrap font-medium">{entry.answer}</p></>:
      entry.active?<p className="font-medium text-amber-800">{technician?'Ждём ответа владельца':'Техник ждёт ответа'}
        {entry.minutes>0?' · '+entry.minutes+' мин':''}</p>:
      <p className="text-xs text-muted-foreground">{entry.dismissed_at?'Вопрос снят':'Закрыто без ответа'}</p>}
  </div>
}

export function TaskHelp({task,technician=false,csrf,refresh,history=false}) {
  const [dialog,setDialog]=useState(null)
  const [message,setMessage]=useState('')
  const [release,setRelease]=useState(false)
  const id=useId()
  const mutation=useMutation(csrf)
  const entry=task.help
  const past=history&&task.help_history
  const canAsk=technician&&task.technician_id&&!task.outsourced&&!task.finished_at&&!task.order_paused
  if (!entry&&!canAsk&&!past?.length&&!dialog) return null
  const running=!!task.started_at&&!task.task_paused_at
  const addressed={id:task.id,order_id:task.order_id,shift_id:task.shift_id}
  const payload=technician?{...addressed,assignment_revision:task.assignment_revision,
    started:!!task.started_at,paused:!!task.task_paused_at,last_pause_id:task.pauses?.[0]?.id,
    equipment_version:task.equipment?.version}:{...addressed,help_id:entry?.id}
  const changed=dialog&&(JSON.stringify(payload)!==JSON.stringify(dialog.payload)||
    (technician?!!entry||!canAsk:!!entry?.answer))
  const open=()=>{
    mutation.setError('')
    setRelease(false)
    setMessage('')
    setDialog({payload,pause:technician&&running,held:task.equipment?.held,entry})
  }
  const submit=event=>{
    event.preventDefault()
    event.stopPropagation()
    if (changed||!message.trim()) return
    const data=technician?{question:message.trim(),release_equipment:release}:{answer:message.trim()}
    mutation.send(technician?'production-help':'production-help-reply',{...dialog.payload,...data},()=>{
      setDialog(null)
      refresh()
    })
  }
  return <div className="my-2 grid min-w-0 max-w-72 gap-2 whitespace-normal text-sm font-normal [overflow-wrap:anywhere]">
    {entry&&<Conversation entry={entry} technician={technician}/>}
    {technician&&entry?<Button type="button" className="justify-self-start" variant="outline" size="sm"
      disabled={mutation.pending} onClick={()=>mutation.send('production-help-dismiss',
        {...addressed,help_id:entry.id,answered:!!entry.answer},refresh)}>
      {entry.answer?'Понятно':'Снять вопрос'}
    </Button>:(technician||entry&&!entry.answer)&&<Button type="button" variant={technician?'link':'outline'} size="sm"
      className={technician?'justify-self-start px-0':'justify-self-start'} onClick={open} disabled={mutation.pending}>
      <MessageCircleQuestion/>{technician?'Нужна помощь':'Ответить технику'}
    </Button>}
    {!dialog&&mutation.error&&<Problem>{mutation.error}</Problem>}
    {!!past?.length&&<details>
      <summary className="cursor-pointer text-primary">Прошлые вопросы · {past.length}</summary>
      {past.map(item=><div key={item.id} className="mt-2 border-t pt-2"><Conversation entry={item}/></div>)}
    </details>}
    <Dialog open={!!dialog} onOpenChange={v=>{if (!v&&!mutation.pending) {setDialog(null);mutation.setError('')}}}>
      {dialog&&<DialogContent>
        <DialogHeader>
          <DialogTitle>{technician?'Сообщить о проблеме':'Ответить технику'}</DialogTitle>
          <DialogDescription>Наряд № {task.number} · {[task.item_name,task.item_teeth,task.name].filter(Boolean).join(' · ')}</DialogDescription>
        </DialogHeader>
        <form className="space-y-4" onSubmit={submit}>
          {technician?<p className="text-sm">Вопрос увидит владелец лаборатории. {dialog.pause?
            'Таймер этого задания остановится. Остальные задания продолжат работу.':
            dialog.payload.paused?'Задание останется на паузе.':'Таймер не запустится.'}</p>:
            <div className="rounded-lg border p-3 text-sm [overflow-wrap:anywhere]">
              <Conversation entry={dialog.entry} />
            </div>}
          <div className="field">
            <Label htmlFor={id}>{technician?'Что мешает работе?':'Ваш ответ'}</Label>
            <Textarea id={id} autoFocus required maxLength={300} value={message} onChange={event=>setMessage(event.target.value)}
              placeholder={technician?'Например, не видно границу на скане':'Подскажите, что делать дальше'}/>
          </div>
          {!technician&&<p className="text-sm text-muted-foreground">Техник увидит ответ в задании. Таймер он запустит сам.</p>}
          {dialog.pause&&dialog.held&&<Label className="min-h-11 leading-5">
            <Checkbox checked={release} onCheckedChange={v=>setRelease(v===true)}/>Освободить оборудование на время паузы
          </Label>}
          <Problem>{changed?'Состояние задания изменилось. Закройте окно и проверьте задание.':mutation.error}</Problem>
          <DialogFooter>
            <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>{setDialog(null);mutation.setError('')}}>Отмена</Button>
            <Button type="submit" disabled={!message.trim()||!!changed||mutation.pending}>
              {dialog.pause?'Приостановить и сообщить':technician?'Отправить владельцу':'Отправить ответ'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>}
    </Dialog>
  </div>
}
