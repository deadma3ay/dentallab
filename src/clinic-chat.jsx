import { useState } from 'react'
import { Check, ChevronLeft, ChevronRight, MessageSquare, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { useMutation, useQuery, useRegisterQuery } from './api'
import { ChatComposer, ChatDelete, ChatPhotos } from './chat-composer'
import { Empty, Heading, Result, SearchBox, date, managesClinics } from './ui'

export const clinicChatPath = clinic => '#/messages/clinic?clinic='+clinic

export function ClinicChatThreads({ user }) {
  const [query,setQuery]=useState('')
  const [term,setTerm]=useState('')
  const [page,setPage]=useState(1)
  const result=useRegisterQuery('clinic-chat-threads',{q:term,page})
  const owner=managesClinics(user.role)
  return <section className="panel" aria-label="Общие чаты клиник">
    {owner&&<form className="toolbar" role="search" onSubmit={event=>{
      event.preventDefault()
      setPage(1)
      setTerm(query.trim())
    }}>
      <SearchBox label="Найти клинику" placeholder="Найти клинику" value={query} onChange={event=>setQuery(event.target.value)} />
      <Button type="submit" variant="outline">Найти</Button>
    </form>}
    <Result state={result}>{data=>data.rows.length?<><ul className="divide-y">
      {data.rows.map(row=><li key={row.id}>
        <a href={clinicChatPath(row.id)} className="flex items-start gap-3 p-4 hover:bg-muted">
          <MessageSquare className="mt-1 shrink-0" size={18} />
          <div className="min-w-0 flex-1">
            <p className="font-semibold">{row.name}</p>
            <p className="truncate text-sm text-muted-foreground">{row.body??'Сообщений пока нет'}</p>
          </div>
          {row.created_at&&<time className="text-xs text-muted-foreground">{date(row.created_at,true)}</time>}
          {Number(row.unread)>0&&<Badge aria-label={'Непрочитанных '+row.unread}>{row.unread}</Badge>}
        </a>
      </li>)}
    </ul>
    {data.count>30&&<div className="flex items-center justify-between border-t p-4 text-sm">
      <span>{(page-1)*30+1}–{Math.min(page*30,data.count)} из {data.count}</span>
      <div className="flex gap-2">
        <Button size="icon-sm" variant="outline" aria-label="Предыдущая страница" disabled={page<=1} onClick={()=>setPage(page-1)}><ChevronLeft /></Button>
        <Button size="icon-sm" variant="outline" aria-label="Следующая страница" disabled={page*30>=data.count} onClick={()=>setPage(page+1)}><ChevronRight /></Button>
      </div>
    </div>}</>:<Empty icon={MessageSquare} title={term?'Клиники не найдены':'Чатов пока нет'} />}</Result>
  </section>
}

export function ClinicChatPage({ clinic, user, csrf, refreshCount }) {
  return <>
    <Heading title="Общий чат" back="#/messages?view=clinic" />
    <ClinicChat key={clinic} clinic={clinic} user={user} csrf={csrf}
      returnTo={clinicChatPath(clinic)} refreshCount={refreshCount} />
  </>
}

export function ClinicChat({ clinic,user,csrf,returnTo,refreshCount }) {
  const [query,setQuery]=useState('')
  const [term,setTerm]=useState('')
  const [history,setHistory]=useState([])
  const cursor=history.at(-1)??''
  const result=useQuery('clinic-chat',{clinic,q:term,before:cursor})
  const mutation=useMutation(csrf)
  function send(data) {
    return mutation.send('clinic-chat-send',{clinic,...data},()=>{
      setQuery('')
      setTerm('')
      setHistory([])
      result.refresh()
      refreshCount?.()
    })
  }
  return <section className="panel" aria-label="Общий чат">
    <div className="border-b p-4">
      <form className="flex flex-wrap items-center gap-2" role="search" onSubmit={event=>{
        event.preventDefault()
        setTerm(query.trim())
        setHistory([])
      }}>
        <SearchBox label="Поиск по сообщениям" placeholder="Найти сообщение" value={query} onChange={event=>setQuery(event.target.value)} />
        <Button type="submit" variant="outline">Найти</Button>
        {term&&<Button type="button" variant="ghost" onClick={()=>{setQuery('');setTerm('');setHistory([])}}>Сбросить</Button>}
        <Button type="button" variant="outline" onClick={result.refresh}><RefreshCw />Обновить</Button>
      </form>
    </div>
    <Result state={result}>{data=><>
      <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2">
        <p className="font-medium">{data.clinic.name}</p>
        {data.unread>0&&<span className="text-sm text-muted-foreground">Непрочитанных: {data.unread}</span>}
        {!cursor&&!term&&data.unread>0&&data.rows.length>0&&<Button type="button" size="sm" variant="outline" disabled={mutation.pending}
          onClick={()=>mutation.send('clinic-chat-read',{clinic,message_id:data.rows[0].id},()=>{
            result.refresh();refreshCount?.()
          })}><Check />Отметить прочитанным</Button>}
      </div>
      {data.rows.length?<ul className="flex flex-col gap-3 px-4 py-4">
        {data.rows.slice().reverse().map(row=><li key={row.id}
          className={'w-fit max-w-full rounded-lg border px-3 py-2 [overflow-wrap:anywhere] lg:max-w-3xl '+(row.author_id===user.id?'self-end bg-secondary':'self-start bg-background')}>
          <div className="flex flex-wrap items-center gap-2"><strong className="text-sm">{row.author}</strong>
            <time className="text-xs text-muted-foreground" dateTime={row.created_at}>{date(row.created_at,true)}</time>
            {row.author_id===user.id&&<ChatDelete row={row} clinic={clinic} csrf={csrf} onDeleted={()=>{
              if (cursor&&data.rows.length===1&&!data.older) setHistory(history.slice(0,-1))
              result.refresh()
              refreshCount?.()
            }}/>}
          </div>
          {row.body&&<p className="whitespace-pre-wrap break-words text-sm">{row.body}</p>}
          <ChatPhotos ids={row.photos} />
          {row.order_id&&<a className="table-link text-sm" href={'#/orders/'+row.order_id+'?from='+encodeURIComponent(returnTo)}>
            Заказ № {row.order_number}</a>}
        </li>)}
      </ul>:<Empty icon={MessageSquare} title={term?'Сообщения не найдены':'Сообщений пока нет'} />}
      {(data.older||history.length>0)&&<div className="flex gap-2 px-4 pb-4">
        <Button type="button" variant="outline" size="sm" disabled={!data.older} onClick={()=>setHistory([...history,data.older])}>Более ранние</Button>
        <Button type="button" variant="outline" size="sm" disabled={!history.length} onClick={()=>setHistory(history.slice(0,-1))}>Более новые</Button>
      </div>}
    </>}</Result>
    <ChatComposer key={clinic} className="border-t p-4" send={send} pending={mutation.pending||!result.data} error={mutation.error}
      recipient={managesClinics(user.role)?'Клиника · '+(result.data?.clinic.name??'загрузка…'):'Лаборатория · '+user.lab_name} allowOrderLink />
  </section>
}
