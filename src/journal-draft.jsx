import { useEffect, useRef, useState } from 'react'
import { Files, Pencil, Plus, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { TabsTrigger } from '@/components/ui/tabs'
import { api, useMutation, useQuery } from './api'
import { Actions, DeleteButton, Empty, Problem, Result, date } from './ui'
import { catalogWork, makeWork } from './journal-works'
import { AssignmentPreview } from './incoming-scans'
import { NewJournalOrder } from './journal-form'

export const draftLink=id=>id?'#/journal/new?draft='+id:'#/journal/new'

export function DeleteDraft({disabled,onDelete,error}) {
  return <Dialog>
    <DialogTrigger asChild>
      <DeleteButton disabled={disabled} size="sm">Удалить черновик</DeleteButton>
    </DialogTrigger>
    <DeleteConfirmation disabled={disabled} onDelete={onDelete} error={error}/>
  </Dialog>
}

function DeleteConfirmation({disabled,onDelete,error,summary,onConflict,onCloseAutoFocus}) {
  return <DialogContent onCloseAutoFocus={onCloseAutoFocus}>
    <DialogHeader>
      <DialogTitle>Удалить черновик?</DialogTitle>
      <DialogDescription>
        {summary&&<span className="mb-2 block font-medium text-foreground [overflow-wrap:anywhere]">{summary}</span>}
        Введённые данные исчезнут. Наряды и заявки курьерам останутся без изменений.
      </DialogDescription>
    </DialogHeader>
    <Problem>{error}</Problem>
    <DialogFooter>
      <DialogClose asChild><Button type="button" variant="outline">Вернуться</Button></DialogClose>
      {onConflict?<Button type="button" onClick={onConflict}>Обновить список</Button>:
        <DeleteButton confirm disabled={disabled} onClick={onDelete}>Удалить</DeleteButton>}
    </DialogFooter>
  </DialogContent>
}
const startAnother=()=>{window.location.hash='#/journal/new?fresh='+crypto.randomUUID()}

function DraftSource({row}) {
  const source=row.incoming?['Входящие сканы','#/messages/incoming?scan='+row.incoming]:
    row.pickup?['Заявка на забор','#/logistics/'+row.pickup]:row.project?['DentalCAD','#/journal/dental?project='+row.project]:null
  return source?<a href={source[1]} className="table-link inline-flex items-center max-lg:min-h-11">{source[0]}</a>:null
}

function DraftActions({row,href,action,csrf,refresh,onClear}) {
  const trigger=useRef(null)
  const [open,setOpen]=useState(false)
  const mutation=useMutation(csrf)
  const [conflict,setConflict]=useState(false)
  const summary=[row.clinic,row.doctor,row.work,row.teeth?.join(', '),date(row.updated_at,true)].filter(Boolean).join(' · ')
  function restoreFocus(event) {
    event.preventDefault()
    trigger.current?.focus()
  }
  function remove() {
    // Never delete a newer version on the strength of an earlier confirmation.
    mutation.send(action+'-clear',{draft_id:row.draft_id,revision:row.revision},result=>{
      onClear?.(result)
      refresh()
    },failure=>setConflict(failure.status===409))
  }
  return <div className="flex justify-end">
    <Actions triggerRef={trigger} label={'Действия черновика · '+summary} disabled={mutation.pending} items={[
      {text:'Продолжить',icon:Pencil,href},
      {text:'Удалить черновик',icon:Trash2,danger:true,disabled:!row.revision,onSelect:()=>setOpen(true)},
    ]}/>
    <Dialog open={open} onOpenChange={setOpen}>
      <DeleteConfirmation summary={summary} disabled={mutation.pending||!row.revision} onDelete={remove}
        onCloseAutoFocus={restoreFocus}
        error={conflict?'Черновик уже изменили, оформили или удалили. Обновите список перед удалением.':mutation.error}
        onConflict={conflict?refresh:null}/>
    </Dialog>
  </div>
}

// Fetch only the personal count until the tab opens. Drafts have their own
// pagination and never inherit the filters and search term of the order list.
export function DraftRegister({active,children,csrf,action='journal-draft',link=draftLink,onClear}) {
  const [page,setPage]=useState(1)
  const params={list:1,...(active?{page}:{count_only:1})}
  const state=useQuery(action,params)
  const current=state.dataKey===JSON.stringify(params)||state.error?state:{loading:true}
  const tab=<TabsTrigger value="drafts">Черновики{state.data&&' · '+state.data.count}</TabsTrigger>
  const list=active&&<Result state={current}>{data=>!data.count?
    <Empty icon={Files} title="Черновиков пока нет" message="Здесь появятся ваши незавершённые наряды."/>:<>
    <p className="border-y px-5 py-3 text-sm text-muted-foreground">Видны только вам. Заданий и начислений пока нет.</p>
    <Table aria-label="Мои черновики" className="supply-lines table-fixed">
      <TableHeader><TableRow>
        <TableHead>Клиника</TableHead><TableHead>Врач</TableHead><TableHead>Работа</TableHead>
        <TableHead className="w-36">Изменено</TableHead><TableHead className="w-24"><span className="sr-only">Действия</span></TableHead>
      </TableRow></TableHeader>
      <TableBody>{data.rows.map(row=><TableRow key={row.draft_id}>
        <TableCell className="font-medium">
          <a className="table-link" href={link(row.draft_id)} aria-label={'Продолжить черновик · '+row.clinic}>{row.clinic}</a>
          {row.branch&&<span className="block font-normal text-muted-foreground">{row.branch}</span>}
        </TableCell>
        <TableCell className="whitespace-normal [overflow-wrap:anywhere]" data-label="Врач">{row.doctor||'Не указан'}</TableCell>
        <TableCell className="whitespace-normal [overflow-wrap:anywhere]" data-label="Работа">
          {[row.work||'Работа не выбрана',row.teeth?.join(', ')].filter(Boolean).join(' · ')}
          {row.work_count>1?' и ещё '+(row.work_count-1):''}
          <div><DraftSource row={row}/></div>
          {row.link_state&&<p className={row.link_state==='attached'?'text-muted-foreground':'font-medium text-amber-900'}>
            {{download:'Нужно скачать файлы',expired:'Нужна новая ссылка на сканы',attached:'Сканы прикреплены'}[row.link_state]}
          </p>}
        </TableCell>
        <TableCell className="whitespace-normal text-muted-foreground" data-label="Изменено">
          <time dateTime={row.updated_at}>{date(row.updated_at,true)}</time>
        </TableCell>
        <TableCell>
          <DraftActions key={row.revision} row={row} href={link(row.draft_id)} action={action} csrf={csrf}
            refresh={state.refresh} onClear={onClear}/>
        </TableCell>
      </TableRow>)}</TableBody>
    </Table>
    {data.count>20&&<div className="flex flex-wrap items-center gap-3 border-t px-5 py-3 text-sm">
      <Button type="button" variant="outline" disabled={data.page<=1} onClick={()=>setPage(data.page-1)}>Назад</Button>
      {data.page} из {Math.ceil(data.count/20)}
      <Button type="button" variant="outline" disabled={data.page*20>=data.count} onClick={()=>setPage(data.page+1)}>Далее</Button>
    </div>}
  </>}</Result>
  return children(tab,list)
}

function DraftRows({active}) {
  const [page,setPage]=useState(1)
  const list=useQuery('journal-draft',{list:1,page})
  return <Result state={list}>{data=><>
    {!data.count?<p className="py-5 text-sm text-muted-foreground">Нет сохранённых черновиков.</p>:
      <div className="divide-y rounded-lg border">
        {data.rows.map(row=>{
          const current=row.draft_id===active
          return <div key={row.draft_id} className="flex flex-wrap items-center justify-between gap-3 p-4 text-sm">
            <div className="min-w-0 flex-1 basis-52 space-y-1 [overflow-wrap:anywhere]">
              <p className="font-semibold">{[row.clinic,row.branch].filter(Boolean).join(' · ')}</p>
              <p>{[row.doctor,row.work||'Работа не выбрана',row.teeth?.join(', ')].filter(Boolean).join(' · ')}{row.work_count>1?' и ещё '+(row.work_count-1):''}</p>
              <div className="flex flex-wrap items-center gap-x-3 text-muted-foreground">
                <time dateTime={row.updated_at}>{date(row.updated_at,true)}</time>
                <DraftSource row={row}/>
              </div>
            </div>
            {current?<span className="text-primary">Открыт сейчас</span>:
              <Button asChild size="sm" variant="outline" className="max-lg:min-h-11">
                <a href={draftLink(row.draft_id)}>Продолжить</a>
              </Button>}
          </div>
        })}
      </div>}
    {data.count>20&&<div className="flex flex-wrap items-center justify-between gap-2 text-sm">
      <Button type="button" variant="outline" disabled={data.page===1} onClick={()=>setPage(data.page-1)}>Назад</Button>
      {data.page} из {Math.ceil(data.count/20)}
      <Button type="button" variant="outline" disabled={data.page*20>=data.count} onClick={()=>setPage(data.page+1)}>Далее</Button>
    </div>}
  </>}</Result>
}

export function DraftSwitcher({active,disabled=false,inline=false}) {
  const [open,setOpen]=useState(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild>
      <Button type="button" variant="outline" size={inline?'sm':'default'} className="max-lg:min-h-11" disabled={disabled}>
        <Files/>Мои черновики
      </Button>
    </DialogTrigger>
    <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-xl">
      <DialogHeader className="pr-6 text-left">
        <DialogTitle>Мои черновики</DialogTitle>
        <DialogDescription>Видны только вам в этой лаборатории. Сначала показаны последние изменения.</DialogDescription>
      </DialogHeader>
      {open&&<DraftRows active={active}/>}
      <DialogFooter><Button type="button" onClick={startAnother}><Plus/>Новый наряд</Button></DialogFooter>
    </DialogContent>
  </Dialog>
}

// Keep the editable body out of browser storage. Serialize saves and replay a lost
// response with the same request ID before sending a newer revision.
const encode=value=>JSON.stringify(value,(_,v)=>v&&typeof v==='object'&&!Array.isArray(v)
  ?Object.fromEntries(Object.keys(v).sort().map(key=>[key,v[key]])):v)

export function editor(initial,csrf,notify,action='journal-draft-save') {
  let saved=encode(initial.body||{})
  let timer,sending,retry
  const draft={
    current:initial.body||{},id:initial.draft_id,revision:initial.revision,at:initial.updated_at,error:'',conflict:false,busy:false,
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
          retry??={data:{draft_id:draft.id,revision:draft.revision,separate:!draft.revision,body:draft.current},requestId:crypto.randomUUID()}
          const result=await api(action,{},{csrf,...retry})
          draft.id=result.draft_id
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
  useEffect(()=>{
    // Replace the source shortcut only after saving, without remounting an edited form.
    if (draft.id&&window.location.hash.split('?')[0]==='#/journal/new')
      window.history.replaceState(window.history.state,'',draftLink(draft.id))
  },[draft.id])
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
      await api('journal-draft-clear',{},{csrf,data:{draft_id:draft.id,revision:draft.revision}})
      startAnother()
    } catch (error) {
      draft.error=error.message
      draft.conflict=true
      draft.lock(false)
    }
  }
  const controls=<div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
    <span role="status">{draft.status()}</span>
    <DraftSwitcher inline active={draft.id} disabled={draft.busy||draft.dirty()||!!draft.error}/>
    {(draft.revision||draft.dirty())&&<Button type="button" size="sm" variant="outline" className="max-lg:min-h-11"
      disabled={!draft.ready()} onClick={startAnother}>Отложить и начать новый</Button>}
    {draft.conflict?<Button className="h-auto whitespace-normal" variant="outline" type="button" onClick={()=>reload(draft.id)}>Отбросить мой ввод и загрузить сохранённое</Button>:
      draft.error?<Button variant="outline" type="button" onClick={draft.flush}>Повторить сохранение</Button>:
      draft.revision&&<DeleteDraft disabled={!draft.ready()} onDelete={clear}/>}
    <Problem>{draft.error}</Problem>
  </div>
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
  const {params}=props
  const [selected,select]=useState(params.get('draft'))
  const query=selected?{draft:selected}:params.has('incoming')?{incoming:params.get('incoming')}:
    params.has('pickup')?{pickup:params.get('pickup')}:params.has('work')||params.has('fresh')?{fresh:1}:{}
  const saved=useQuery('journal-draft',query)
  if (saved.status===404) return <section className="panel space-y-4 p-5"><Problem>{saved.error}</Problem><DraftSwitcher/></section>
  return <Result state={saved}>{initial=><SavedForm key={initial.draft_id} {...props} initial={initial}
    params={initial.body?new URLSearchParams():params}
    reload={id=>id&&id!==selected?select(id):saved.refresh()}/>}</Result>
}
