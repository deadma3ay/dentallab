import { createContext, useContext, useEffect, useRef, useState } from 'react'
import { Files } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { api, transferMesh, useQuery } from './api'
import { date, Problem, Result, rub } from './ui'
import { editor } from './journal-draft'

const FileContext=createContext(null)
const link=id=>'#/orders/new?draft='+id
export { link as officeDraftLink }

// Only unfinished uploads need a browser File. Confirmed scans live in the
// private draft and can be resumed from another device by the same employee.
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
              {row.link_state&&<p className={row.link_state==='attached'?'text-muted-foreground':'font-medium text-amber-900'}>
                {{download:'Нужно скачать файлы',expired:'Нужна новая ссылка на сканы',attached:'Сканы прикреплены'}[row.link_state]}
              </p>}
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
  const [batch,setBatch]=useState(()=>{
    const key=initial?.body.selection
    const keys=initial?.body.scan_keys||[]
    const known=new Map([...(cache?.get(key)||[]),...(initial?.scans||[])].map(item=>[item.key,item]))
    return {key,keys,files:keys.map(k=>known.get(k)).filter(Boolean),expected:initial?.body.file_count||0}
  })
  const [error,setError]=useState('')
  const [percent,setPercent]=useState(0)
  const active=useRef(null)
  const token=useRef(batch.key)
  const missing=Math.max(0,batch.expected-batch.files.length)
  function changeFiles(items,expected=missing?batch.expected:0) {
    const files=items.map(item=>item instanceof File?
      {key:crypto.randomUUID(),file:item,name:item.name,size:item.size}:item)
    if (token.current) cache.delete(token.current)
    const key=files.length||expected?crypto.randomUUID():undefined
    token.current=key
    if (files.some(item=>item.file)) cache.set(key,files)
    setBatch({key,keys:files.map(item=>item.key),files,expected})
  }
  function release() {
    active.current?.abort()
    if (token.current) cache.delete(token.current)
    token.current=null
  }
  const input=body?.clinic?JSON.stringify({...body,rows:body.rows.map(savedRow),scan_keys:batch.keys,
    ...(batch.key&&{file_count:Math.max(batch.expected,batch.files.length),selection:batch.key})}):''
  // The read response also carries the live catalog. Opening a second tab must
  // not increment the stored revision just because those derived fields differ.
  const [draft]=useState(()=>editor(initial?{...initial,body:JSON.parse(input)}:{},
    csrf,()=>render(n=>n+1),'office-draft-save'))
  useEffect(()=>{
    if (input) draft.update(JSON.parse(input))
  },[draft,input])
  const clinic=body?.clinic
  const digital=body?.source==='digital'
  const next=batch.files.find(item=>item.file)
  const ready=!!draft.ready()
  useEffect(()=>{
    setError('')
    setPercent(0)
    return ()=>{
      active.current?.abort()
      active.current=null
    }
  },[batch.key,clinic,digital,csrf])
  // Serialize checked uploads. Typing in other fields never restarts an
  // in-flight upload. A selection change invalidates late callbacks.
  useEffect(()=>{
    if (!digital||!clinic||!ready||!draft.ready()||!next||error||active.current) return
    const controller=new AbortController()
    active.current=controller
    const data=new FormData()
    data.set('mesh',next.file)
    data.set('draft_id',draft.id)
    data.set('selection',batch.key)
    data.set('scan_key',next.key)
    data.set('clinic',clinic)
    const current=()=>!controller.signal.aborted&&token.current===batch.key
    setPercent(0)
    transferMesh(data,csrf,controller.signal,n=>{if(current()) setPercent(n)},'office-draft-upload').then(result=>{
      if (!current()) return
      active.current=null
      const files=batch.files.map(item=>item===next?
        {key:item.key,name:result.name||item.name,size:item.size,id:result.id,sha256:result.sha256}:item)
      if (files.some(item=>item.file)) cache.set(batch.key,files)
      else cache.delete(batch.key)
      setBatch({...batch,files})
    }).catch(failure=>{
      if (!current()) return
      active.current=null
      setError(next.name+' — '+failure.message)
    })
  },[batch,cache,clinic,csrf,digital,draft,error,next,ready])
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
  const progress={pending:!!next&&digital,clinic,error,percent,current:next?.name,retry:()=>setError(''),draftId:draft.id,
    done:batch.files.filter(item=>item.id).length}
  return {draft,files:batch.files,missing,changeFiles,release,progress}
}

export function OfficeDraftBar({draft,release,csrf,back,progress}) {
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
    <span role="status">{progress.pending&&draft.ready()?
      progress.error?'Проверьте загрузку сканов':'Сохраняем сканы…':draft.status()}</span>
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

// A change of doctor should not rebuild the form or lose work in progress.
// Only replace the catalogue data, even if teeth or shades changed in flight.
export function useOfficeRates(rows,setRows,clinic,doctor,enabled) {
  const [retry,setRetry]=useState(0)
  const [error,setError]=useState('')
  const [previous,setPrevious]=useState(null)
  const selected=enabled?rows.filter(r=>r.catalog?.active):[]
  const general=selected.map(r=>r.catalog).filter(c=>['catalog','discount'].includes(c.pricing_source))
  const changed=selected.some(r=>(r.catalog.rate_doctor||'')!==doctor)||
    general.some(c=>c.rate_bp!==general[0].rate_bp||c.discount_revision!==general[0].discount_revision)
  const ids=(changed||retry)?[...new Set(selected.map(r=>r.catalog.id))].join(','):''
  useEffect(()=>{
    setError('')
    if (!ids) {
      if (retry) setRetry(0)
      return
    }
    const controller=new AbortController()
    api('catalog',{clinic,doctor_id:doctor,reprice:ids},{signal:controller.signal}).then(data=>{
      if (controller.signal.aborted) return
      const fresh=new Map(data.rows.map(c=>[c.id,c]))
      if (ids.split(',').some(id=>!fresh.has(id))) throw new Error('Работу убрали из прайса. Удалите её или выберите другую.')
      setPrevious(new Map(selected.map(r=>[r.key,r.catalog.price])))
      setRows(current=>current.map(row=>{
        const catalog=fresh.get(row.catalog?.id)
        if (!catalog) return row
        if (officeRevision(row)) return {...row,catalog}
        return {...row,catalog,shown_price:catalog.price,shown_revision:catalog.entry_revision}
      }))
      setRetry(0)
    }).catch(e=>{if (!controller.signal.aborted) setError(e.message)})
    return ()=>controller.abort()
  },[ids,clinic,doctor,retry,setRows])
  return {blocked:!!ids,error,previous,refresh:()=>setRetry(n=>n+1)}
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
