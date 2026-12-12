import { lazy, Suspense, useEffect, useRef, useState } from 'react'
import { Download, Upload } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { useMutation, useQuery } from './api'
import { TransferStatus, useCadTransfer } from './cad-transfer'
import { Choice, Empty, Field, Heading, Problem, Result, date, fields } from './ui'

const stateLabels={pending:'На согласовании',approved:'Согласован',rejected:'Отклонён'}
const fileSize=new Intl.NumberFormat('ru-RU',{maximumFractionDigits:1})
const ScanView=lazy(()=>import('./scan-view').then(module=>({default:module.ScanView})).catch(()=>({
  default:()=> <DialogContent><DialogTitle>Просмотр недоступен</DialogTitle>
    <p>Проверьте связь и перезагрузите страницу. Оригинал доступен в списке файлов.</p></DialogContent>,
})))

export function CadFiles({ orderId,csrf,onChange,staff=false }) {
  const result=useQuery('cad-files',{order:orderId})
  const {jobs,send}=useCadTransfer()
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
  return <section className="space-y-4 p-5">
    {staff&&<Heading title="Исходники задания" back="#/production" />}
    <TransferStatus order={orderId} />
    <Result state={result}>{data=>{
      const bySeries=new Map()
      for (const row of data.files) {
        if (!bySeries.has(row.id)) bySeries.set(row.id,[])
        bySeries.get(row.id).push(row)
      }
      const groups=[...bySeries.values()]
      const current=groups.map(rows=>rows[0])
      const viewing=data.viewer&&data.files.find(row=>row.version_id===selected)
      return <>
        {viewing&&<Dialog open onOpenChange={open=>{if (!open) setSelected(null)}}>
          <Suspense fallback={<DialogContent><DialogTitle>Загружаем просмотр модели…</DialogTitle></DialogContent>}>
            <ScanView first={viewing} files={data.files} />
          </Suspense>
        </Dialog>}
        {data.can_upload?<form className="space-y-3 rounded-lg border p-4" onSubmit={upload}>
          <div className="form-grid">
            {current.length>0&&<Choice label="Исходник" disabled={uploading} name="series" defaultValue="new"
              options={[[ 'new','По имени файла' ],...current.map(row=>[row.id,'Версия · '+row.title+'.'+row.format])]} />}
            <Field label="Файл STL, PLY или OBJ до 20 МБ" name="mesh" type="file" disabled={uploading} accept=".stl,.ply,.obj" required />
          </div>
          <Button type="submit" disabled={uploading}><Upload />{uploading?'Загрузка и проверка…':'Загрузить исходник'}</Button>
        </form>:data.editable&&<p className="text-sm text-muted-foreground">Проверка файлов временно недоступна. Сообщите владельцу лаборатории.</p>}
        {!current.length&&<Empty title={staff?'Нет согласованных исходников':'Исходники ещё не загружены'} />}
        {groups.map(rows=>{
          const previous=rows[0].decision==='rejected'?rows.find(row=>row.decision==='approved'):null
          return <Card className="gap-3 shadow-none" key={rows[0].id}>
          <CardHeader><CardTitle>{rows[0].title}.{rows[0].format}</CardTitle></CardHeader>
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
              {row.decided_at&&<p className="text-sm">{row.decided_by} · {date(row.decided_at,true)}{row.decision_note&&' · '+row.decision_note}</p>}
              {row.affected_names?.length>0&&<p className="text-sm text-muted-foreground">
                Затронутые позиции · {row.affected_names.join(', ')}
              </p>}
              {data.can_review&&latest&&row.decision==='pending'&&<ReviewCad row={row} started={data.work_started}
                positions={data.review_positions} csrf={csrf} onChange={()=>{result.refresh();onChange?.()}} />}
            </article>
          })}</CardContent>
        </Card>})}
      </>
    }}</Result>
  </section>
}

function ReviewCad({ row,started,positions,csrf,onChange }) {
  const mutation=useMutation(csrf)
  const {notes}=useCadTransfer()
  const [confirmed,setConfirmed]=useState(false)
  const [selected,setSelected]=useState([])
  return <form className="space-y-3" onSubmit={event=>{
    event.preventDefault()
    const decision=event.nativeEvent.submitter?.value??'approved'
    mutation.send('cad-decision',{id:row.version_id,decision,existing_work_confirmed:confirmed,
      item_ids:selected,...fields(event.currentTarget)},()=>{notes.delete(row.version_id);onChange()})
  }}>
    <Field label="Комментарий к решению" name="note" maxLength={600} defaultValue={notes.get(row.version_id)??''}
      onChange={event=>notes.set(row.version_id,event.target.value)} />
    {positions&&<fieldset className="space-y-2 rounded-lg border p-3">
      <legend className="px-1 text-sm font-medium">Позиции, которых касается новая версия</legend>
      {positions.map(item=><Label key={item.id} className="gap-2">
        <Checkbox disabled={item.assigned_delivery} checked={selected.includes(item.id)} onCheckedChange={checked=>{
          setSelected(values=>checked===true?[...values,item.id]:values.filter(id=>id!==item.id))
        }} />
        <span>{item.name}{item.teeth?' · '+item.teeth:''}
          {item.assigned_delivery?' · В доставке':item.quality_checked_at?' · Потребуется повторный контроль':''}</span>
      </Label>)}
    </fieldset>}
    {started&&<Label><Checkbox checked={confirmed} onCheckedChange={value=>setConfirmed(value===true)} />
      Проверил, как новая версия влияет на начатые работы
    </Label>}
    <Problem>{mutation.error}</Problem>
    <div className="flex flex-wrap gap-2">
      <Button type="submit" value="approved" disabled={mutation.pending||(started&&!confirmed)||(Boolean(positions)&&selected.length===0)}>Согласовать</Button>
      <Button type="submit" value="rejected" variant="outline" disabled={mutation.pending}>Отклонить</Button>
    </div>
  </form>
}
