import { createContext, useContext, useEffect, useRef, useState } from 'react'
import { Files } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { api, useQuery } from './api'
import { date, Problem, Result, rub } from './ui'
import { editor } from './journal-draft'

const FileContext=createContext(null)
const link=id=>'#/orders/new?draft='+id

// A File belongs to this tab and session only. A changed selection gets a new key,
// so another tab can never pick up the old set when a draft revision changes.
export function OfficeFiles({children}) {
  const [cache]=useState(()=>new Map())
  useEffect(()=>{
    function warn(e) {
      if (!cache.size) return
      e.preventDefault()
      e.returnValue=true
    }
    window.addEventListener('beforeunload',warn)
    return ()=>window.removeEventListener('beforeunload',warn)
  },[cache])
  return <FileContext.Provider value={cache}>{children}</FileContext.Provider>
}

export function OfficeDraftList() {
  const [page,setPage]=useState(1)
  const [open,setOpen]=useState(false)
  const state=useQuery('office-draft',{page})
  if (!state.loading&&!state.error&&!state.data?.count&&!open) return null
  return <Dialog open={open} onOpenChange={v=>{setOpen(v);if(v)state.refresh()}}>
    {!state.loading||open?<DialogTrigger asChild>
      <Button type="button" className="max-lg:min-h-11" variant="outline"><Files/>Мои черновики{state.data?.count?' · '+state.data.count:''}</Button>
    </DialogTrigger>:null}
    <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-xl">
      <DialogHeader className="pr-6 text-left">
        <DialogTitle>Мои черновики</DialogTitle>
        <DialogDescription>Видны только вам в этой лаборатории. По ним ещё нет заданий и начислений.</DialogDescription>
      </DialogHeader>
      <Result state={state}>{data=><>
        {!data.count&&<p>Черновиков пока нет.</p>}
        <div className="divide-y">
          {data.rows.map(row=><div key={row.draft_id} className="flex flex-wrap items-center gap-3 py-4 text-sm">
            <div className="min-w-0 flex-1 basis-52 space-y-1 [overflow-wrap:anywhere]">
              <strong>{[row.clinic,row.doctor].filter(Boolean).join(' · ')}</strong>
              <p>{row.work||'Работа не выбрана'}{row.work_count>1?' и ещё '+(row.work_count-1):''}</p>
              <time className="text-muted-foreground" dateTime={row.updated_at}>{date(row.updated_at,true)}</time>
            </div>
            <Button asChild size="sm" className="max-lg:min-h-11" variant="outline"><a href={link(row.draft_id)}>Продолжить</a></Button>
          </div>)}
        </div>
        {data.count>20&&<DialogFooter>
          <Button variant="outline" disabled={data.page<=1} onClick={()=>setPage(data.page-1)}>Назад</Button>
          <Button variant="outline" disabled={data.page*20>=data.count} onClick={()=>setPage(data.page+1)}>Далее</Button>
        </DialogFooter>}
      </>}</Result>
    </DialogContent>
  </Dialog>
}

export function OfficeResume({id,children}) {
  const state=useQuery('office-draft',{draft:id})
  return <><a href="#/orders" className="table-link">К списку нарядов</a>
    <Result state={state}>{data=>children(data)}</Result></>
}

function savedRow({catalog,...row}) {
  if (!catalog) return row
  return {...row,name:catalog.name,catalog_id:catalog.id,
    shown_price:row.shown_price??catalog.price,shown_revision:row.shown_revision??catalog.entry_revision}
}

export function useOfficeDraft(initial,csrf,body) {
  const cache=useContext(FileContext)
  const [,render]=useState(0)
  const [batch,setBatch]=useState(()=>({
    key:initial?.body.selection,files:cache?.get(initial?.body.selection)||[],expected:initial?.body.file_count||0,
  }))
  const token=useRef(batch.key)
  const missing=Math.max(0,batch.expected-batch.files.length)
  function changeFiles(files,expected=missing?batch.expected:0) {
    if (token.current) cache.delete(token.current)
    const key=files.length||expected?crypto.randomUUID():undefined
    token.current=key
    if (files.length) cache.set(key,files)
    setBatch({key,files,expected})
  }
  function release() {
    if (token.current) cache.delete(token.current)
    token.current=null
  }
  const input=body?.clinic?JSON.stringify({...body,rows:body.rows.map(savedRow),
    ...(batch.key&&{file_count:Math.max(batch.expected,batch.files.length),selection:batch.key})}):''
  // The read response also carries the live catalog. Opening a second tab must
  // not increment the stored revision just because those derived fields differ.
  const [draft]=useState(()=>editor(initial?{...initial,body:JSON.parse(input)}:{},
    csrf,()=>render(n=>n+1),'office-draft-save'))
  useEffect(()=>{
    if (input) draft.update(JSON.parse(input))
  },[draft,input])
  useEffect(()=>{
    if (!draft.id||!input) return
    const here=new URLSearchParams(location.hash.split('?')[1])
    const next=new URLSearchParams({draft:draft.id})
    if (here.has('from')) next.set('from',here.get('from'))
    if (['#/orders/new','#/journal/new'].includes(location.hash.split('?')[0]))
      history.replaceState(history.state,'','#/orders/new?'+next)
  },[draft.id,!!input])
  useEffect(()=>{
    if (!body) return
    const warn=event=>{
      if (draft.busy||draft.dirty()) {event.preventDefault();event.returnValue=true}
    }
    const hide=()=>{if (document.visibilityState==='hidden'&&!draft.error) draft.flush()}
    window.addEventListener('beforeunload',warn)
    document.addEventListener('visibilitychange',hide)
    return ()=>{
      window.removeEventListener('beforeunload',warn)
      document.removeEventListener('visibilitychange',hide)
      if (!draft.error) draft.flush()
    }
  },[draft,!!body])
  return {draft,files:batch.files,missing,changeFiles,release}
}

export function OfficeDraftBar({draft,release,csrf,back}) {
  const [error,setError]=useState('')
  async function remove() {
    if (!draft.ready()) return
    draft.lock(true)
    try {
      await api('office-draft-clear',{},{csrf,data:{draft_id:draft.id,revision:draft.revision}})
      release()
      window.location.hash=back
    } catch (failure) {
      setError(failure.message)
      draft.lock(false)
    }
  }
  return <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-muted-foreground">
    <span role="status">{draft.status()}</span>
    {draft.conflict&&draft.id?<Button type="button" variant="outline" onClick={()=>location.reload()}>Открыть сохранённую версию</Button>:
      draft.error?<Button type="button" variant="outline" onClick={draft.flush}>Повторить сохранение</Button>:null}
    {draft.id&&<Dialog>
      <DialogTrigger asChild><Button type="button" variant="ghost" size="sm" className="max-lg:min-h-11" disabled={!draft.ready()}>Удалить черновик</Button></DialogTrigger>
      <DialogContent><DialogHeader>
        <DialogTitle>Удалить черновик?</DialogTitle>
        <DialogDescription>Введённые данные исчезнут. Существующие наряды и заявки курьерам останутся без изменений.</DialogDescription>
      </DialogHeader>
      <Problem>{error}</Problem>
      <DialogFooter><Button type="button" variant="destructive" disabled={!draft.ready()} onClick={remove}>Удалить</Button></DialogFooter>
      </DialogContent>
    </Dialog>}
    <Problem>{draft.error}</Problem>
  </div>
}

export function officeRevision(row) {
  return row.catalog&&(!row.catalog.active||row.shown_price!=null&&(
    row.shown_price!==row.catalog.price||row.shown_revision!==row.catalog.entry_revision))
}

export function PriceReview({row,update}) {
  if (!officeRevision(row)) return null
  const c=row.catalog
  if (!c.active) return <Problem>Работа в архиве. Уберите её из наряда и выберите действующую работу.</Problem>
  return <div className="flex flex-wrap items-center gap-3 text-sm text-amber-900">
    {row.shown_price!==c.price?'Цена изменилась с '+rub(row.shown_price)+' до '+rub(c.price)+'.':'Изменились условия или план работы.'}
    <Button type="button" variant="outline" onClick={()=>update({shown_price:c.price,shown_revision:c.entry_revision})}>Применить изменения</Button>
  </div>
}
