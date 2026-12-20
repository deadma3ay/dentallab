import { useEffect, useState } from 'react'
import { Plus, RefreshCw } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { HeadingStatus } from './heading-status'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useMutation, useQuery, useRegisterQuery } from './api'
import { ChatComposer, ChatPhotos } from './chat-composer'
import { RegisterTools } from './register-tools'
import { Empty, Heading, Problem, Result, date } from './ui'

const states={open:'Ожидает ответа',answered:'Есть ответ',closed:'Закрыто'}
const requestScope=desk=>desk?{desk:'1'}:{}
const imageNote='Уберите данные пациентов со снимков экрана перед отправкой.'

export function Support({ id, desk, params, csrf, refreshCount }) {
  const route=desk?'#/support-desk':'#/support'
  if (id==='new'&&!desk) return <NewTicket csrf={csrf} back={route} />
  if (id) return <SupportThread id={id} desk={desk} params={params} csrf={csrf} route={route} refreshCount={refreshCount} />
  return <SupportList desk={desk} params={params} route={route} />
}

function SupportList({ desk,params,route }) {
  const state=params.get('state')??(desk?'open':'')
  const q=params.get('q')??''
  const page=Math.min(10000,Math.max(1,Number(params.get('page'))||1))
  // Reading the operator queue creates an audit entry. Only explicit actions should do that.
  const result=useRegisterQuery('support-tickets',{...requestScope(desk),state,q,page},desk?0:30000)
  const [term,search]=useState(q)
  useEffect(()=>search(q),[q,route])
  function apply(next,replace=false) {
    const url=route+'?'+new URLSearchParams({state:next==='all'?'':next,q:term,page:1})
    if (!replace) {window.location.hash=url;return}
    window.history.replaceState(window.history.state,'',url)
    window.dispatchEvent(new HashChangeEvent('hashchange'))
  }
  useEffect(()=>{
    if (desk||term===q) return
    const timer=setTimeout(()=>apply(state,true),200)
    return ()=>clearTimeout(timer)
  },[term,q,state,desk,route])
  const context=new URLSearchParams({state,q,page})
  const listUrl=(next)=>route+'?'+new URLSearchParams({state,q,page:next})
  return <>
    <Heading title={desk?'Очередь поддержки':'Поддержка'}>
      {desk&&<Button variant="outline" asChild><a href="#/support-desk/operations">Кабинет оператора</a></Button>}
    </Heading>
    <section className="panel" data-register="">
      <form onSubmit={event=>{event.preventDefault();apply(state)}}>
        <RegisterTools label="Найти обращение" placeholder="Тема обращения" query={term} onSearch={search}
          groups={[{key:'state',label:'Статус',options:[['all','Все'],...Object.entries(states)]}]}
          values={{state:state||'all'}} onApply={values=>apply(values.state)}
          columns={<span data-register-columns="" className="empty:hidden"/>}>
          {desk?<>
            <Button type="submit" variant="outline">Показать</Button>
            <Button type="button" size="icon" variant="outline" aria-label="Обновить список" onClick={result.refresh}><RefreshCw /></Button>
          </>:<Button asChild className="register-create"><a href={route+'/new'}><Plus />Новое обращение</a></Button>}
        </RegisterTools>
      </form>
      <Result state={result}>{data=><>
        {data.rows.length?<Table className="register-table" aria-label="Обращения">
          <TableHeader><TableRow><TableHead>Тема</TableHead>{desk&&<TableHead>Автор</TableHead>}
            <TableHead>Статус</TableHead><TableHead>Обновлено</TableHead></TableRow></TableHeader>
          <TableBody>{data.rows.map(ticket=><TableRow key={ticket.id}>
            <TableCell><a className="table-link font-medium" href={route+'/'+ticket.id+'?'+context}>{ticket.subject}</a></TableCell>
            {desk&&<TableCell>{ticket.requester}</TableCell>}
            <TableCell><Badge variant="outline">{states[ticket.state]}</Badge></TableCell>
            <TableCell>{date(ticket.updated_at,true)}</TableCell>
          </TableRow>)}</TableBody>
        </Table>:<Empty title="Обращений нет" />}
        {(page>1||data.more)&&<div className="flex justify-between gap-2 border-t p-4">
          {page>1&&<Button asChild variant="outline"><a href={listUrl(page-1)}>Предыдущая</a></Button>}
          {data.more&&<Button asChild variant="outline"><a href={listUrl(page+1)}>Следующая</a></Button>}
        </div>}
      </>}</Result>
    </section>
  </>
}

function NewTicket({ csrf,back }) {
  const mutation=useMutation(csrf)
  return <><Heading title="Новое обращение" back={back} />
    <section className="panel max-w-3xl space-y-3 p-5">
      <p className="text-sm text-muted-foreground">{imageNote}</p>
      <ChatComposer includeSubject pending={mutation.pending} error={mutation.error}
        send={data=>mutation.send('support-create',data,result=>{window.location.hash=back+'/'+result.id})} />
    </section>
  </>
}

function SupportThread({ id,desk,params,csrf,route,refreshCount }) {
  const [before,setBefore]=useState('')
  const result=useQuery('support-ticket',{id,...requestScope(desk),before})
  const mutation=useMutation(csrf)
  const ticket=result.data?.ticket
  const back=route+(params.size?'?'+params:'')
  useEffect(()=>{
    if (!desk&&!before&&ticket) refreshCount()
  },[ticket?.id,ticket?.updated_at,before])
  function send(action,data) {
    return mutation.send(action,{id,...requestScope(desk),...data},()=>{
      if (before) setBefore('')
      else result.refresh()
    })
  }
  return <Result state={result}>{({ticket,messages,before:older})=><>
    <Heading title={ticket.subject} description={desk?ticket.requester:undefined} back={back}
      besideTitle={<HeadingStatus tone={ticket.state==='closed'?'done':'active'}>{states[ticket.state]}</HeadingStatus>}>
      <Button variant="outline" aria-label="Обновить обращение" onClick={result.refresh}><RefreshCw /></Button>
      <Button variant="outline" disabled={mutation.pending} onClick={()=>{
        send('support-status',{state:ticket.state==='closed'?'open':'closed'})
      }}>{ticket.state==='closed'?'Открыть снова':'Закрыть обращение'}</Button>
    </Heading>
    <section className="panel max-w-4xl space-y-4 p-5">
      {(before||older)&&<div className="flex flex-wrap gap-2">
        {older&&<Button variant="outline" onClick={()=>setBefore(older)}>Предыдущие сообщения</Button>}
        {before&&<Button variant="outline" onClick={()=>setBefore('')}>Последние сообщения</Button>}
      </div>}
      <ul className="space-y-3" aria-label="Переписка">
        {messages.map(message=><li key={message.id} className="rounded-lg border p-3">
          <p className="flex flex-wrap justify-between gap-2 text-sm"><strong>{message.author}</strong>
            <time className="text-muted-foreground" dateTime={message.created_at}>{date(message.created_at,true)}</time></p>
          {message.body&&<p className="mt-1 whitespace-pre-wrap break-words text-sm">{message.body}</p>}
          <ChatPhotos ids={message.photos} action="support-photo" desk={desk} />
        </li>)}
      </ul>
      {ticket.state==='closed'||before?<Problem>{mutation.error}</Problem>:<>
        <p className="text-sm text-muted-foreground">{imageNote}</p>
        <ChatComposer pending={mutation.pending} error={mutation.error} send={data=>send('support-reply',data)} />
      </>}
    </section>
  </>}</Result>
}
