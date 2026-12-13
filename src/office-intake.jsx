import { useEffect, useId, useState } from 'react'
import { Paperclip, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { readFdi } from './fdi'
import { fieldNames, workFields } from './work-fields'
import { explicitQuantity } from './work-kinds'
import { Problem, rub } from './ui'
import { distributeAdjustment, oneTimeCents, priceTargets, ruleText } from './journal-amounts'
import { api } from './api'

// Use the very same count for the editable row, the total and the submit action.
export function entryLine({catalog,teeth:text='',basis='',count='1',price='0'}) {
  const kind=catalog?.journal_kind&&catalog.journal_kind!=='ask'?catalog.journal_kind:basis
  const model=catalog?.journal_kind==='ask'&&kind==='model'
  const {values:teeth=[],error}=readFdi(model?'':text,kind)
  const byTeeth=teeth.length>0&&['single','bridge'].includes(kind)
  const quantity=model?1:byTeeth?teeth.length:Number(count)
  const unitPrice=catalog?(catalog.rate_base??catalog.price):/^\d+(?:[.,]\d{1,2})?$/.test(price.trim())?Math.round(Number(price.replace(',','.'))*100):null
  const valid=!!kind&&Number.isInteger(quantity)&&quantity>=(kind==='bridge'?2:1)&&quantity<=(kind==='single'?20:100)
  return {kind,teeth,error,byTeeth,quantity,unitPrice,valid}
}

// Compare the original rows, before a row of individual crowns is split up.
// Only send catalogue IDs for overlapping work. No tooth numbers or draft text.
export function useToothReview(rows,portal=false) {
  const [revision,reload]=useState(0)
  const [result,setResult]=useState(null)
  const seen=new Map(),overlaps=[],ids=new Set()
  rows.forEach((row,index)=>{
    const {teeth,error,kind}=entryLine(row)
    if (error||kind==='model') return
    const id=row.catalog?.id
    for (const tooth of teeth) {
      const previous=seen.get(tooth)||[]
      for (const peer of previous) {
        // The portal quote already validates all catalogue rows together.
        if (portal&&peer.id&&id) continue
        const distinct=!!(id&&peer.id&&id!==peer.id)
        if (distinct) {ids.add(id);ids.add(peer.id)}
        overlaps.push({tooth,index,id,peer,distinct})
      }
      previous.push({index,id})
      seen.set(tooth,previous)
    }
  })
  const list=[...ids].sort().join(',')
  const key=list&&list+'/'+revision
  useEffect(()=>{
    if (!key) {setResult(null);return}
    const ctrl=new AbortController()
    api('catalog',{pair_ids:list},{signal:ctrl.signal}).then(data=>{
      if (!ctrl.signal.aborted) setResult({key,together:data.together})
    }).catch(error=>{
      if (!ctrl.signal.aborted) setResult({key,error:error.message})
    })
    return ()=>ctrl.abort()
  },[key,list])
  const active=key&&result?.key===key?result:null
  const pending=!!key&&!active
  const issues=rows.map(()=>({teeth:new Set(),others:new Set()}))
  let first=null
  for (const pair of overlaps) {
    const {index,peer,tooth,id,distinct}=pair
    if (distinct&&(!active?.together||active.together[id]?.includes(peer.id))) continue
    first??=pair
    for (const [i,j] of [[index,peer.index],[peer.index,index]]) {
      issues[i].teeth.add(tooth)
      issues[i].others.add(j+1)
    }
  }
  const message=first?'Зуб '+first.tooth+' выбран в работах № '+(first.peer.index+1)+' и № '+(first.index+1)+'. '+
    (first.distinct?'В прайсе нет разрешения на это сочетание.':'Проверьте повтор и уберите лишнюю отметку.'):''
  return {pending,issues,message,error:active?.error,blocked:pending||!!message||!!active?.error,
    canRetry:!!list&&!pending,refresh:()=>reload(n=>n+1)}
}

export function ToothReview({check,onRefresh}) {
  if (check.pending) return <p role="status" className="text-sm text-muted-foreground">Проверяем работы на одном зубе…</p>
  if (!check.blocked&&!check.canRetry) return null
  return <div className="flex flex-wrap items-center gap-2 text-sm" aria-live="polite">
    {check.blocked?<div className="min-w-0 flex-1 basis-64"><Problem>{check.message||check.error}</Problem></div>:
      <p className="text-muted-foreground">Работы на одном зубе разрешены в прайсе.</p>}
    {check.canRetry&&<Button type="button" size="sm" variant="outline" onClick={()=>{onRefresh?.();check.refresh()}}>
      Проверить сочетание ещё раз
    </Button>}
  </div>
}

export function officePriceWork(row) {
  const {kind,quantity,teeth,error,valid,unitPrice}=entryLine(row)
  const catalog=row.catalog
  const supported=['single','bridge','model','kit','repair'].includes(kind)
  const available=supported&&valid&&!error&&(kind!=='model'||quantity===1)&&
    (!['single','bridge'].includes(kind)||teeth.length>0)
  const work={kind:available?kind:'single',teeth:available&&kind!=='model'?teeth:[],
    quantity,one_time:row.one_time}
  const rate={name:catalog?.name,unit:catalog?.unit,base_price:unitPrice,
    version:catalog?.decision_version,can_override:!!(available&&catalog?.active&&catalog.decision_version)}
  return {work,rate}
}

export function officeReview(rows) {
  let subtotal=0,units=0,priced=true,problem=''
  const groups=new Map()
  const lines=rows.map(()=>({amount:0,change:0,parts:[]}))
  const reasons=[]
  for (const [i,row] of rows.entries()) {
    const c=row.catalog
    const {kind,teeth,error,quantity,unitPrice,valid}=entryLine(row)
    const prefix=rows.length>1?'Работа '+(i+1)+'. ':''
    if (!kind) {
      problem ||= prefix+'Выберите единицу расчёта.'
      continue
    }
    if (error||!valid||unitPrice===null) {
      problem ||= prefix+(error||(!valid?'Проверьте количество.':'Проверьте цену.'))
      continue
    }
    const count=kind==='single'?quantity:1
    const line=lines[i]
    const prices=new Map((row.one_time||[]).map(entry=>[entry.target,entry]))
    let targets=[]
    if (prices.size) {
      const {work,rate}=officePriceWork(row)
      targets=priceTargets(work)
      if (!rate.can_override||[...prices.values()].some(entry=>entry.version!==rate.version||
          !targets.some(([key])=>key===entry.target)||(entry.no_charge?oneTimeCents(entry.price)!==0:!oneTimeCents(entry.price)))) {
        problem ||= prefix+'Проверьте разовые цены. Изменились врач, тариф или состав работы.'
        line.stale=true
        continue
      }
    }
    for (let n=0;n<count;n++) {
      const entry=prices.get(targets[n]?.[0])
      const price=entry?oneTimeCents(entry.price):unitPrice
      const base=price*(kind==='single'?1:quantity)
      const part={number:++units,base,change:0,index:i,label:targets[n]?.[1],custom:!!entry,free:entry?.no_charge===true}
      line.parts.push(part)
      subtotal+=base
      line.amount+=base
      if (!entry&&c?.rate_bp&&base) {
        if (!groups.has(c.rate_bp)) groups.set(c.rate_bp,[])
        groups.get(c.rate_bp).push(part)
      }
    }
    const missing=[]
    if (line.parts.some(p=>!p.base&&!p.free)) {priced=false;missing.push('цену')}
    if (!c||!c.template_steps) missing.push('план работ')
    if (c?.extra_billing) missing.push('доплату за операции')
    if (c) {
      if (['single','bridge'].includes(kind)) {
        if (!teeth.length) missing.push('номера зубов')
      }
      for (const [key,mode] of Object.entries(workFields(c,kind))) {
        if (mode==='required'&&!(key==='material'&&c.material)&&!row[key]?.trim())
          missing.push(key==='implant_system'?'систему импланта':fieldNames[key].toLowerCase())
      }
      if (explicitQuantity(kind)&&!teeth.length&&!row.work_content?.trim()) missing.push('состав работы')
    }
    if (missing.length) reasons.push(prefix+'Уточните '+missing.join(', ')+'.')
  }
  if (units>20) problem='В наряде может быть до 20 выдаваемых изделий.'
  let total=subtotal
  for (const [bp,shares] of groups) {
    problem=distributeAdjustment(shares,bp)||problem
    for (const share of shares) {
      lines[share.index].change+=share.change
      lines[share.index].amount+=share.change
      total+=share.change
    }
  }
  if (total>10000000000) problem='Сумма наряда превышает допустимый предел.'
  return {total,subtotal,lines,bp:groups.keys().next().value,units,priced,problem,reasons,ready:!!rows.length&&!problem&&!reasons.length}
}

export function OfficeSubmit({review,pairs,onRefresh,empty,back,busy,source,hasFiles,draft,blocked,uploading,waitForLink,invalidLink}) {
  const {problem,units,priced,total,reasons}=review
  const ready=review.ready&&!pairs.blocked
  return <section aria-label="Приёмка наряда" className="flex flex-wrap items-center justify-end gap-4 rounded-xl border bg-card px-5 py-4">
    {!empty&&<div className="min-w-0 flex-1 basis-64 space-y-1 text-sm" aria-live="polite">
      <ToothReview check={pairs} onRefresh={onRefresh}/>
      {!pairs.blocked&&(problem?<Problem>{problem}</Problem>:<>
        <p className="font-semibold">{units} {units===1?'изделие':units<5?'изделия':'изделий'}{!priced?' · Сумма после оценки':total?' на '+rub(total):' · Без оплаты'}</p>
        {priced&&review.subtotal!==total&&<p>До корректировки {rub(review.subtotal)} · {ruleText(review.bp)} на работы по общему прайсу · {rub(total-review.subtotal)}</p>}
        {reasons.map(reason=><p key={reason}>{reason}</p>)}
        {!waitForLink&&<p className="text-muted-foreground">{ready?
          source==='physical'?'Задания появятся сразу. Начать работу можно после получения и проверки слепка.':
            hasFiles?'Сканы перейдут в наряд. Начать работу можно после проверки.':
              'Задания появятся сразу. Для начала работы понадобится проверенный скан.':
          'Заявка получит номер. Задания и резерв появятся после приёмки.'}</p>}
      </>)}
    </div>}
    {waitForLink&&<p role="status" className="basis-full text-sm text-amber-900">
      {waitForLink} {!invalidLink&&(draft?'Можно отложить наряд и продолжить из «Моих черновиков».':'Выберите клинику для сохранения.')}
    </p>}
    <div className="flex flex-wrap items-center justify-end gap-2 max-sm:w-full max-sm:[&>*]:w-full">
      {draft?<Button type="button" variant={waitForLink?'default':'ghost'} disabled={busy||!draft.ready()||uploading}
        onClick={()=>{window.location.hash=back}}>Отложить</Button>:<Button variant="ghost" asChild><a href={back}>Отмена</a></Button>}
      {!waitForLink&&<Button key={ready?'secondary':'primary'} type="submit" value="request" variant={ready?'outline':'default'} disabled={busy||blocked||empty||!!problem}>
        {busy&&!ready?'Сохраняю…':'Сохранить заявку'}</Button>}
      {ready&&!waitForLink&&<Button type="submit" value="accept" disabled={busy||blocked}>{busy?'Сохраняю…':'Принять наряд'}</Button>}
    </div>
  </section>
}

export function EntryScans({files,change,busy,progress,children}) {
  const id=useId()
  const [message,setMessage]=useState('')
  function add(list) {
    if (busy) return
    const next=[...files,...list]
    if (next.length>20) return setMessage('К наряду можно приложить до 20 сканов.')
    const invalid=next.find(file=>!/^.+\.(stl|obj|ply)$/i.test(file.name)||!file.size||file.size>20*1024*1024)
    if (invalid) return setMessage('Проверьте файл «'+invalid.name+'». Нужен непустой STL, PLY или OBJ до 20 МБ.')
    if (next.reduce((sum,file)=>sum+file.size,0)>200*1024*1024)
      return setMessage('Общий размер сканов для одного наряда не должен превышать 200 МБ.')
    if (new Set(next.map(file=>file.name.trim().toLowerCase())).size!==next.length)
      return setMessage('В списке уже есть файл с таким именем. Для разных сканов укажите разные имена.')
    setMessage('')
    change(next)
  }
  return <div className="col-span-full min-w-0 space-y-2 text-sm [overflow-wrap:anywhere]"
    onDragOver={e=>{if(e.dataTransfer.types.includes('Files'))e.preventDefault()}}
    onDrop={e=>{if(e.dataTransfer.files.length){e.preventDefault();add(e.dataTransfer.files)}}}>
    <div className="flex flex-wrap items-center gap-3">
      <Button asChild size="sm" variant="outline" className="relative focus-within:ring-2 focus-within:ring-ring">
        <span><Paperclip/>Прикрепить сканы
          <input type="file" multiple accept=".stl,.ply,.obj" aria-label="Прикрепить сканы" aria-describedby={id} disabled={busy}
            className="absolute inset-0 size-full cursor-pointer opacity-0" onChange={e=>{add(e.target.files);e.target.value=''}}/>
        </span>
      </Button>
      {children}
      <span className="text-muted-foreground" id={id}>Перетащите сюда STL, PLY или OBJ до 20 МБ каждый.</span>
    </div>
    {!!files.length&&<ul>{files.map(file=><li key={file.name} className="flex items-center gap-2">
      <span>{file.name}</span>
      <Button type="button" size="icon-sm" variant="ghost" aria-label={'Убрать '+file.name} disabled={busy}
        onClick={()=>{setMessage('');change(files.filter(f=>f!==file))}}><X/></Button>
    </li>)}</ul>}
    {!!files.length&&<div role="status" className="space-y-2">
      {!progress.clinic?<p>Выберите клинику, чтобы сохранить сканы.</p>:progress.error?<div className="flex flex-wrap items-center gap-2">
        <p className="text-destructive">{progress.error}</p>
        <Button type="button" variant="outline" size="sm" onClick={progress.retry}>Повторить загрузку</Button>
      </div>:progress.pending?<p>{progress.percent===100?'Проверяем':'Сохраняем'} {progress.current}
        {progress.percent<100?' · '+progress.percent+' %':''}. Оставьте страницу открытой.</p>:
        <p className="text-muted-foreground">Сканов в черновике · {progress.done} из {files.length}</p>}
    </div>}
    <Problem>{message}</Problem>
  </div>
}
