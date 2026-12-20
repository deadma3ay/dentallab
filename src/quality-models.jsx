import { lazy, Suspense, useId, useRef, useState } from 'react'
import { Box, FolderOpen, Upload, Files, Download, ShieldAlert, Eye, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useFileDrop } from '@/components/ui/file-picker'
import { api, cadDownloadUrl, transferMesh, useQuery } from './api'
import { modelLabels, readQualityProject } from './quality-project'
import { FRAME } from './quality-frame'
import './quality-studio.css'
import { Choice, date, Loading, Problem, Result } from './ui'

const Surface=lazy(()=>import('./scan-view').then(module=>({default:module.QualitySurface})))
const supported='.constructionInfo,.stl,.ply,.obj'

function modelLabel({title,format,layer}) {
  return modelLabels[layer.role]+' · '+title+'.'+format
}

export function QualityModelPreview({files,onReady,teeth,children}) {
  const legacy=files.some(file=>file.layer.frame!==FRAME||!file.layer.registered)
  const downloads=!files[0]?.file&&<details className="qc-downloads">
    <summary><Download/>Исходные файлы · {files.length}</summary>
    <ul className="space-y-2 px-3 py-2 text-sm">{files.map(row=><li key={row.version_id}>
      <a href={cadDownloadUrl(row)} className="table-link break-all">{modelLabel(row)}</a>
    </li>)}</ul>
  </details>
  if (legacy) return <div className="qc-legacy">
    <ShieldAlert className="size-8 text-amber-600"/>
    <h3>Загрузите проект заново</h3>
    <p>В этой версии нет данных для проверки поворота деталей. Совмещение и приёмка отключены. Выберите исходную папку с .constructionInfo и моделями.</p>
    {downloads}{children}
  </div>
  return <Suspense fallback={<Loading/>}><Surface files={files} labels={files.map(modelLabel)} teeth={teeth}
    downloads={downloads} onReady={onReady}>{children}</Surface></Suspense>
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
        <SavedModelDialog item={item} current={result.data.current} replace={()=>setReplacing(true)}/>:
        result.data?<UploadModelDialog order={order} item={item} csrf={csrf} current={result.data.current}
        close={close} cancelUpload={replacing?()=>setReplacing(false):close} refresh={refresh}/>:<DialogContent>
        <DialogHeader><DialogTitle>Комплект 3D</DialogTitle></DialogHeader>
        {result.error?<Problem>{result.error}</Problem>:<Loading/>}
      </DialogContent>)}
    </Dialog>
  </>
}

function SavedModelDialog({item,current,replace}) {
  return <DialogContent className="qc-dialog">
    <DialogHeader className="qc-header">
      <Box/>
      <div><DialogTitle>Комплект 3D</DialogTitle>
        <DialogDescription>{item.name}{item.teeth?' · '+item.teeth:''} · {date(current.published_at,true)}</DialogDescription>
      </div>
      <Button type="button" variant="outline" size="sm" onClick={replace} aria-label="Загрузить новую версию" title="Загрузить новую версию"><Upload/><span>Загрузить новую версию</span></Button>
    </DialogHeader>
    <QualityModelPreview key={current.id} files={current.files} teeth={item.teeth}/>
  </DialogContent>
}

// Directory drops do not populate File.webkitRelativePath. Keep paths local
// so that two exports with the same mesh names never share a file.
const paths=new WeakMap()
const relative=file=>paths.get(file)||file.webkitRelativePath||file.name
const directory=file=>relative(file).slice(0,relative(file).lastIndexOf('/')+1)
async function droppedFiles(entries) {
  const files=[]
  let count=0
  async function visit(entry) {
    if (++count>4000) throw new Error('Выберите только папку одного проекта.')
    if (entry.isFile) {
      if (!/\.(constructioninfo|stl|ply|obj)$/i.test(entry.name)) return
      const file=await new Promise((ok,fail)=>entry.file(ok,fail))
      paths.set(file,entry.fullPath.replace(/^\//,''))
      files.push(file)
    } else if (entry.isDirectory) {
      const reader=entry.createReader()
      while (true) {
        const batch=await new Promise((ok,fail)=>reader.readEntries(ok,fail))
        if (!batch.length) break
        for (const child of batch) await visit(child)
      }
    }
  }
  for (const entry of entries) await visit(entry)
  return files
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
  const manual=useRef(null)
  const drop=useFileDrop(pick,busy)
  async function onDrop(event) {
    const entries=Array.from(event.dataTransfer.items??[],i=>i.webkitGetAsEntry?.()).filter(Boolean)
    if (!entries.some(entry=>entry.isDirectory)) return drop.onDrop(event)
    event.preventDefault()
    event.stopPropagation()
    drop.onDragLeave()
    if (run.current) return
    run.current=true
    setBusy(true)
    try {
      const files=await droppedFiles(entries)
      if (!files.length) throw new Error('В папке нет файлов проекта exocad.')
      run.current=false
      setBusy(false)
      pick(files)
    } catch (problem) {
      setError(problem.message)
      run.current=false
      setBusy(false)
    }
  }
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
      const geometry=files.filter(file=>!file.name.toLowerCase().endsWith('.constructioninfo')&&
        directory(file)===directory(metadata))
      const parsed=await readQualityProject([metadata,...geometry],item.teeth)
      setProject({...parsed,files:parsed.layers.map(row=>({
        file:row.file,version_id:row.name,format:row.name.split('.').at(-1).toLowerCase(),title:row.name.replace(/\.[^.]+$/,''),
        layer:{role:row.role,matrix:row.transform,registered:row.registered,frame:FRAME},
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
          frame:FRAME,source_matrix:JSON.stringify(row.source),matrix:JSON.stringify(row.transform),export_checksum:row.hash})) data.append(key,value)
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
  if (preview&&project) return <DialogContent className="qc-dialog" showCloseButton={false}
    onEscapeKeyDown={event=>{event.preventDefault();setPreview(false)}} onInteractOutside={event=>event.preventDefault()}>
    <DialogHeader className="qc-header"><Eye/><div><DialogTitle>Предпросмотр комплекта</DialogTitle>
      <DialogDescription>{item.name} · {item.teeth}</DialogDescription></div>
      <Button type="button" variant="outline" size="sm" onClick={()=>setPreview(false)}><X/>Назад</Button>
    </DialogHeader>
    <QualityModelPreview files={project.files} teeth={item.teeth}/>
  </DialogContent>
  return <DialogContent className="max-h-[94svh] overflow-y-auto sm:max-w-3xl"
    showCloseButton={false} onEscapeKeyDown={event=>{event.preventDefault();cancel()}}
    onInteractOutside={event=>event.preventDefault()}>
    <DialogHeader><DialogTitle>{current?'Загрузить новую версию':'Комплект 3D'}</DialogTitle>
      <DialogDescription>Изделие {item.name}{item.teeth?' · '+item.teeth:''}.</DialogDescription>
    </DialogHeader>
    <div className="qc-drop" {...drop} onDrop={onDrop}>
      <FolderOpen/>
      <h3>Перетащите папку проекта exocad</h3>
      <p>Или выберите сразу .constructionInfo, готовую реставрацию и сканы обеих челюстей после Merge and Save.</p>
      <div className="flex flex-wrap justify-center gap-2">
        <input id={folder} type="file" webkitdirectory="" multiple className="sr-only" tabIndex={-1} disabled={busy}
          aria-label="Папка проекта exocad" onChange={event=>{pick(event.target.files);event.target.value=''}}/>
        <Button type="button" disabled={busy} onClick={()=>document.getElementById(folder).click()}><FolderOpen/>Выбрать папку</Button>
        <input ref={manual} type="file" accept={supported} multiple hidden disabled={busy}
          onChange={event=>{pick(event.target.files);event.target.value=''}}/>
        <Button type="button" variant="outline" disabled={busy} onClick={()=>manual.current.click()}><Files/>Выбрать файлы</Button>
      </div>
      <p>При выборе папки Windows скрывает файлы. Нажмите «Отправить», чтобы увидеть список здесь.</p>
    </div>
    {selection&&<Choice label="Файл конструкции" placeholder="Выберите .constructionInfo" disabled={busy}
      options={selection.metadata.map((file,index)=>[String(index),relative(file)])}
      onValueChange={value=>loadProject(selection.files,selection.metadata[Number(value)])}/>}
    {project&&<div className="space-y-2">
      <ul className="divide-y rounded-lg border px-3 text-sm">
        {project.files.map(row=><li key={row.version_id} className="flex items-center justify-between gap-2 py-2">
          <span className="break-all">{modelLabel(row)}</span><span className="shrink-0 text-muted-foreground">{(row.file.size/1048576).toFixed(1)} МБ</span></li>)}
      </ul>
      {project.missing.length>0&&<p className="text-sm break-all text-amber-800">Пропущены сканы · {project.missing.map(row=>row.name).join(', ')}. Проверьте формат, наличие файла и однозначность координат в экспорте.</p>}
      <Button type="button" variant="outline" onClick={()=>setPreview(true)} disabled={busy}><Eye/>Предпросмотр комплекта</Button>
    </div>}
    {progress&&<p role="status">{progress}</p>}
    <Problem>{error}</Problem>
    <DialogFooter className="flex-col sm:flex-row">
      <Button type="button" variant="outline" disabled={busy} onClick={cancel}>{current?'Назад к модели':'Закрыть'}</Button>
      <Button type="button" disabled={!project||busy} onClick={upload}><Upload/>{current?'Передать новую версию':'Передать на проверку'}</Button>
    </DialogFooter>
  </DialogContent>
}

export function InspectQualityModel({item,order,onReady,children}) {
  const expected=item.review_source?.model
  const bundle=useQuery('quality-models',{order:order.id,item:item.id})
  if (!expected) return null
  return <Result state={bundle}>{data=>data.current?.id===expected.id?
    <QualityModelPreview key={expected.id} files={data.current.files} teeth={item.teeth} onReady={onReady}>
      {expected.basis_task!==item.review_task&&<Problem>Для этой доработки нужен новый комплект 3D.</Problem>}
      {children}
    </QualityModelPreview>:<Problem>Комплект изменился. Откройте изделие заново.</Problem>}</Result>
}
