import { createContext, useContext, useEffect, useRef, useState } from 'react'
import { CircleCheck, CircleAlert, LoaderCircle, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { transferMesh } from './api'

const Transfers=createContext(null)
export const useCadTransfer=()=>useContext(Transfers)

// Form data and reviewer text live only in this signed-in workspace, across tab changes.
export function CadTransferProvider({ children, csrf }) {
  const [jobs, setJobs]=useState({})
  const active=useRef(new Map())
  const notes=useRef(new Map())
  useEffect(()=>()=>{
    const requests=[...active.current.values()]
    active.current.clear()
    notes.current.clear()
    for (const controller of requests) controller.abort()
  },[])
  function dismiss(order) {
    if (active.current.has(order)) return
    setJobs(current=>{
      const next={...current}
      delete next[order]
      return next
    })
  }
  async function send(order,data,versions) {
    if (active.current.has(order)) return
    const controller=new AbortController()
    active.current.set(order,controller)
    const update=job=>setJobs(current=>({...current,[order]:job}))
    const label=data.get('mesh').name
    const pending=percent=>update({pending:true,label,percent})
    pending(0)
    try {
      const row=await transferMesh(data,csrf,controller.signal,pending)
      if (!controller.signal.aborted) update({label,version:row.version,id:row.id,existing:versions.includes(row.id)})
    } catch (e) {
      if (!controller.signal.aborted) {
        const retry=!e.status||e.status>=500||e.status===429
        update({label,error:e.message,conflict:e.status===409,retry:retry?{data,versions}:null})
      }
    } finally { active.current.delete(order) }
  }
  function attached(order,total) {
    setJobs(current=>({...current,[order]:{total,label:'Файлы в карточке наряда'}}))
  }
  return <Transfers.Provider value={{jobs,send,attached,dismiss,notes:notes.current}}>{children}</Transfers.Provider>
}

function description(job) {
  if (job.total) return 'Загружено сканов · '+job.total+' из '+job.total+' · На проверке'
  if (job.pending) return job.percent===100?'Проверяем содержимое файла…':'Загрузка · '+job.percent+' %'
  if (job.error) return 'Не удалось загрузить исходник'
  return job.existing?'Версия '+job.version+' уже загружена':'Версия '+job.version+' загружена для согласования'
}

export function TransferNotice({ route }) {
  const {jobs,dismiss}=useCadTransfer()
  return Object.entries(jobs).map(([order,job])=>{
    if (route.section==='orders'&&route.id===order&&route.params.get('tab')==='files') return null
    const Icon=job.pending?LoaderCircle:job.error?CircleAlert:CircleCheck
    const params=new URLSearchParams(route.section==='orders'&&route.id===order?route.params:undefined)
    params.set('tab','files')
    return <div key={order} role="status" className="no-print mb-3 flex max-w-3xl items-center gap-3 rounded-lg border bg-card px-4 py-2 text-sm">
      <Icon className={'size-4 shrink-0 '+(job.pending?'animate-spin text-primary':job.error?'text-destructive':'text-green-700')} />
      <a className="min-w-0 flex-1 hover:underline" href={'#/orders/'+order+'?'+params}>
        {description(job)}<span className="block truncate text-muted-foreground">{job.label}</span>
      </a>
      {!job.pending&&<Button size="icon" variant="ghost" aria-label="Скрыть результат загрузки" onClick={()=>dismiss(order)}><X/></Button>}
    </div>
  })
}

export function TransferStatus({ order,onRefresh }) {
  const {jobs,dismiss,send}=useCadTransfer()
  const job=jobs[order]
  if (!job) return null
  return <div className="my-3 flex flex-wrap items-center gap-3 rounded-lg border bg-muted/40 p-3 text-sm" role="status">
    <div className="min-w-0 flex-1 basis-52">
      <div className="font-medium">{description(job)}</div>
      <div className="truncate text-muted-foreground">{job.label}</div>
      {job.pending&&<div className="mt-1">Можно вернуться в журнал. Оставьте вкладку браузера открытой.</div>}
      {job.error&&<div className="mt-1 whitespace-pre-line text-destructive [overflow-wrap:anywhere]">{job.error}</div>}
    </div>
    {job.retry&&<Button variant="outline" type="button" onClick={()=>send(order,job.retry.data,job.retry.versions)}>Повторить загрузку</Button>}
    {job.conflict&&onRefresh&&<Button variant="outline" type="button" onClick={()=>{dismiss(order);onRefresh()}}>Обновить файлы</Button>}
    {!job.pending&&<Button size="icon" variant="ghost" aria-label="Скрыть результат загрузки" onClick={()=>dismiss(order)}><X/></Button>}
  </div>
}
