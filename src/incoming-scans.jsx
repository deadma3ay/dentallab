import { lazy, Suspense, useEffect, useState } from 'react'
import { Download, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { api, useQuery } from './api'
import { Choice, Field, Heading, Problem, Result, date } from './ui'

const ScanView=lazy(()=>import('./scan-view').then(m=>({default:m.ScanView})))
const inbox='#/messages/incoming'
const path=id=>inbox+'?scan='+encodeURIComponent(id)
const channels={manual:'Вручную',mail:'Почта',whatsapp:'WhatsApp'}
export const recipient=row=>[row.clinic_name,row.branch_name,row.doctor_name].filter(Boolean).join(' · ')
const options=rows=>rows.map(r=>[r.id,rows.some(v=>v.name===r.name&&v.id!==r.id)?[r.name,r.inn||r.address||r.specialty,r.id.slice(0,6)].filter(Boolean).join(' · '):r.name])

export function status(row) {
  if (row.order_id) return 'Наряд № '+row.order_number
  if (row.expired) return 'Ссылка истекла'
  if (!row.expected) return 'Ожидает скачивания'
  if (row.received<row.expected) return 'Получено '+row.received+' из '+row.expected
  if (!row.assigned) return 'Нужно задание врача'
  return 'К проверке'
}

function Queue({page}) {
  const state=useQuery('journal-scans',{page},45000)
  return <section className="panel divide-y" aria-label="Входящие сканы">
    <Result state={state}>{data=><>
      <div className="flex flex-wrap items-center justify-between gap-2 p-4">
        <h2 className="font-semibold">Ожидают приёмки · {data.open}</h2>
        <Button asChild><a href={path('new')}><Plus/>Добавить вручную</a></Button>
      </div>
      {!data.rows.length&&<p className="p-5 text-sm text-muted-foreground">Здесь появятся комплекты сканов, перенесённые из переписки с врачом.</p>}
      {data.rows.map(r=><a key={r.id} href={path(r.id)} className="grid gap-2 p-4 text-sm hover:bg-muted/50 sm:grid-cols-[1fr_auto]">
        <span className="min-w-0 space-y-1 [overflow-wrap:anywhere]">
          <strong className="block">{recipient(r)}</strong>
          <span className="block text-muted-foreground">{channels[r.channel]} · {r.sender}</span>
        </span>
        <span className="space-y-1 sm:text-right">
          <span className="block font-medium text-primary">{status(r)}</span>
          <span className="block text-muted-foreground">{date(r.created_at,true)}</span>
        </span>
      </a>)}
      {(page>1||data.more)&&<div className="flex gap-2 p-4">
        {page>1&&<Button asChild variant="outline"><a href={inbox+'?page='+(page-1)}>Назад</a></Button>}
        {data.more&&<Button asChild variant="outline"><a href={inbox+'?page='+(page+1)}>Дальше</a></Button>}
      </div>}
    </>}</Result>
  </section>
}

export function ReceivedFiles({row}) {
  const [selected,select]=useState(null)
  const files=row.files.map(f=>({...f,version_id:f.id,incoming:row.id}))
  const viewing=files.find(f=>f.id===selected)
  return <div className="space-y-2">
    {viewing&&row.viewer&&<Dialog open onOpenChange={open=>{if(!open) select(null)}}>
      <Suspense fallback={<DialogContent><DialogTitle>Загружаем просмотр модели…</DialogTitle></DialogContent>}>
        <ScanView first={viewing} files={files}/>
      </Suspense>
    </Dialog>}
    {files.map(f=><div key={f.id} className="flex flex-wrap items-center gap-2 rounded-lg border p-2 text-sm">
      <span className="min-w-0 grow basis-full [overflow-wrap:anywhere] sm:basis-28">{f.title}.{f.format}</span>
      {row.viewer&&<Button type="button" size="sm" variant="outline" onClick={()=>select(f.id)}>Открыть 3D</Button>}
      <Button asChild variant="outline" size="sm"><a href={'/api.php?action=journal-scan-download&incoming='+row.id+'&id='+f.id}>
        <Download/>Скачать</a></Button>
    </div>)}
  </div>
}

const matchReason={1:'Реквизиты клиники',2:'Телефон филиала',3:'Имя врача',4:'По принятому наряду'}

function SenderMatches({sender,csrf,choose}) {
  const params={sender}
  const result=useQuery('journal-scan-match',params,0,csrf)
  if (result.error) return <p className="text-sm text-muted-foreground">Не удалось сверить отправителя. Выберите клинику вручную.</p>
  if (result.dataKey!==JSON.stringify(params)||!result.data?.rows.length) return null
  return <section className="space-y-2 text-sm" aria-label="Совпадения по отправителю">
    <p className="font-medium">{result.data.rows.length>1?'Уточните получателя':'Возможное совпадение'}</p>
    <div className="grid gap-3 sm:grid-cols-2">{result.data.rows.map((row,i)=>
      <Button key={i} variant="outline" type="button" className="h-auto min-w-0 items-start flex-col gap-1 whitespace-normal py-3 text-left [overflow-wrap:anywhere]"
        onClick={()=>choose(row.clinic_id,row.branch_id,row.doctor_id)}>
        <span className="max-w-full">{recipient(row)}</span>
        <span className="max-w-full font-normal text-muted-foreground">
          {[matchReason[row.priority],row.address,row.specialty,row.inn&&'ИНН '+row.inn].filter(Boolean).join(' · ')}
        </span>
      </Button>)}</div>
    {result.data.more&&<p className="text-muted-foreground">Показаны первые шесть совпадений. Весь список клиник доступен ниже.</p>}
  </section>
}

function Sender({rows,sender,csrf,clinic,setClinic,branch,setBranch,doctor,setDoctor,setSuggested,fixed}) {
  const [query,search]=useState('')
  const term=sender.trim()
  useEffect(()=>{
    if (clinic||term.length<3) return
    const handle=setTimeout(()=>search(term),400)
    return ()=>clearTimeout(handle)
  },[term,clinic])
  function pick(id,site='',person='',suggested=false) {
    setClinic(id)
    setBranch(site||'')
    setDoctor(person||'')
    setSuggested(suggested)
  }
  return <>
    {!clinic&&term.length>=3&&term===query&&<SenderMatches sender={query} csrf={csrf}
      choose={(id,site,person)=>pick(id,site,person,true)}/>}
    <Choice label="Клиника" disabled={!!fixed?.clinic} options={options(rows)} value={clinic} onValueChange={id=>pick(id)}/>
    {clinic&&<Recipient key={clinic} {...{clinic,branch,setBranch,doctor,setDoctor,fixed}}/>}
  </>
}

function Recipient({clinic,branch,setBranch,doctor,setDoctor,fixed}) {
  const branches=useQuery('clinic-branches',{clinic})
  const doctors=useQuery('clinic-doctors',{clinic})
  return <div className="grid gap-4 sm:grid-cols-2">
    <Result state={branches}>{rows=>rows.length?
      <Choice label="Филиал" disabled={!!fixed?.branch} options={options(rows)} value={branch} onValueChange={setBranch}/>:<p className="text-sm">Без филиала</p>}</Result>
    <Result state={doctors}>{rows=>rows.length?
      <Choice label="Врач" disabled={!!fixed?.doctor} placeholder="Уточнить при приёмке" options={options(rows)} value={doctor} onValueChange={setDoctor}/>:null}</Result>
  </div>
}

async function hashes(files) {
  if (files.length>20||files.reduce((total,file)=>total+file.size,0)>209715200)
    throw Error('Комплект может содержать до 20 файлов общим размером до 200 МБ.')
  const list=[]
  for (const file of files) {
    if (!/\.(stl|ply|obj)$/i.test(file.name)||!file.size||file.size>20971520) throw Error('Выберите файлы STL, PLY или OBJ до 20 МБ каждый.')
    const digest=await crypto.subtle.digest('SHA-256',await file.arrayBuffer())
    list.push(Array.from(new Uint8Array(digest),n=>n.toString(16).padStart(2,'0')).join(''))
  }
  if (list.length!==new Set(list).size) throw Error('В комплекте есть одинаковые файлы. Уберите повторы.')
  return list
}

const workTypes={bridge:'Мост',model:'Модель без зубов',single:'Отдельные изделия',kit:'Комплект',repair:'Ремонт'}

export function AssignmentPreview({works,due,warnings=[],title}) {
  return <section className="space-y-3 rounded-lg border bg-muted/30 p-4 text-sm [overflow-wrap:anywhere]">
    <h3 className="font-semibold">{title}</h3>
    {works.map((work,index)=><div className="space-y-1" key={work.key||index}>
      <p className="font-medium">{works.length>1&&(index+1)+'. '}{work.item?.name||'Работу нужно выбрать'}
        {work.item?.sku&&' · '+work.item.sku}</p>
      <p>{[workTypes[work.kind],work.fdi_entry||work.teeth?.length?'FDI '+(work.fdi_entry||work.teeth.join(', ')):'',
        work.shade&&'Оттенок '+work.shade,work.material||work.item?.material,work.implant_system].filter(Boolean).join(' · ')}</p>
    </div>)}
    {due&&<p>Срок · {date(due)}</p>}
    {!!warnings.length&&<ul className="space-y-1 text-amber-800">{warnings.map((line,i)=><li key={i}>{line}</li>)}</ul>}
  </section>
}

function RequestText({expired}) {
  const message=expired?'Здравствуйте! Срок действия ссылки на сканы истёк. Пришлите, пожалуйста, новую ссылку на комплект.':
    'Здравствуйте! Получили сканы. Пришлите, пожалуйста, задание по каждой работе. Укажите точное название из прайса или артикул.\n\nРабота: \nЗубы FDI: \nМатериал: \nОттенок: \nСрок: дд.мм.гггг'
  const [note,setNote]=useState('')
  return <div className="space-y-2 rounded-lg border bg-muted/40 p-3 text-sm">
    <strong>{expired?'Нужна новая ссылка':'Нет задания врача'}</strong>
    <p className="whitespace-pre-line">{message}</p>
    <Button size="sm" variant="outline" type="button" onClick={async()=>{
      try { await navigator.clipboard.writeText(message);setNote('Скопировано. Отправьте запрос в переписку с врачом.') }
      catch { setNote('Выделите и скопируйте текст выше.') }
    }}>Скопировать запрос</Button>
    {note&&<p role="status">{note}</p>}
  </div>
}

export function Receipt({csrf,row,refresh,duplicate,direct}) {
  const clinics=useQuery('clinics')
  const [sender,setSender]=useState('')
  const [suggested,setSuggested]=useState(false)
  function changeSender(value) {
    setSender(value)
    if (suggested) {
      setClinic('')
      setBranch('')
      setDoctor('')
      setSuggested(false)
    }
  }
  const [channel,setChannel]=useState(direct?'manual':'mail')
  const [message,setMessage]=useState('')
  const [clinic,setClinic]=useState(direct?.fixed.clinic||'')
  const [branch,setBranch]=useState(direct?.fixed.branch||'')
  const [doctor,setDoctor]=useState(direct?.fixed.doctor||'')
  const [assignment,setAssignment]=useState(row?.assignment||'')
  const [link,setLink]=useState(row?.expired?'':row?.source_url||'')
  const [files,setFiles]=useState(direct?.files||[])
  const [progress,setProgress]=useState('')
  const [failure,setFailure]=useState('')
  const [saved,setSaved]=useState(null)
  const [replace,setReplace]=useState(false)
  const dirty=row&&(row.assignment!==assignment||files.length||!row.complete&&link!==(row.expired?'':row.source_url))
  const post=(action,data)=>api('journal-scan-'+action,{},{data,csrf})
  async function submit(expire=false) {
    if (progress||row?.order_id||direct?.pending) return
    direct?.lock(true)
    setProgress('Проверяем комплект…')
    setFailure('')
    let id=row?.id
    try {
      const chosen=expire?[]:await hashes(files)
      let revision=row?.revision
      if (!id) {
        const created=await post('register',{channel,sender,message_id:direct&&channel==='manual'?'':message,clinic,branch,doctor,assignment,source_url:link,manifest:chosen})
        id=created.id
        if (created.duplicate) {
          if (direct) direct.review(id,true)
          else window.location.hash=path(id)+'&duplicate=1'
          return
        }
        if (chosen.length) revision=(await api('journal-scans',{id})).revision
      } else {
        const previous=row.files.map(f=>f.sha256)
        const manifest=!row.manifest.length||replace?[...new Set([...previous,...chosen])]:row.manifest
        if (chosen.some(hash=>!manifest.includes(hash))) throw Error('Выберите недостающие файлы или исправьте состав комплекта.')
        const change={id,revision,assignment,manifest}
        if (expire) change.expired=true
        else if (!row.complete&&link) Object.assign(change,{source_url:link,expired:false})
        revision=(await post('update',change)).revision
      }
      for (let index=0;index<chosen.length;index++) {
        if (row?.files.some(f=>f.sha256===chosen[index])) continue
        setProgress('Загружаем файл '+(index+1)+' из '+chosen.length+'…')
        const data=new FormData()
        data.set('incoming',id)
        data.set('revision',revision)
        data.set('mesh',files[index])
        revision=(await post('upload',data)).revision
      }
      if (direct) direct.review(id,false,!row&&chosen.length>0&&!!assignment.trim())
      else if (row) refresh()
      else window.location.hash=path(id)
    } catch (error) {
      setFailure(error.message)
      if (id) setSaved(id)
    } finally {setProgress('');direct?.lock(false)}
  }
  return <form className={direct?'min-w-0 space-y-5':'panel max-w-3xl space-y-4 p-4 sm:p-5'}
    onDragOver={e=>{if (direct&&e.dataTransfer.types.includes('Files')) e.preventDefault()}}
    onDrop={e=>{
      if (!direct||!e.dataTransfer.files.length) return
      e.preventDefault()
      e.stopPropagation()
      if (!progress&&!row?.complete&&!row?.expired) setFiles([...files,...Array.from(e.dataTransfer.files)])
    }} onSubmit={e=>{e.preventDefault();submit()}}>
    {duplicate&&<p role="status" className="rounded-lg bg-muted p-3 text-sm">Комплект уже зарегистрирован. Открыта исходная карточка. Проверьте задание и наличие всех файлов.</p>}
    <fieldset className="min-w-0 space-y-4" disabled={!!progress}>
      {row?<div className="space-y-2">
        <h2 className="font-semibold [overflow-wrap:anywhere]">{recipient(row)}</h2>
        <p className="text-sm text-muted-foreground [overflow-wrap:anywhere]">{channels[row.channel]} · {row.sender} · {date(row.created_at,true)}</p>
        <p className="text-sm font-medium">{row.complete?'Получено файлов · '+row.files.length:row.expired?'Ссылка истекла':row.manifest.length?'Получено '+row.files.length+' из '+row.manifest.length:'Ожидает скачивания'}</p>
        <ReceivedFiles row={row}/>
      </div>:<>
        <div className="grid gap-4 sm:grid-cols-2">
          <Choice label="Канал" options={Object.entries(channels)} value={channel} onValueChange={setChannel}/>
          <Field label="Отправитель" placeholder="Почта, телефон или имя" value={sender} maxLength={160} required onChange={e=>changeSender(e.target.value)}/>
        </div>
        {(!direct||channel!=='manual')&&<Field label="Идентификатор сообщения" placeholder="Если известен" value={message} maxLength={512} onChange={e=>setMessage(e.target.value)}/>}
        <Result state={clinics}>{rows=><Sender rows={rows} fixed={direct?.fixed} {...{sender,csrf,clinic,setClinic,branch,setBranch,doctor,setDoctor,setSuggested}}/>}</Result>
        {(!direct?.fixed.clinic||!direct.fixed.branch)&&<p className="text-sm text-muted-foreground">Проверьте клинику и филиал. После регистрации они закрепляются за комплектом.</p>}
      </>}
      <div className="field">
        <Label htmlFor="assignment">Задание врача</Label>
        <Textarea id="assignment" maxLength={2000} value={assignment} readOnly={!!row?.order_id} onChange={e=>setAssignment(e.target.value)}
          placeholder="Вид работы, номера зубов, материал, оттенок, срок. Без ФИО пациента."/>
      </div>
      {!row?.order_id&&<details className="space-y-2 text-sm text-muted-foreground">
        <summary className="cursor-pointer">Как заполнить наряд из текста</summary>
        <p>Укажите каждое поле с новой строки. Для следующей работы начните с названия или артикула. Срок для всего наряда укажите один раз.</p>
        <p className="whitespace-pre-line rounded-lg border p-3">{'Артикул: ZR-CROWN\nЗубы FDI: 11, 12\nОттенок: A2\nМатериал: Цирконий\nСрок: дд.мм.гггг'}</p>
        <p>Работа подбирается по точному названию или артикулу. Проверьте результат перед приёмкой.</p>
      </details>}
      {row?.ready&&!dirty&&row.proposal&&<AssignmentPreview {...row.proposal} title="Данные для нового наряда"/>}
      {row&&!row.order_id&&!assignment.trim()&&<RequestText/>}
      {row?.expired&&<RequestText expired/>}
      {!row?.complete&&<>
        {(!row||row.source_url)&&<>
          {(!direct||!!row||!files.length||link)&&<Field type="url" label={row?.expired?'Новая ссылка':'Ссылка на комплект'} placeholder="https://" value={link} maxLength={2048} onChange={e=>setLink(e.target.value)}/>}
          {row?.source_url&&!row.expired&&<div className="flex flex-wrap items-center gap-3 text-sm">
            <a className="table-link [overflow-wrap:anywhere]" href={row.source_url} target="_blank" rel="noopener noreferrer">Открыть ссылку отправителя</a>
            <Button type="button" variant="outline" onClick={()=>submit(true)}>Ссылка истекла</Button>
          </div>}
        </>}
        {direct&&files.length>0?<div className="space-y-2 rounded-lg border p-3 text-sm [overflow-wrap:anywhere]">
          {files.map((f,i)=><p key={i}>{f.name}</p>)}
          <Button type="button" size="sm" variant="outline" onClick={()=>setFiles([])}>Убрать файлы</Button>
        </div>:(!row?.expired||link)&&<Field type="file" label={row?.manifest.length?'Недостающие файлы':'Файлы сканов'} multiple accept=".stl,.ply,.obj"
          className="min-w-0" onChange={e=>setFiles(Array.from(e.target.files))}/>}
        <p className="text-sm text-muted-foreground">{(!direct||link)&&'Скачайте файлы по ссылке самостоятельно. '}До 20 файлов STL, PLY или OBJ по 20 МБ, всего до 200 МБ. Используйте обезличенные имена.</p>
        {!!row?.manifest.length&&!row.expired&&<Button type="button" variant="outline" onClick={()=>setReplace(!replace)}>
          {replace?'Сохранить прежний состав':'Исправить состав комплекта'}</Button>}
        {replace&&<p className="text-sm">Выберите все недостающие файлы заново. Полученные файлы останутся в комплекте.</p>}
      </>}
    </fieldset>
    <Problem>{failure}</Problem>
    {saved&&<a href={path(saved)} className="table-link block text-sm" onClick={row?e=>{e.preventDefault();refresh()}:undefined}>Открыть сохранённый комплект</a>}
    <div className={direct?'sticky -bottom-4 bg-background py-3 sm:-bottom-6 [&>button]:max-sm:w-full':'flex flex-wrap items-center gap-3'}>
      {row?.order_id?<Button asChild><a href={'#/journal/'+row.order_id}>Открыть наряд № {row.order_number}</a></Button>:
        row?.ready&&!dirty?<Button asChild><a href={'#/journal/new?incoming='+row.id}>Оформить наряд</a></Button>:
        <Button type="submit" disabled={!!progress||direct?.pending||(!row&&(!clinic||!sender.trim()||(!files.length&&!link.trim())))||(row&&!dirty)||replace&&!files.length}>
          {progress||(direct?(files.length||row?.complete)&&assignment.trim()?'Проверить комплект':'Сохранить во входящих':row?'Сохранить изменения':'Зарегистрировать комплект')}</Button>}
      {!progress&&!direct&&<Button asChild variant="outline"><a href={inbox}>К списку</a></Button>}
    </div>
  </form>
}

function Existing({id,csrf,duplicate}) {
  const state=useQuery('journal-scans',{id})
  return <Result state={state}>{row=><Receipt key={row.revision} row={row} refresh={state.refresh} csrf={csrf} duplicate={duplicate}/>}</Result>
}

export function IncomingScans({params,csrf,navigation}) {
  const id=params.get('scan')
  const page=Math.max(1,Number(params.get('page'))||1)
  return <>
    <Heading title={id==='new'?'Новый комплект':id?'Входящий комплект':'Входящие сканы'} back={id?inbox:undefined}
      description="Ручной перенос из переписки с врачом"/>
    {!id&&navigation}
    {!id?<Queue page={page}/>:id==='new'?<Receipt csrf={csrf}/>:<Existing id={id} csrf={csrf} duplicate={params.has('duplicate')}/>}
  </>
}
