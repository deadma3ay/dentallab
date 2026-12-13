import { useState } from 'react'
import { Box, ClipboardCheck } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Choice, Field, Problem, date, fields, rub } from './ui'
import { lotTag } from './labels'
import { estimateLabel, VersionEstimate } from './consumption-source'

const qty=n=>String(Number(n)/1000).replace('.',',')
const size=n=>new Intl.NumberFormat('ru-RU').format(n)+' Б'
const methods=[['mill','Фрезеровка'],['print','Печать']]
const sources=[['report','Отчёт участка'],['measured','Измерение']]
const label=(options,value)=>options.find(([id])=>id===value)?.[1]
const amount=n=>n==null?'нет цены':rub(n)
const lotName=lot=>[lot.label,lotTag(lot.id)].filter(Boolean).join(' · ')
const version=v=>'Версия '+v.revision+' · '+v.format.toUpperCase()+' · '+size(v.bytes)

async function fingerprint(file) {
  const format=file?.name.split('.').pop().toLowerCase()
  if (!file?.size||file.size>104857600||!['stl','ply','obj'].includes(format)) {
    throw new Error('Выберите непустой STL, PLY или OBJ до 100 МБ.')
  }
  const bytes=await file.arrayBuffer()
  const digest=await crypto.subtle.digest('SHA-256',bytes)
  const sha256=Array.from(new Uint8Array(digest),n=>n.toString(16).padStart(2,'0')).join('')
  return {format,bytes:file.size,sha256}
}

export function RunHistory({task}) {
  const versions=task.outputs||[], runs=task.runs||[]
  if (!versions.length) return null
  return <details className="min-w-0 max-w-3xl whitespace-normal text-sm [overflow-wrap:anywhere]">
    <summary className="cursor-pointer py-2 font-medium text-primary">Версии модели ({versions.length}) и запуски ({runs.length})</summary>
    <ul className="divide-y rounded-lg border px-4">
      {runs.map(row=><li className="space-y-1 py-3" key={row.id}>
        <strong>{label(methods,row.method)} · {row.job} · запуск {row.run} · {row.outcome==='failed'?'Брак':'Успешно'}</strong>
        <p>Версия {row.output_revision} · {row.label||lotTag(row.lot_id)}{row.blank&&' · заготовка '+row.blank}</p>
        <p>{label(sources,row.basis)}{row.reference&&' № '+row.reference} · списано {qty(row.quantity)} {task.unit}
          {row.loss>0&&' · потери '+qty(row.loss)+' '+task.unit}</p>
        {row.method==='print'&&<p>Расчёт объёма · изделие {qty(row.product_ml)} мл · поддержки {qty(row.supports_ml)} мл</p>}
        {'cost' in row&&<p>Расчёт стоимости · {amount(row.cost)}</p>}
        {row.blank&&<p>Остаток заготовки сейчас · {qty(row.remaining)} {task.unit}
          {'remaining_cost' in row&&' · '+amount(row.remaining_cost)}</p>}
        {row.reason&&<p>{row.reason}</p>}
        <p className="text-muted-foreground">{row.author} · {date(row.recorded_at,true)}</p>
      </li>)}
      {versions.map(v=><li key={v.id} className="space-y-1 py-3">
        <p>{version(v)} · {date(v.created_at,true)} · {v.author}</p>
        <p>{estimateLabel(v,task.unit)}</p>
        <p className="text-xs text-muted-foreground">SHA-256 · {v.sha256}</p>
      </li>)}
    </ul>
  </details>
}

function ModelForm({task,submit,busy}) {
  const latest=task.outputs?.[0]
  const [value,setValue]=useState('')
  const [basis,setBasis]=useState('')
  const [program,setProgram]=useState('')
  const hasEstimate=value.trim()!==''
  const incomplete=hasEstimate&&(!basis||(basis==='software'&&!program.trim()))
  return <form className="space-y-5" onSubmit={event=>{
    event.preventDefault()
    if (incomplete) return
    const {file}=fields(event.currentTarget)
    const estimate=hasEstimate?{estimate:value.trim(),estimate_basis:basis,
      ...(basis==='software'?{estimate_program:program.trim()}:{})}:{}
    submit(async()=>({...await fingerprint(file),...estimate,previous_revision:latest?.revision||0}))
  }}>
    {latest&&<p className="text-sm">Текущая модель · {version(latest)}</p>}
    <Field type="file" name="file" label="Результат моделирования" accept=".stl,.ply,.obj" required/>
    <p className="text-sm text-muted-foreground">Файл остаётся на компьютере. Сохраним его контрольную сумму, формат и размер.
      Повторный экспорт того же файла сохранит прежнюю версию и оценку.</p>
    <div className="space-y-4">
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label={'Оценка расхода, '+task.unit} name="estimate" inputMode="decimal" placeholder="Необязательно"
          value={value} onChange={event=>setValue(event.target.value)}/>
        {hasEstimate?<Choice label="Источник оценки" required value={basis} onValueChange={setBasis}
          options={[[ 'software','Расчёт программы'],['manual','Оценка сотрудника']]}/>:
          <p className="self-end pb-2 text-sm text-muted-foreground">Норма задания · {qty(task.base_material_quantity??task.required_quantity)} {task.unit}</p>}
      </div>
      {hasEstimate&&basis==='software'&&<Field label="Программа расчёта" required maxLength={100} value={program}
        placeholder="Название программы подготовки" onChange={event=>setProgram(event.target.value)}/>}
      {hasEstimate&&basis==='manual'&&<p className="text-sm text-muted-foreground">В истории будет видно, кто указал оценку.</p>}
    </div>
    <p className="rounded-lg border bg-muted/40 p-3 text-sm">Склад и стоимость наряда не изменятся.
      Для завершения операции понадобится успешный запуск с актуальной версией.</p>
    <DialogFooter>
      <DialogClose asChild><Button type="button" variant="outline" disabled={busy}>Отмена</Button></DialogClose>
      <Button disabled={busy||incomplete}>{busy?'Проверяем файл…':'Сохранить версию'}</Button>
    </DialogFooter>
  </form>
}

function ReportForm({task,submit,busy}) {
  const prev=task.runs?.[0]
  const [method,setMethod]=useState(prev?.method||'mill')
  const [basis,setBasis]=useState('report')
  const [outcome,setOutcome]=useState('done')
  const [confirmed,confirm]=useState(false)
  const lots=task.available_lots||[]
  const latest=task.outputs[0]
  const unit=task.unit
  const milling=method==='mill'
  const failed=outcome==='failed'
  return <form className="space-y-5" onInput={e=>{if (e.target.type!=='checkbox') confirm(false)}} onSubmit={event=>{
    event.preventDefault()
    const data=fields(event.currentTarget)
    submit(()=>({...data,method,basis,outcome,confirmed,output_id:latest.id,loss:data.loss||'0'}))
  }}>
    <div className="space-y-1 rounded-lg border bg-muted/30 p-3 text-sm">
      <p className="font-medium">{version(latest)}</p>
      <p>{task.material} · резерв {qty(task.reserved_quantity)} {unit}</p>
      <VersionEstimate model={latest} task={task}/>
      {prev&&<p>Предыдущий запуск · {prev.job} / {prev.run} · {prev.outcome==='failed'?'брак':'успешно'}</p>}
    </div>
    <div className="grid gap-4 sm:grid-cols-2">
      <Choice label="Технология" value={method} onValueChange={v=>{confirm(false);setMethod(v)}} options={methods}/>
      <Choice label="Результат" value={outcome} onValueChange={v=>{confirm(false);setOutcome(v)}}
        options={[[ 'done','Успешно'],['failed','Брак']]}/>
      <Field name="job" label="Задание участка" required maxLength={64} defaultValue={prev?.job}/>
      <Field name="run" label="Номер запуска" required maxLength={64}/>
      <Choice label="Фактическая партия" name="lot_id" required className="min-w-0 sm:col-span-2"
        defaultValue={lots.length===1?String(lots[0].id):undefined} onValueChange={()=>confirm(false)}
        options={lots.map(l=>[String(l.id),lotName(l)+' · '+qty(l.remaining)+' '+unit+(l.expired?' · срок истёк':'')])}/>
      {milling?<div className="space-y-2 sm:col-span-2">
        <Field name="blank" label="Код заготовки" required maxLength={64}/>
        <p className="text-sm text-muted-foreground">Одна заготовка учитывается отдельной партией. Укажите только долю расхода этого изделия. Система распределит стоимость по количеству.</p>
      </div>:<>
        <Field name="product_ml" label="Объём изделия, мл" inputMode="decimal" required/>
        <Field name="supports_ml" label="Объём поддержек, мл" inputMode="decimal" required/>
      </>}
      <Choice label="Основание расхода" value={basis} onValueChange={v=>{confirm(false);setBasis(v)}} options={sources}/>
      {basis==='report'?<Field name="reference" label="Номер отчёта" required maxLength={120}/>:<div className="hidden sm:block"/>}
      <Field name="quantity" label={'Всего израсходовано, '+unit} inputMode="decimal" required/>
      {failed?<p className="self-end text-sm text-muted-foreground">Весь расход будет учтён как потери.</p>:
        <Field name="loss" label={'Из них потери, '+unit} defaultValue="0" inputMode="decimal"/>}
      <Field name="reason" label="Причина потерь или повтора" className="sm:col-span-2" required={failed||!!prev} maxLength={300}/>
    </div>
    <Label className="items-start leading-5"><Checkbox checked={confirmed} onCheckedChange={v=>confirm(v===true)}/>
      Подтверждаю партию и фактический расход по этому изделию. Материал спишется сразу.</Label>
    <DialogFooter>
      <DialogClose asChild><Button type="button" variant="outline" disabled={busy}>Отмена</Button></DialogClose>
      <Button disabled={busy||!confirmed}>Подтвердить списание</Button>
    </DialogFooter>
  </form>
}

export function Manufacturing({task,pending,run,error}) {
  const [dialog,setDialog]=useState(null)
  const [saving,setSaving]=useState(false)
  const [failure,setFailure]=useState('')
  const [notice,setNotice]=useState('')
  const current=task.outputs?.[0]
  const busy=saving||pending
  const allowed=task.reserved_quantity>0&&task.available_lots?.length&&(!task.equipment||task.equipment.held)
  function show(mode) {
    setFailure('')
    setNotice('')
    // Bind the form to the version the operator actually saw, including on a queue refresh.
    setDialog({mode,task})
  }
  async function submit(build) {
    if (busy) return
    setSaving(true)
    setFailure('')
    try {
      const data=await build()
      const result=await run('production-'+dialog.mode,dialog.task,{...data,material_revision:Number(dialog.task.material_revision)})
      if (!result) {setFailure('Проверьте данные и повторите попытку.');return}
      setDialog(null)
      setNotice(dialog.mode==='output'
        ?(result.duplicate?'Файл уже зарегистрирован · версия ':'Сохранена версия ')+result.revision+'. Склад не изменился.'+
          (result.estimate_conflict?' Новая оценка отличается. Сохранена исходная оценка этой версии.':'')
        :result.duplicate?'Этот запуск уже учтён. Повторного списания нет.':'Запуск учтён. Материал списан.')
    } catch (e) {setFailure(e.message||'Не удалось проверить файл.')}
    finally {setSaving(false)}
  }
  return <div className="mt-3 space-y-3 whitespace-normal text-sm">
    <div className="flex flex-wrap items-center gap-2">
      <Button type="button" variant="outline" disabled={busy} onClick={()=>show('output')}><Box/>{current?'Добавить версию':'Модель из CAD'}</Button>
      {current&&<Button type="button" variant="outline" disabled={busy||!allowed} onClick={()=>show('run')}><ClipboardCheck/>Учесть запуск</Button>}
    </div>
    {notice&&<p role="status" className="text-muted-foreground">{notice}</p>}
    {current&&!allowed&&!(task.runs?.[0]?.outcome==='done'&&task.runs[0].output_id===current.id)&&<p className="text-muted-foreground">{task.equipment&&!task.equipment.held?'Перед запуском займите оборудование.':
      task.reserved_quantity>0?'Проверьте доступность партий.':'Для нового запуска запросите дополнительный материал.'}</p>}
    {dialog&&<Dialog open onOpenChange={open=>{if (!busy&&!open) setDialog(null)}}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>{dialog.mode==='output'?'Версия модели':'Производственный запуск'}</DialogTitle>
          <DialogDescription className="[overflow-wrap:anywhere]">{[task.number&&'№ '+task.number,task.item_name,task.item_teeth,task.name].filter(Boolean).join(' · ')}</DialogDescription>
        </DialogHeader>
        {dialog.mode==='output'?<ModelForm task={dialog.task} submit={submit} busy={busy}/>:
          <ReportForm task={dialog.task} submit={submit} busy={busy}/>}
        <Problem>{failure&&(error||failure)}</Problem>
      </DialogContent>
    </Dialog>}
  </div>
}
