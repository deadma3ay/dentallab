import { lazy, Suspense, useId, useRef, useState } from 'react'
import { Box, FolderOpen, Upload } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { FilePicker } from '@/components/ui/file-picker'
import { api, cadDownloadUrl, transferMesh, useQuery } from './api'
import { modelLabels, readQualityProject } from './quality-project'
import { Choice, date, Loading, Problem, Result } from './ui'

const Surface=lazy(()=>import('./scan-view').then(module=>({default:module.QualitySurface})))
const supported='.constructionInfo,.stl,.ply,.obj'

function modelLabel({title,format,layer}) {
  return modelLabels[layer.role]+' · '+title+'.'+format
}

export function QualityModelPreview({files,onReady,teeth}) {
  const hasRestoration=files.some(file=>file.layer.role==='restoration'&&file.layer.registered)
  const upper=files.some(file=>file.layer.role==='upper'&&file.layer.registered)
  const lower=files.some(file=>file.layer.role==='lower'&&file.layer.registered)
  const partial=files.some(file=>!file.layer.registered)
  return <section className="space-y-3" aria-label="Просмотр комплекта">
    <p className="rounded-md border bg-muted px-3 py-2 text-sm" role="status">{hasRestoration&&upper&&lower?
      'Реставрация и обе челюсти совмещены по данным exocad.':
      'Просмотр доступен. Для оценки смыкания нужны подтверждённые слои реставрации и обеих челюстей.'}
      {partial&&' У части слоёв отсутствуют подтверждённые координаты или контрольные данные.'}
    </p>
    <Suspense fallback={<Loading/>}><Surface files={files} labels={files.map(modelLabel)} teeth={teeth} onReady={onReady}/></Suspense>
  </section>
}

export function QualityModelUpload({order,item,csrf,refresh}) {
  const [open,setOpen]=useState(false)
  const [replacing,setReplacing]=useState(false)
  const close=()=>setOpen(false)
  const result=useQuery(open?'quality-models':null,{order,item:item.id})
  return <>
    <Button type="button" variant="outline" onClick={()=>{setReplacing(false);setOpen(true)}}><Box/>Комплект 3D</Button>
    <Dialog open={open} onOpenChange={value=>{if(!value)setOpen(false)}}>
      {open&&(result.data?.current&&!replacing?
        <SavedModelDialog item={item} current={result.data.current} replace={()=>setReplacing(true)} close={close}/>:
        result.data?<UploadModelDialog order={order} item={item} csrf={csrf} current={result.data.current}
        close={close} cancelUpload={replacing?()=>setReplacing(false):close} refresh={refresh}/>:<DialogContent>
        <DialogHeader><DialogTitle>Комплект 3D</DialogTitle></DialogHeader>
        {result.error?<Problem>{result.error}</Problem>:<Loading/>}
      </DialogContent>)}
    </Dialog>
  </>
}

function SavedModelDialog({item,current,replace,close}) {
  return <DialogContent className="max-h-[94svh] overflow-y-auto sm:max-w-[min(94vw,90rem)]">
    <DialogHeader><DialogTitle>Комплект 3D</DialogTitle>
      <DialogDescription>{item.name}{item.teeth?' · '+item.teeth:''} · {date(current.published_at,true)}</DialogDescription>
    </DialogHeader>
    <QualityModelPreview key={current.id} files={current.files} teeth={item.teeth}/>
    <details><summary>Файлы текущей версии</summary><ul className="space-y-1 px-3 py-2 text-sm">
      {current.files.map(row=><li key={row.version_id}><a href={cadDownloadUrl(row)} className="table-link break-all">{modelLabel(row)}</a></li>)}
    </ul></details>
    <DialogFooter>
      <Button type="button" variant="outline" onClick={close}>Закрыть</Button>
      <Button type="button" variant="outline" onClick={replace}><Upload/>Загрузить новую версию</Button>
    </DialogFooter>
  </DialogContent>
}

function UploadModelDialog({order,item,csrf,current,close,cancelUpload,refresh}) {
  const [project,setProject]=useState(null)
  const [selection,setSelection]=useState(null)
  const [draft,setDraft]=useState(null)
  const [error,setError]=useState('')
  const [progress,setProgress]=useState('')
  const [busy,setBusy]=useState(false)
  const [preview,setPreview]=useState(false)
  const folder=useId()
  const run=useRef(false)
  const scope={order,item:item.id}
  async function discard(batch) {
    await api('quality-model-discard',{}, {csrf,data:{...scope,batch}})
    setDraft(null)
  }
  async function loadProject(files,metadata) {
    run.current=true
    setBusy(true)
    setError('')
    setProject(null)
    setPreview(false)
    try {
      if(draft) await discard(draft)
      const directory=file=>file.webkitRelativePath.slice(0,file.webkitRelativePath.lastIndexOf('/')+1)
      const geometry=files.filter(file=>!file.name.toLowerCase().endsWith('.constructioninfo')&&
        (!metadata.webkitRelativePath||directory(file)===directory(metadata)))
      const parsed=await readQualityProject([metadata,...geometry],item.teeth)
      setProject({...parsed,files:parsed.layers.map(row=>({
        file:row.file,version_id:row.name,format:row.name.split('.').at(-1).toLowerCase(),title:row.name.replace(/\.[^.]+$/,''),
        layer:{role:row.role,matrix:row.transform,registered:row.registered},
      }))})
    } catch (problem) {
      setError(problem.message)
    } finally {run.current=false;setBusy(false)}
  }
  function pick(files) {
    const chosen=Array.from(files)
    if (!chosen.length||run.current) return
    const metadata=chosen.filter(file=>file.name.toLowerCase().endsWith('.constructioninfo'))
    setProject(null)
    setPreview(false)
    setSelection(null)
    setError('')
    if (!metadata.length) {
      setError('В выбранных файлах нет .constructionInfo. В exocad завершите Merge and Save, затем выберите папку готового проекта.')
      return
    }
    if (metadata.length===1) {
      loadProject(chosen,metadata[0])
      return
    }
    setSelection({files:chosen,metadata})
  }
  async function upload() {
    if (!project||run.current) return
    run.current=true
    setBusy(true)
    setError('')
    const batch=draft??crypto.randomUUID()
    setDraft(batch)
    try {
      const confirmed=[]
      const cancel=new AbortController()
      for (const [index,row] of project.layers.entries()) {
        const data=new FormData()
        for (const [key,value] of Object.entries({order,item:item.id,batch,layer_role:row.role,
          matrix:JSON.stringify(row.transform),registered:row.registered?'1':'0',export_checksum:row.hash})) data.append(key,value)
        data.append('mesh',row.file)
        const {id}=await transferMesh(data,csrf,cancel.signal,percent=>
          setProgress('Файл '+(index+1)+' из '+project.layers.length+' · '+percent+'%'),'quality-model-upload')
        confirmed.push(id)
      }
      await api('quality-model-publish',{}, {csrf,data:{order,item:item.id,batch,design:project.design,
        files:confirmed,previous:current?.id??null}})
      setDraft(null)
      close()
      refresh?.()
    } catch (problem) {
      setError(problem.message)
    } finally {run.current=false;setBusy(false);setProgress('')}
  }
  async function cancel() {
    if (run.current) return
    if (!draft) return cancelUpload()
    run.current=true
    setBusy(true)
    try {await discard(draft);cancelUpload()}
    catch (problem) {setError(problem.message)}
    finally {run.current=false;setBusy(false)}
  }
  return <DialogContent className="max-h-[94svh] overflow-y-auto sm:max-w-4xl"
    showCloseButton={false} onEscapeKeyDown={event=>{event.preventDefault();cancel()}}
    onInteractOutside={event=>event.preventDefault()}>
    <DialogHeader><DialogTitle>{current?'Загрузить новую версию':'Комплект 3D'}</DialogTitle>
      <DialogDescription>Изделие {item.name}{item.teeth?' · '+item.teeth:''}.</DialogDescription>
    </DialogHeader>
    <div className="space-y-3 rounded-lg border border-dashed p-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="min-w-0 flex-1 basis-64">
          <h3 className="font-semibold">Папка проекта exocad</h3>
          <p className="text-sm text-muted-foreground">Завершите Merge and Save в DentalCAD. Откройте папку проекта и нажмите «Отправить» в системном окне. В этом окне видны только папки. Файлы комплекта появятся здесь.</p>
        </div>
        <input id={folder} type="file" webkitdirectory="" multiple className="sr-only" tabIndex={-1} disabled={busy}
          aria-label="Папка проекта exocad" onChange={event=>{pick(event.target.files);event.target.value=''}}/>
        <Button type="button" disabled={busy} onClick={()=>document.getElementById(folder).click()}><FolderOpen/>Выбрать папку</Button>
      </div>
      <details>
        <summary>Выбрать файлы вручную</summary>
        <div className="space-y-2 px-3 py-2">
          <p className="text-sm text-muted-foreground">Отметьте за один раз .constructionInfo, готовую реставрацию и сканы челюстей. В Windows удерживайте Ctrl при выборе.</p>
          <FilePicker accept={supported} multiple disabled={busy} onAdd={pick} actionLabel="Выберите файлы exocad"/>
        </div>
      </details>
    </div>
    {selection&&<Choice label="Файл конструкции" placeholder="Выберите .constructionInfo" disabled={busy}
      options={selection.metadata.map((file,index)=>[String(index),file.webkitRelativePath||file.name])}
      onValueChange={value=>loadProject(selection.files,selection.metadata[Number(value)])}/>}
    {project&&<div className="space-y-2">
      <ul className="divide-y rounded-lg border px-3 text-sm">
        {project.files.map(row=><li key={row.version_id} className="break-all py-2">{modelLabel(row)}</li>)}
      </ul>
      {project.missing.length>0&&<p className="text-sm text-muted-foreground">Пропущено сканов · {project.missing.length}. Приложите исходные файлы из экспорта, если они нужны для проверки.</p>}
      <Button type="button" variant="outline" onClick={()=>setPreview(!preview)} aria-expanded={preview}>{preview?'Скрыть предпросмотр':'Предпросмотр комплекта'}</Button>
      {preview&&<QualityModelPreview key={project.design} files={project.files} teeth={item.teeth}/>}
    </div>}
    {progress&&<p role="status">{progress}</p>}
    <Problem>{error}</Problem>
    <DialogFooter className="flex-col sm:flex-row">
      <Button type="button" variant="outline" disabled={busy} onClick={cancel}>{current?'Назад к модели':'Закрыть'}</Button>
      <Button type="button" disabled={!project||busy} onClick={upload}><Upload/>{current?'Передать новую версию':'Передать на проверку'}</Button>
    </DialogFooter>
  </DialogContent>
}

export function InspectQualityModel({item,order,onReady}) {
  const [view,setView]=useState(false)
  const expected=item.review_source?.model
  const bundle=useQuery(view?'quality-models':null,{order:order.id,item:item.id})
  if (!expected) return null
  return <div className="space-y-3">
    <Button type="button" onClick={()=>setView(!view)} aria-expanded={view}><Box/>{view?'Скрыть 3D':'Открыть комплект 3D'}</Button>
    {expected.basis_task!==item.review_task&&<Problem>Для этой доработки нужен новый комплект 3D.</Problem>}
    {view&&<Result state={bundle}>{data=>data.current?.id===expected.id?
      <QualityModelPreview key={expected.id} files={data.current.files} teeth={item.teeth} onReady={onReady}/>:
      <Problem>Комплект изменился. Откройте изделие заново.</Problem>}</Result>}
  </div>
}
