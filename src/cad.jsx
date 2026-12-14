import { lazy, Suspense, useEffect, useId, useRef, useState } from 'react'
import { Download, Paperclip, Upload } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { cadDownloadUrl, useMutation, useQuery } from './api'
import { TransferStatus, useCadTransfer } from './cad-transfer'
import { ProjectHistory } from './dental-projects'
import { Choice, Empty, Field, Heading, Problem, Result, date, fields } from './ui'

const stateLabels={pending:'На согласовании',approved:'Согласован',rejected:'Отклонён'}
const fileSize=new Intl.NumberFormat('ru-RU',{maximumFractionDigits:1})
const ScanView=lazy(()=>import('./scan-view').then(module=>({default:module.ScanView})).catch(()=>({
  default:()=> <DialogContent><DialogTitle>Просмотр недоступен</DialogTitle>
    <p>Проверьте связь и перезагрузите страницу. Оригинал доступен в списке файлов.</p></DialogContent>,
})))

function ScanPicker({label,disabled,accept}) {
  const id=useId()
  const [name,setName]=useState('')
  return <div className="field min-w-0">
    <Label htmlFor={id}>{label}</Label>
    <div className="flex min-w-0 flex-wrap items-center gap-2">
      <Button asChild variant="outline" className="relative focus-within:ring-2 focus-within:ring-ring">
        <span><Paperclip/>Выбрать файл
          <input id={id} type="file" name="mesh" accept={accept} required disabled={disabled}
            className="absolute -inset-px size-[calc(100%+2px)] cursor-pointer opacity-0" aria-describedby={id+'-name'}
            onChange={event=>setName(event.target.files?.[0]?.name||'')}/>
        </span>
      </Button>
      <span className="min-w-0 text-sm text-muted-foreground [overflow-wrap:anywhere]" id={id+'-name'} aria-live="polite">
        {name||'Файл не выбран'}
      </span>
    </div>
  </div>
}

function ScanRows({data,view,task=false}) {
  return <ul className="divide-y border-y">
      {data.files.map(row=><li key={row.version_id} className="flex flex-wrap items-center justify-between gap-2 py-3">
        <div className="min-w-0 flex-1 basis-44 [overflow-wrap:anywhere]">
          <strong>{row.title}.{row.format}</strong>
          <p className="mt-0.5 text-xs text-muted-foreground">{task?'Версия '+row.version:row.uploaded_by} · {date(row.uploaded_at,true)} · {fileSize.format(row.bytes/1024)} КБ</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {data.viewer&&<Button size="sm" variant="outline" className="max-lg:min-h-11 max-sm:px-2" aria-label={'Открыть 3D · '+row.title+'.'+row.format}
            onClick={()=>view(row.version_id)}>Открыть 3D</Button>}
          <Button size="sm" variant="outline" className="max-lg:min-h-11 max-sm:px-2" asChild><a aria-label={'Скачать '+row.title+'.'+row.format}
            href={cadDownloadUrl(row)}><Download/>Скачать</a></Button>
        </div>
      </li>)}
    </ul>
}

export function TaskScans({task,children}) {
  const result=useQuery('cad-files',{order:task.order_id,task:task.id})
  const [selected,setSelected]=useState(null)
  return <Result state={result}>{data=>{
    const files=data.files.map(file=>({...file,task_id:task.id}))
    const viewing=data.viewer&&files.find(row=>row.version_id===selected)
    const source=data.task_source
    if (!source||(!files.length&&!source.reference)) return <Problem>Скан пока недоступен. Обновите задания и проверьте состояние работы.</Problem>
    return <>
      {viewing&&<Dialog open onOpenChange={open=>{if (!open) setSelected(null)}}>
        <Suspense fallback={<DialogContent><DialogTitle>Загружаем просмотр модели…</DialogTitle></DialogContent>}>
          <ScanView first={viewing} files={files} onSelect={setSelected} />
        </Suspense>
      </Dialog>}
      <p className="text-sm text-muted-foreground">{source.pinned?'Для начатой операции сохранена версия на момент старта.':'Согласовано для этого задания'}</p>
      {files.length?<ScanRows data={{...data,files}} view={setSelected} task/>:
        <p className="break-words rounded-lg border p-3 text-sm [overflow-wrap:anywhere]">Скан в другой программе · {source.reference}</p>}
      {children}
    </>
  }}</Result>
}

function ScanSet({data,orderId,csrf,view,separate,refresh,uploading}) {
  const action=useMutation(csrf)
  const [stale,setStale]=useState(false)
  const [checking,setChecking]=useState(false)
  const count=data.files.length
  const label=count+(count<5?' скана':' сканов')
  const approve=()=>action.send('cad-approve-set',{order:orderId,review_set:data.review_set,confirmed:true},
    refresh,error=>{
      setStale(error.status===409)
      setChecking(!error.status||error.status>=500)
    })
  return <section aria-label="Проверка комплекта" className="min-w-0 space-y-4 rounded-xl border bg-card p-4 text-sm">
    <div>
      <h3 className="font-semibold">На проверке · {label}</h3>
      <p className="mt-1 text-muted-foreground">Проверьте каждый файл. Если нужен другой скан, выберите «По отдельности» и укажите причину отказа.</p>
    </div>
    <ScanRows data={data} view={view}/>
    <Problem>{checking?'Не получили ответ. Проверьте, сохранилось ли решение.':action.error}</Problem>
    <div className="flex flex-wrap gap-2 max-lg:[&>button]:min-h-11 max-sm:[&>button]:w-full">
      {stale?<Button onClick={refresh}>Обновить список</Button>:<>
        <Button onClick={approve} disabled={uploading||action.pending}>
          {action.pending?'Проверяем…':checking?'Проверить решение':'Согласовать '+label}
        </Button>
        <Button variant="outline" onClick={checking?refresh:separate} disabled={action.pending}>
          {checking?'Обновить список':'По отдельности'}
        </Button>
      </>}
    </div>
  </section>
}

export function CadFiles({ orderId,csrf,onChange,staff=false,inline=false }) {
  const result=useQuery('cad-files',{order:orderId})
  const {jobs,send,notes}=useCadTransfer()
  const [separate,setSeparate]=useState(null)
  const job=jobs[orderId]
  const uploading=!!job?.pending
  const [selected,setSelected]=useState(null)
  const latest=useRef(job?.id)
  useEffect(()=>{
    if (latest.current===job?.id) return
    latest.current=job?.id
    if (job?.id) { result.refresh();onChange?.() }
  },[job?.id])
  function upload(event) {
    event.preventDefault()
    const data=new FormData(event.currentTarget)
    if (data.get('series')==='new') data.delete('series')
    data.set('order',orderId)
    send(orderId,data,result.data.files.map(row=>row.version_id))
  }
  return <section className={inline?'min-w-0 space-y-3':'space-y-4 p-5'}>
    {staff&&<Heading title="Исходники наряда" back={'#/production?order='+encodeURIComponent(orderId)} />}
    <TransferStatus order={orderId} onRefresh={()=>{result.refresh();onChange?.()}} />
    <Result state={result}>{data=>{
      const bySeries=new Map()
      for (const row of data.files) {
        if (!bySeries.has(row.id)) bySeries.set(row.id,[])
        bySeries.get(row.id).push(row)
      }
      const groups=[...bySeries.values()]
      const current=groups.map(rows=>rows[0])
      const hasNote=current.some(row=>notes.get(row.version_id))
      const together=data.review_set&&data.review_set!==separate&&!hasNote
      const refresh=()=>{result.refresh();onChange?.()}
      const needsReplacement=rows=>!staff&&data.editable&&rows[0].decision==='rejected'&&!rows.some(v=>v.decision==='approved')
      const rejected=groups.filter(needsReplacement)
      const uploadForm=data.can_upload?<form className="space-y-3 rounded-lg border p-4" onSubmit={upload}>
        <div className={inline?'min-w-0 space-y-3':'form-grid'}>
          {current.length>0&&<Choice label="Исходник" disabled={uploading} name="series" defaultValue="new"
            options={[[ 'new','По имени файла' ],...current.map(row=>[row.id,'Версия · '+row.title+'.'+row.format])]} />}
          <ScanPicker label="Файл STL, PLY или OBJ до 20 МБ" disabled={uploading} accept=".stl,.ply,.obj"/>
        </div>
        <Button type="submit" disabled={uploading}><Upload />{uploading?'Загрузка и проверка…':inline?'Загрузить скан':'Загрузить исходник'}</Button>
      </form>:null
      const viewing=data.viewer&&data.files.find(row=>row.version_id===selected)
      return <>
        {!inline&&<ProjectHistory projects={data.projects} clinic={data.project_clinic} csrf={csrf} refresh={result.refresh}/>}
        {viewing&&<Dialog open onOpenChange={open=>{if (!open) setSelected(null)}}>
          <Suspense fallback={<DialogContent><DialogTitle>Загружаем просмотр модели…</DialogTitle></DialogContent>}>
            <ScanView first={viewing} files={data.files} onSelect={together?setSelected:undefined} />
          </Suspense>
        </Dialog>}
        {!data.can_upload&&data.editable&&<p className="text-sm text-muted-foreground">Проверка файлов временно недоступна. {data.can_review?'Повторите загрузку позже.':'Сообщите владельцу лаборатории.'}</p>}
        {rejected.map(([row])=><section key={row.version_id} aria-label={'Замена '+row.title+'.'+row.format}
          className="min-w-0 space-y-3 rounded-xl border bg-card p-4 text-sm [overflow-wrap:anywhere]">
          <h3 className="font-semibold">Нужна замена · {row.title}.{row.format}</h3>
          <p className="whitespace-pre-line">{row.decision_note}</p>
          {data.can_upload&&<form className="space-y-3" onSubmit={upload}>
            <input type="hidden" name="series" value={row.id}/>
            <input type="hidden" name="replaces" value={row.version_id}/>
            <ScanPicker label={'Исправленный скан · '+row.format.toUpperCase()+' до 20 МБ'}
              disabled={uploading} accept={'.'+row.format}/>
            <p className="text-muted-foreground">Имя файла может отличаться. Версию {row.version+1} проверит владелец лаборатории.</p>
            <Button type="submit" disabled={uploading}><Upload/>Загрузить замену</Button>
          </form>}
        </section>)}
        {together&&<ScanSet key={data.review_set} data={data} orderId={orderId} csrf={csrf}
          uploading={uploading} view={setSelected} separate={()=>setSeparate(data.review_set)} refresh={refresh}/>}
        {data.review_set&&!together&&<Button variant="outline" className="max-lg:min-h-11" onClick={()=>{
          if (current.some(row=>notes.get(row.version_id))) {
            setSeparate('notes')
            return
          }
          setSeparate(null)
        }}>Вернуться к комплекту</Button>}
        {data.review_set&&separate==='notes'&&hasNote&&<p className="text-sm text-muted-foreground">
          Есть комментарий к отдельному скану. Примите решение по нему или очистите комментарий.
        </p>}
        {(data.review_set||rejected.length||inline&&current.length)&&uploadForm?<details>
          <summary className="mb-3 cursor-pointer text-sm font-medium text-primary">{inline?'Добавить ещё один скан':'Загрузить другой исходник'}</summary>
          {uploadForm}
        </details>:uploadForm}
        {!inline&&!current.length&&<Empty title={staff?'Нет согласованных исходников':'Исходники ещё не загружены'} />}
        {!together&&groups.map(rows=>{
          const previous=rows[0].decision==='rejected'?rows.find(row=>row.decision==='approved'):null
          return <Card className="gap-3 shadow-none" key={rows[0].id}>
          <CardHeader><CardTitle className="[overflow-wrap:anywhere]">{rows[0].title}.{rows[0].format}</CardTitle>
            {previous&&<p className="text-sm text-muted-foreground">Замена отклонена. Для работы доступна согласованная версия {previous.version}.</p>}
          </CardHeader>
          <CardContent className="space-y-3">{rows.map(row=>{
            const latest=row.version===row.current_version
            return <article className="space-y-2 border-t pt-3" key={row.version_id}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2">
                  <strong className="text-sm">Версия {row.version}</strong>
                  <Badge variant={latest?'default':'outline'}>{staff?'Версия задания':latest?stateLabels[row.decision]:'История · '+stateLabels[row.decision]}</Badge>
                  {!staff&&previous?.version_id===row.version_id&&<Badge variant="outline">Последняя согласованная</Badge>}
                </div>
                <div className="flex flex-wrap gap-2">
                  {data.viewer&&<Button size="sm" variant="outline" onClick={()=>setSelected(row.version_id)}>Открыть 3D</Button>}
                  <Button asChild size="sm" variant="outline"><a href={'/api.php?action=cad-download&id='+row.version_id}>
                    <Download />Скачать</a></Button>
                </div>
              </div>
              <p className="text-sm text-muted-foreground">{row.uploaded_by} · {date(row.uploaded_at,true)} · {fileSize.format(row.bytes/1024)} КБ</p>
              {staff&&row.assignments?.map(item=><p className="text-sm [overflow-wrap:anywhere]" key={item.task_id}>
                {[item.operation,item.item_name,item.teeth,item.pinned?'Взято в работу':''].filter(Boolean).join(' · ')}
              </p>)}
              {row.decided_at&&<p className="text-sm">{row.decided_by} · {date(row.decided_at,true)}{row.decision_note&&' · '+row.decision_note}</p>}
              {row.affected_names?.length>0&&<p className="text-sm text-muted-foreground">
                Затронутые позиции · {row.affected_names.join(', ')}
              </p>}
              {row.scope_names?.length>0&&<div className="space-y-1 break-words rounded-lg border bg-muted/40 p-3 text-sm">
                <p className="font-medium">Состав замены · {row.scope_names.join(', ')}</p>
                <p className="text-muted-foreground">{row.scoped_by} · {date(row.scoped_at,true)}</p>
                <p>{row.scope_note}</p>
                {latest&&row.decision==='pending'&&<p>Остальные изделия работают по прежней версии. Для изменения состава отклоните замену.</p>}
              </div>}
              {data.can_review&&latest&&row.decision==='pending'&&<ReviewCad row={row} started={data.work_started}
                positions={startedOrScope(data,row)?data.review_positions:null} csrf={csrf} onChange={()=>{result.refresh();onChange?.()}} />}
            </article>
          })}</CardContent>
        </Card>})}
      </>
    }}</Result>
  </section>
}

function startedOrScope(data,row) {
  return data.work_started||row.can_scope||row.review_items
}

function ReviewCad({ row,started,positions,csrf,onChange }) {
  const mutation=useMutation(csrf)
  const {notes}=useCadTransfer()
  const [confirmed,setConfirmed]=useState(false)
  const [scopeConfirmed,setScopeConfirmed]=useState(false)
  const [selected,setSelected]=useState(row.review_items??[])
  const fixed=!!row.review_items
  const scoped=!!row.can_scope&&!fixed
  const selectAtDecision=started||fixed
  return <form className="space-y-3" onSubmit={event=>{
    event.preventDefault()
    const decision=event.nativeEvent.submitter?.value
    if (!decision) return
    const input={id:row.version_id,item_ids:selected,...fields(event.currentTarget)}
    const saved=()=>{notes.delete(row.version_id);onChange()}
    if (decision==='scope') mutation.send('cad-scope',{...input,confirmed:scopeConfirmed},saved)
    else mutation.send('cad-decision',{...input,decision,scoped_at:row.scoped_at,existing_work_confirmed:confirmed},saved)
  }}>
    <Field label={scoped?'Основание выбора или комментарий к решению':'Комментарий к решению'} name="note" maxLength={600} defaultValue={notes.get(row.version_id)??''}
      onChange={event=>notes.set(row.version_id,event.target.value)} />
    {positions&&!fixed&&<fieldset className="min-w-0 space-y-2 rounded-lg border p-3">
      <legend className="px-1 text-sm font-medium">Позиции, которых касается новая версия</legend>
      {positions.map(item=><Label key={item.id} className="min-h-9 gap-2 leading-normal max-lg:min-h-11">
        <Checkbox disabled={item.assigned_delivery} checked={selected.includes(item.id)} onCheckedChange={checked=>{
          setConfirmed(false)
          setScopeConfirmed(false)
          setSelected(values=>checked===true?[...values,item.id]:values.filter(id=>id!==item.id))
        }} />
        <span>{item.name}{item.teeth?' · '+item.teeth:''}
          {item.assigned_delivery?' · Уже передано или назначена доставка':item.quality_checked_at?' · Потребуется повторный контроль':''}</span>
      </Label>)}
      {scoped&&<div className="space-y-2 border-t pt-3">
        <p className="text-sm text-muted-foreground">Если решение нужно отложить, укажите основание и зафиксируйте состав. Остальные изделия смогут продолжить работу по прежней версии.</p>
        <Label className="items-start leading-normal"><Checkbox checked={scopeConfirmed} onCheckedChange={v=>setScopeConfirmed(v===true)} />
          Замена касается только выбранных изделий. Начатые задания по ним встанут на паузу.</Label>
        <Button type="submit" value="scope" variant="outline" className="h-auto min-h-10 whitespace-normal"
          disabled={mutation.pending||!scopeConfirmed||!selected.length}>Зафиксировать состав без согласования</Button>
      </div>}
    </fieldset>}
    {fixed&&<p className="text-sm text-muted-foreground">После решения техник возобновляет задания вручную. У начатой операции сохраняется исходная версия файла.</p>}
    {started&&<Label><Checkbox checked={confirmed} onCheckedChange={value=>setConfirmed(value===true)} />
      Проверил, как новая версия влияет на начатые работы
    </Label>}
    <Problem>{mutation.error}</Problem>
    <div className="flex flex-wrap gap-2">
      <Button type="submit" value="approved" disabled={mutation.pending||(started&&!confirmed)||(selectAtDecision&&Boolean(positions)&&selected.length===0)||(scoped&&!started&&selected.length>0)}>
        {scoped&&!started?'Согласовать для всех':'Согласовать'}</Button>
      <Button type="submit" value="rejected" variant="outline" disabled={mutation.pending}>Отклонить</Button>
    </div>
  </form>
}
