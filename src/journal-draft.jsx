import { useEffect, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { api, useQuery } from './api'
import { Problem, Result, date } from './ui'
import { catalogWork, makeWork } from './journal-works'
import { AssignmentPreview } from './incoming-scans'
import { NewJournalOrder } from './journal-form'

// Keep the editable body out of browser storage. Serialize saves and replay a lost
// response with the same request ID before sending a newer revision.
const encode=value=>JSON.stringify(value,(_,v)=>v&&typeof v==='object'&&!Array.isArray(v)
  ?Object.fromEntries(Object.keys(v).sort().map(key=>[key,v[key]])):v)

function editor(initial,csrf,notify) {
  let saved=encode(initial.body||{})
  let timer,sending,retry
  const draft={
    current:initial.body||{},revision:initial.revision,at:initial.updated_at,error:'',conflict:false,busy:false,
    dirty:()=>!!retry||encode(draft.current)!==saved,
    update(value) {
      if (draft.busy) return
      draft.current=value
      clearTimeout(timer)
      if (!draft.conflict&&draft.dirty()) timer=setTimeout(draft.flush,450)
      notify()
    },
    async flush() {
      clearTimeout(timer)
      if (sending||draft.conflict||draft.busy||!draft.dirty()) return
      sending=true
      draft.error=''
      notify()
      try {
        while (draft.dirty()) {
          retry??={data:{revision:draft.revision,body:draft.current},requestId:crypto.randomUUID()}
          const result=await api('journal-draft-save',{},{csrf,...retry})
          draft.revision=result.revision
          draft.at=result.updated_at
          saved=encode(retry.data.body)
          retry=null
        }
      } catch (error) {
        if (error.status<500) retry=null
        draft.error=error.message
        draft.conflict=error.status===409
      } finally {
        sending=false
        notify()
      }
    },
    lock(value) {draft.busy=value;notify()},
    ready:()=>draft.revision&&!draft.dirty()&&!draft.error&&!sending&&!draft.busy,
    status:()=>draft.error?'Сохранение не подтверждено':draft.dirty()||sending?'Сохраняем черновик…':
      draft.at?'Черновик сохранён · '+date(draft.at,true):'Черновик виден только вам',
  }
  return draft
}

function SavedForm({initial,params,owner,csrf,reload}) {
  const [,render]=useState(0)
  const [draft]=useState(()=>editor(initial,csrf,()=>render(n=>n+1)))
  const requested=params.get('pickup')
  const scan=params.get('incoming')
  const incoming=scan||initial.body?.incoming_id
  const work=!requested&&params.get('work')
  const mismatch=initial.body&&(work||scan&&scan!==initial.body.incoming_id||requested&&(requested!==initial.body.pickup||params.get('clinic')!==initial.body.clinic))
  useEffect(()=>{
    function warn(e) {
      if (!draft.dirty()&&!draft.busy) return
      e.preventDefault()
      e.returnValue=true
    }
    const hide=()=>{if (document.visibilityState==='hidden'&&!draft.error) draft.flush()}
    window.addEventListener('beforeunload',warn)
    document.addEventListener('visibilitychange',hide)
    return ()=>{
      document.removeEventListener('visibilitychange',hide)
      window.removeEventListener('beforeunload',warn)
      if (!draft.error) draft.flush()
    }
  },[draft])
  async function clear() {
    if (!draft.ready()) return
    draft.lock(true)
    try {
      await api('journal-draft-clear',{},{csrf,data:{revision:draft.revision}})
      reload()
    } catch (error) {
      draft.error=error.message
      draft.conflict=true
      draft.lock(false)
    }
  }
  const controls=<div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
    <span role="status">{draft.status()}</span>
    {draft.conflict?<Button className="h-auto whitespace-normal" variant="outline" type="button" onClick={reload}>Отбросить мой ввод и загрузить сохранённое</Button>:
      draft.error?<Button variant="outline" type="button" onClick={draft.flush}>Повторить сохранение</Button>:
      draft.revision&&<Dialog>
        <DialogTrigger asChild><Button disabled={!draft.ready()} type="button" variant="ghost" size="sm">Удалить черновик</Button></DialogTrigger>
        <DialogContent>
          <DialogHeader><DialogTitle>Удалить черновик?</DialogTitle>
            <DialogDescription>Введённые данные будут удалены. Наряды и заявки курьерам останутся без изменений.</DialogDescription>
          </DialogHeader>
          <DialogFooter><Button type="button" variant="destructive" disabled={!draft.ready()} onClick={clear}>Удалить</Button></DialogFooter>
        </DialogContent>
      </Dialog>}
    <Problem>{draft.error}</Problem>
  </div>
  if (mismatch) return <section className="panel space-y-4 p-5">
    <h2 className="font-semibold">Есть незавершённый наряд</h2>
    <p>Продолжите его или удалите черновик перед оформлением другой заявки.</p>
    <Button asChild><a href="#/journal/new">Продолжить черновик</a></Button>
    {controls}
  </section>
  if (incoming) return <FromIncoming id={incoming} params={params} owner={owner} csrf={csrf} draft={draft} controls={controls}/>
  if (work) return <FromPrice work={work} params={params} owner={owner} csrf={csrf} draft={draft} controls={controls}/>
  return <NewJournalOrder owner={owner} csrf={csrf} params={params} draft={draft} controls={controls} />
}

function IncomingEditor({row,...props}) {
  const {draft}=props
  const saved=draft.current
  if (!saved.incoming_id||saved.incoming_revision===row.revision) return <NewJournalOrder {...props} incoming={row}/>
  const proposal=row.proposal
  function confirm(replace) {
    const next={...saved,incoming_revision:row.revision}
    if (replace) {
      next.works=proposal.works.length?proposal.works.map(work=>makeWork(work)):[makeWork()]
      next.due=proposal.due
      next.plan={}
    }
    draft.update(next)
  }
  return <section className="panel max-w-4xl space-y-4 p-5">
    <h2 className="text-xl font-semibold">Сверьте изменения в задании врача</h2>
    <p className="whitespace-pre-wrap text-sm [overflow-wrap:anywhere]">{row.assignment}</p>
    <div className="grid gap-4 md:grid-cols-2">
      <AssignmentPreview works={saved.works||[saved]} due={saved.due} title="Мой черновик"/>
      <AssignmentPreview {...proposal} title="Текущее задание"/>
    </div>
    <p className="text-sm text-muted-foreground">При заполнении заново заменятся все работы, их параметры, срок и план получения образцов. Можно оставить свой ввод и сверить поля вручную.</p>
    <div className="flex flex-wrap gap-3">
      <Button type="button" onClick={()=>confirm(false)}>Оставить мой ввод</Button>
      {!!proposal.works.length&&<Button type="button" variant="outline" onClick={()=>confirm(true)}>Заполнить заново</Button>}
    </div>
    {props.controls}
  </section>
}

function FromIncoming({id,...props}) {
  const state=useQuery('journal-scans',{id})
  return <Result state={state}>{row=>row.ready?<IncomingEditor {...props} row={row}/>:
    <section className="panel space-y-4 p-5">
      {row.order_id?<a className="table-link" href={'#/journal/'+row.order_id}>Комплект уже принят · наряд № {row.order_number}</a>:
        <a className="table-link" href={'#/messages/incoming?scan='+row.id}>Проверить файлы и задание врача</a>}
      {props.controls}
    </section>}</Result>
}

function FromPrice({work,...props}) {
  const clinic=props.params.get('clinic')||undefined
  const state=useQuery('catalog',{work,clinic,active:'1',portal:'1'})
  return <Result state={state}>{data=>data.rows.length===1
    ?<NewJournalOrder {...props} priceItem={catalogWork(data.rows[0]).item}/>
    :<section className="panel p-5">Работа недоступна. <a className="table-link" href="#/catalog">Вернуться в прайс</a></section>}</Result>
}

export function JournalDraft(props) {
  const saved=useQuery('journal-draft')
  return <Result state={saved}>{initial=><SavedForm initial={initial} reload={saved.refresh} {...props} />}</Result>
}
