import { useEffect, useId, useRef, useState } from 'react'
import { ChevronLeft, ChevronRight, LockKeyhole, MessageSquare, RefreshCw, Save } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { api, useMutation } from './api'
import { ChatComposer, ChatDelete, ChatPhotos } from './chat-composer'
import { Empty, Problem, date, managesClinics } from './ui'

function NoteForm({ send,pending,error }) {
  const id=useId()
  const revision=useRef(0)
  async function submit(event) {
    event.preventDefault()
    if (pending) return
    const input=event.currentTarget.elements.namedItem('note')
    const submitted=revision.current
    if (await send({note:input.value})&&submitted===revision.current) input.value=''
  }
  return <form className="space-y-3" onSubmit={submit}>
    <Label htmlFor={id}>Внутренняя заметка</Label>
    <p id={id+'-to'} className="flex items-start gap-2 text-sm text-muted-foreground">
      <LockKeyhole className="mt-0.5 size-4 shrink-0" />
      Видят только владелец и администраторы лаборатории. Клиника не получит уведомление.
    </p>
    <Textarea id={id} name="note" maxLength={3000} required aria-describedby={id+'-to'} onChange={()=>revision.current++} />
    <Button type="submit" disabled={pending}><Save />Сохранить заметку</Button>
    <Problem>{error}</Problem>
  </form>
}

function OrderThread({ order,user,csrf,internal=false,active }) {
  const [history,setHistory]=useState([])
  const [revision,setRevision]=useState(0)
  const [feed,setFeed]=useState({})
  const before=history.at(-1)??''
  const mutation=useMutation(csrf)
  const action=internal?'order-notes':'order-chat'
  const id=order.id
  function refresh(){setRevision(v=>v+1)}
  function deleted(messageId) {
    setFeed(old=>({...old,rows:old.rows?.filter(row=>row.id!==messageId)}))
    if (history.length&&feed.rows.length===1&&!feed.older) setHistory(history.slice(0,-1))
    refresh()
  }

  useEffect(()=>{
    if (!active) return
    const controller=new AbortController()
    setFeed(old=>({...old,loading:true,error:''}))
    api(action,{id,before},{signal:controller.signal}).then(page=>{
      if (!controller.signal.aborted) setFeed({...page,updated:new Date()})
    }).catch(error=>{
      if (controller.signal.aborted) return
      const denied=[401,403,404].includes(error.status)
      setFeed(old=>({...(!denied&&old),denied,loading:false,error:error.message}))
    })
    return ()=>controller.abort()
  },[active,id,action,before,revision])

  const send=data=>mutation.send(internal?'order-note':'message',{id,...data},()=>{
    setHistory([])
    refresh()
  })
  const recipient=managesClinics(user.role)?'Клиника · '+order.clinic:'Лаборатория · '+user.lab_name
  const form={send,pending:mutation.pending||feed.denied,error:mutation.error}
  return <div className="min-w-0 space-y-4 p-4 sm:p-5">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <span className="text-sm text-muted-foreground" role="status">{feed.loading?'Обновляем…':
        feed.updated?'Обновлено '+date(feed.updated,true):''}</span>
      <Button size="sm" variant="outline" type="button" disabled={feed.loading} onClick={refresh}><RefreshCw />Обновить</Button>
    </div>
    <Problem>{feed.error}</Problem>
    {Boolean(feed.rows?.length)&&<ul className="flex min-w-0 flex-col gap-3" aria-label={internal?'Заметки лаборатории':'Диалог с клиникой'}>
      {feed.rows.slice().reverse().map(row=><li key={row.id}
        className={'w-fit max-w-full rounded-lg border px-3 py-2 [overflow-wrap:anywhere] '+(row.author_id===user.id?'self-end bg-secondary':'self-start bg-background')}>
        <div className="mb-1 flex flex-wrap items-center gap-2">
          <strong className="text-sm">{row.author}</strong>
          <time className="text-xs text-muted-foreground" dateTime={row.created_at}>{date(row.created_at,true)}</time>
          {row.author_id===user.id&&<ChatDelete row={row} orderId={id} csrf={csrf} internal={internal} onDeleted={deleted}/>}
        </div>
        {row.body&&<p className="whitespace-pre-wrap text-sm">{row.body}</p>}
        {!internal&&<ChatPhotos ids={row.photos} />}
      </li>)}
    </ul>}
    {feed.rows?.length===0&&!feed.error&&<Empty icon={internal?LockKeyhole:MessageSquare}
      title={internal?'Заметок пока нет':'Сообщений пока нет'} />}
    {(feed.older||history.length>0)&&<div className="flex flex-wrap gap-2">
      <Button size="sm" variant="outline" disabled={!feed.older||feed.loading||!!feed.error}
        onClick={()=>setHistory([...history,feed.older])}><ChevronLeft />Более ранние</Button>
      <Button size="sm" variant="outline" disabled={!history.length||feed.loading}
        onClick={()=>setHistory(history.slice(0,-1))}>Более новые<ChevronRight /></Button>
    </div>}
    <div className="border-t pt-4">
      {internal?<NoteForm {...form} />:<ChatComposer {...form} recipient={recipient} />}
    </div>
  </div>
}

export function OrderChat({ order,user,csrf,active }) {
  const [channel,setChannel]=useState('clinic')
  const props={order,user,csrf}
  if (!managesClinics(user.role)) return <OrderThread {...props} active={active} />
  return <Tabs value={channel} onValueChange={setChannel} className="min-w-0 gap-0">
    <TabsList className="line-tabs" aria-label="Получатель">
      <TabsTrigger value="clinic"><MessageSquare />С клиникой</TabsTrigger>
      <TabsTrigger value="notes"><LockKeyhole />Внутренние заметки</TabsTrigger>
    </TabsList>
    <TabsContent forceMount value="clinic" className="data-[state=inactive]:hidden">
      <OrderThread {...props} active={active&&channel==='clinic'} />
    </TabsContent>
    <TabsContent forceMount value="notes" className="data-[state=inactive]:hidden">
      <OrderThread {...props} internal active={active&&channel==='notes'} />
    </TabsContent>
  </Tabs>
}
