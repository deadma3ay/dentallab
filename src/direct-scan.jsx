import { useState } from 'react'
import { Paperclip } from 'lucide-react'
import { useFileDrop } from '@/components/ui/file-picker'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { AssignmentPreview, Receipt, ReceivedFiles, recipient, status } from './incoming-scans'
import { hasWork } from './journal-works'
import { date, Problem, Result } from './ui'

function matches(row,fixed) {
  return ['clinic','branch','doctor'].every(key=>!fixed[key]||!row[key+'_id']||row[key+'_id']===fixed[key])
}

function InboxChoice({direct}) {
  const [page,setPage]=useState(1)
  const state=useQuery('journal-scans',{page})
  return <Result state={state}>{data=>{
    const rows=data.rows.filter(row=>!row.order_id&&matches(row,direct.fixed))
    return <div className="space-y-3 text-sm">
      {!rows.length&&<p>На этой странице нет подходящих комплектов.</p>}
      {rows.map(row=><button type="button" className="block w-full space-y-1 rounded-lg border p-4 text-left hover:bg-muted [overflow-wrap:anywhere]"
        key={row.id} onClick={()=>direct.review(row.id,false)}>
        <strong className="block">{recipient(row)}</strong>
        <span className="block text-muted-foreground">{row.sender} · {date(row.created_at,true)}</span>
        <span className="block text-primary">{status(row)}</span>
      </button>)}
      <div className="flex flex-wrap gap-2">
        {page>1&&<Button type="button" variant="outline" onClick={()=>setPage(page-1)}>Назад</Button>}
        {data.more&&data.open>page*25&&<Button type="button" variant="outline" onClick={()=>setPage(page+1)}>Дальше</Button>}
      </div>
    </div>
  }}</Result>
}

function ConfirmScan({row,draft,csrf,direct}) {
  const existing=useQuery('journal-draft',{incoming:row.id})
  const save=useMutation(csrf)
  const saved=direct.fixed
  const works=saved.works||[]
  const filled=works.length>1||works.some(w=>hasWork(w)||w.input!=='digital'||w.work_content||w.requires_implant||w.quantity!=='1')||
    !!Object.keys(saved.plan||{}).length
  const proposed=!!row.proposal.works.length
  const open='#/journal/new?incoming='+row.id
  async function attach(replace) {
    if (!draft.ready()) return
    direct.lock(true)
    try {
      await save.send('journal-draft-save',{
        draft_id:draft.id,revision:draft.revision,
        attach_incoming:{id:row.id,revision:row.revision,replace,proposal_version:row.proposal_version},
      },()=>{window.location.hash=open})
    } finally {direct.lock(false)}
  }
  return <div className="min-w-0 space-y-4 text-sm [overflow-wrap:anywhere]">
    <strong className="block">{recipient(row)}</strong>
    <p className="whitespace-pre-wrap">{row.assignment}</p>
    <ReceivedFiles row={row}/>
    <Result state={existing}>{data=>data.draft_id?<div className="space-y-4">
      <p>Комплект уже есть в ваших черновиках.{draft.id&&' Текущий ввод сохранён отдельно.'}</p>
      <Button asChild><a href={'#/journal/new?draft='+data.draft_id}>Открыть черновик со сканами</a></Button>
    </div>:<>
      <div className={filled?'grid gap-3 sm:grid-cols-2':''}>
        {filled&&<AssignmentPreview works={works} due={saved.due} title="Мой черновик"/>}
        <AssignmentPreview {...row.proposal} title="Задание врача"/>
      </div>
      {draft.id?<div className="space-y-4">
        {filled&&proposed&&<p>Замена удалит прежние работы, их параметры и план получения образцов. Введённый срок сохранится.</p>}
        {saved.due&&row.proposal.due&&saved.due!==row.proposal.due&&<p className="text-amber-800">Сроки различаются. В наряде останется {date(saved.due)}.</p>}
        <Problem>{save.error}</Problem>
        <div className="flex flex-wrap gap-3 max-sm:[&>button]:w-full">
          <Button type="button" disabled={!draft.ready()} onClick={()=>attach(!filled&&proposed)}>
            {filled?'Оставить мои работы':proposed?'Заполнить из задания':'Прикрепить сканы'}</Button>
          {filled&&proposed&&<Button type="button" variant="outline" disabled={!draft.ready()} onClick={()=>attach(true)}>Заменить работы по заданию</Button>}
        </div>
      </div>:<Button asChild><a href={open}>Продолжить оформление</a></Button>}
    </>}</Result>
  </div>
}

function Review({selection,draft,csrf,direct}) {
  const state=useQuery('journal-scans',{id:selection.id})
  return <Result state={state}>{row=><div className="min-w-0 space-y-4">
    {selection.duplicate&&<p role="status" className="rounded-lg bg-muted p-3 text-sm">Комплект уже зарегистрирован. Исходные файлы и задание сохранены без изменений.</p>}
    {row.order_id?<Button asChild><a href={'#/journal/'+row.order_id}>Открыть наряд № {row.order_number}</a></Button>:
      !matches(row,direct.fixed)?<Problem>Клиника, врач или филиал не совпадают с нарядом.</Problem>:
      row.ready?<ConfirmScan row={row} draft={draft} csrf={csrf} direct={direct}/>:
      <Receipt key={row.revision} row={row} csrf={csrf} direct={direct}/>}
    <a className="table-link block text-sm" href={'#/messages/incoming?scan='+row.id}>Открыть во входящих</a>
  </div>}</Result>
}

export function DirectScan({draft,csrf,selection,select,disabled}) {
  const close=()=>{if (!draft.busy) select(null)}
  const drop=useFileDrop(files=>select({files:Array.from(files)}),disabled)
  const direct={
    fixed:draft.current,files:selection?.files,lock:draft.lock,pending:disabled,
    review(id,duplicate,start=false) {
      if (start&&!draft.id) window.location.hash='#/journal/new?incoming='+id
      else select({id,duplicate,step:(selection?.step||0)+1})
    },
  }
  return <Dialog open={!!selection} onOpenChange={open=>open?select({}):close()}>
    <DialogTrigger asChild>
      <Button type="button" variant="outline" data-file-trigger="" {...drop} disabled={disabled}><Paperclip/>Прикрепить сканы</Button>
    </DialogTrigger>
    <DialogContent className="max-h-[92svh] overflow-y-auto p-4 sm:max-w-2xl sm:p-6" showCloseButton={!draft.busy}
      onDragOver={e=>{if (e.dataTransfer.types.includes('Files')) e.preventDefault()}}
      onDrop={e=>e.preventDefault()}>
      <DialogHeader className="pr-6 text-left">
        <DialogTitle>{selection?.id?'Проверка комплекта':selection?.inbox?'Из входящих':'Прикрепить сканы'}</DialogTitle>
        <DialogDescription>{selection?.id?'Сверьте получателя, задание и файлы перед привязкой.':
          selection?.inbox?'Здесь показаны подходящие комплекты без наряда.':
          selection?.files?.length?'Комплект сохранится во входящих лаборатории.':
          'Перетащите файлы в форму или выберите их с диска. Комплект сохранится во входящих лаборатории.'}</DialogDescription>
      </DialogHeader>
      {selection&&(selection.id?<Review key={selection.step} {...{selection,draft,csrf,direct}}/>:
        selection.inbox?<InboxChoice direct={direct}/>:<>
          {!selection.files?.length&&<Button type="button" className="justify-self-start" variant="outline" disabled={draft.busy} onClick={()=>select({inbox:true})}>Выбрать из входящих</Button>}
          <Receipt direct={direct} csrf={csrf}/>
        </>)}
      {selection?.inbox&&<Button type="button" variant="outline" onClick={()=>select({})}>К загрузке файлов</Button>}
    </DialogContent>
  </Dialog>
}
