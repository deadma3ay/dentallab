import { useEffect, useId, useState } from 'react'
import { Download, Paperclip, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { readFdi } from './fdi'
import { fieldNames, workFields } from './work-fields'
import { explicitQuantity } from './work-kinds'
import { Choice, Field, Problem, rub } from './ui'
import { distributeAdjustment, oneTimeCents, percentText, percentValue, priceTargets, ruleText } from './journal-amounts'
import { api, cadDownloadUrl } from './api'
import { ScanDialog } from './scan-dialog'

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

function adjustmentBp({direction,percent}) {
  return direction==='none'?0:percentValue(percent)*(direction==='discount'?-1:1)
}

export function officeReview(rows,adjustment=null) {
  let subtotal=0,units=0,priced=true,problem=''
  let policy=null,eligible=0
  const scope=[],shares=[]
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
      if (!entry&&c?.decision_version&&['catalog','discount'].includes(c.pricing_source)&&base) {
        policy??=c
        eligible+=base
        scope.push([c.decision_version,kind,kind==='single'?1:quantity,
          kind==='single'?teeth[n]||'':teeth.join(','),part.number].join(':'))
        shares.push(part)
      } else if (!entry&&c?.rate_bp&&base) {
        // A clinic can see the adjusted amount but never the private confirmation key.
        shares.push(part)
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
  const stale=!!adjustment&&(!policy||adjustment.scope.length!==scope.length||
    scope.some((key,i)=>adjustment.scope[i]!==key)||(adjustment.revision??null)!==(policy.discount_revision??null))
  if (stale) problem||='Изменились условия наряда. Проверьте сумму или верните цену по прайсу.'
  const bp=adjustment&&!stale?adjustmentBp(adjustment):policy?.rate_bp??rows[shares[0]?.index]?.catalog?.rate_bp??0
  let total=subtotal
  if (shares.length) {
    if (shares.some(p=>rows[p.index].catalog.rate_base*(10000+bp)>1e13))
      problem||='Цена с надбавкой превышает 10 000 000 ₽ за единицу.'
    else problem=distributeAdjustment(shares,bp)||problem
    for (const share of shares) {
      lines[share.index].bp=bp
      lines[share.index].change+=share.change
      lines[share.index].amount+=share.change
      total+=share.change
    }
  }
  if (total>10000000000) problem='Сумма наряда превышает допустимый предел.'
  return {total,subtotal,lines,bp,scope,eligible,policy,stale,units,priced,problem,reasons,ready:!!rows.length&&!problem&&!reasons.length}
}

export function OfficeAdjustment({rows,review,owner,value,change,disabled}) {
  const [editing,edit]=useState(null)
  const {policy,eligible}=review
  const base=policy?.rate_bp??0
  const allowed=eligible>0&&(owner||base<=0&&policy.max_discount>-base)
  if (!allowed&&!value) return null
  const {direction,percent,reason}=editing||{}
  const update=patch=>edit({...editing,...patch})
  const preview=editing?{direction,percent:direction==='none'?'0':percent,reason:reason.trim(),
    revision:policy?.discount_revision??null,scope:review.scope}:null
  const bp=editing?adjustmentBp(preview):0
  const issue=!editing?'':!allowed?'Нет доступных работ для изменения.':
    direction!=='none'&&!percentValue(percent)?'Укажите процент больше нуля, до двух знаков после запятой.':
    bp<=-10000?'Для бесплатной работы укажите основание у каждого изделия.':
    bp===base?'Такой процент уже действует по прайсу.':
    !owner&&(direction!=='discount'||bp>=base||-bp>policy.max_discount)?'Увеличьте скидку в пределах своего лимита.':''
  const calc=editing&&!issue?officeReview(rows,preview):null
  return <section aria-label="Условия наряда" className="flex flex-wrap items-center gap-3 text-sm">
    {value&&<span className="font-medium">{review.stale?'Нужно проверить условия':ruleText(review.bp)+' только в этом наряде'}</span>}
    {allowed&&<Button type="button" variant="outline" disabled={disabled}
      onClick={()=>edit(value||{direction:'discount',percent:'',reason:''})}>
      {value?'Проверить и изменить':owner?'Скидка или надбавка':'Изменить скидку'}
    </Button>}
    {value&&<Button type="button" variant="ghost" onClick={()=>change(null)}>Вернуть по прайсу</Button>}
    <Dialog open={!!editing} onOpenChange={open=>{if(!open)edit(null)}}>
      {editing&&<DialogContent className="max-h-[90svh] overflow-y-auto">
        <DialogHeader className="text-left">
          <DialogTitle>Цена только для этого наряда</DialogTitle>
          <DialogDescription>Сумма по общему прайсу — {rub(eligible)}. Новый процент заменит действующий. Договорные и разовые цены сохранятся.</DialogDescription>
        </DialogHeader>
        <p className="text-sm">По прайсу · {ruleText(base)}{!owner&&policy&&' · Ваш лимит '+percentText(policy.max_discount)}</p>
        {owner&&<Choice label="Изменение цены" options={[['discount','Скидка'],['markup','Надбавка'],['none','Без корректировки']]}
          value={direction} onValueChange={direction=>update({direction})}/>}
        {direction!=='none'&&<Field label={direction==='discount'?'Скидка, %':'Надбавка, %'} inputMode="decimal"
          value={percent} maxLength={9} onChange={e=>update({percent:e.target.value})}/>}
        <Field label="Причина изменения" value={reason} maxLength={300} onChange={e=>update({reason:e.target.value})}/>
        <p className="text-sm text-muted-foreground">{reason&&!/\p{L}/u.test(reason)?'Напишите причину словами.':'Причина останется в истории владельца. Клиника её не увидит.'}</p>
        <Problem>{(direction==='none'||percent?issue:'')||calc?.problem}</Problem>
        {calc&&!calc.problem&&<div role="status" className="space-y-1 rounded-lg bg-muted p-3 text-sm">
          <p>До корректировки · {rub(calc.subtotal)}</p>
          <p>{ruleText(bp)} · {rub(calc.total-calc.subtotal)}</p>
          <p className="font-semibold">{calc.priced?'Итого':'Оценённые работы'} · {rub(calc.total)}</p>
        </div>}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={()=>edit(null)}>Отмена</Button>
          <Button type="button" disabled={disabled||!calc||!!calc.problem||!/\p{L}/u.test(reason)}
            onClick={()=>{change(preview);edit(null)}}>Применить к наряду</Button>
        </DialogFooter>
      </DialogContent>}
    </Dialog>
  </section>
}

export function OfficeSubmit({review,pairs,onRefresh,empty,back,busy,source,hasFiles,draft,blocked,uploading,waitForLink,invalidLink}) {
  const {problem,units,priced,total,reasons}=review
  const ready=review.ready&&!pairs.blocked
  return <section aria-label="Приёмка наряда" className="flex flex-wrap items-center justify-end gap-4 rounded-xl border bg-card px-5 py-4">
    {!empty&&<div className="min-w-0 flex-1 basis-64 space-y-1 text-sm" aria-live="polite">
      <ToothReview check={pairs} onRefresh={onRefresh}/>
      {!pairs.blocked&&(problem?<Problem>{problem}</Problem>:<>
        <p className="font-semibold">{units} {units===1?'изделие':units<5?'изделия':'изделий'}{!priced?' · Сумма после оценки':total?' на '+rub(total):' · Без оплаты'}</p>
        {priced&&!!review.bp&&<p>До корректировки {rub(review.subtotal)} · {ruleText(review.bp)} на работы по общему прайсу · {rub(total-review.subtotal)}</p>}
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

export function EntryScans({files,change,busy,progress,children,onInvalid}) {
  const id=useId()
  const [message,updateMessage]=useState('')
  const [selected,select]=useState(null)
  // Only checked files from this employee's saved draft have an original.
  // Local selections and unsubmitted clinic files never get a download URL.
  const stored=progress.draftId?files.filter(file=>file.id).map(file=>{
    const dot=file.name.lastIndexOf('.')
    return {officeDraft:progress.draftId,version_id:file.id,title:file.name.slice(0,dot),
      format:file.name.slice(dot+1).toLowerCase(),bytes:file.size,sha256:file.sha256}
  }):[]
  function setMessage(text) {
    updateMessage(text)
    onInvalid?.(!!text)
  }
  function add(list) {
    if (busy||!list.length) return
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
            className="absolute -inset-px size-[calc(100%+2px)] cursor-pointer opacity-0" onChange={e=>{add(e.target.files);e.target.value=''}}/>
        </span>
      </Button>
      {children}
      <span className="text-muted-foreground" id={id}>Перетащите сюда STL, PLY или OBJ до 20 МБ каждый.</span>
    </div>
    {selected&&<ScanDialog files={stored.filter(file=>file.sha256)} selected={selected} select={select}/>}
    {!!files.length&&<ul aria-label="Прикреплённые сканы" className="divide-y border-y">{files.map(file=>{
      const saved=stored.find(s=>s.version_id===file.id)
      return <li key={file.key||file.name} className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 gap-y-1 py-2 sm:grid-cols-[minmax(0,1fr)_auto_auto]">
        <span className="min-w-0 font-medium">{file.name}</span>
        {saved&&<div className="col-span-full row-start-2 flex flex-wrap items-center gap-1.5 sm:col-span-1 sm:row-start-auto">
          {saved.sha256&&<Button type="button" variant="outline" size="sm" className="max-lg:min-h-11 max-sm:px-2"
            aria-label={'Открыть 3D · '+file.name} onClick={()=>select(file.id)}>Открыть 3D</Button>}
          <Button asChild size="sm" variant="outline" className="max-lg:min-h-11 max-sm:px-2">
            <a href={cadDownloadUrl(saved)} aria-label={'Скачать '+file.name}><Download/>Скачать</a>
          </Button>
        </div>}
        <Button type="button" size="icon-sm" className="col-start-2 row-start-1 max-lg:size-11 sm:col-start-3" variant="ghost"
          aria-label={'Убрать '+file.name} disabled={busy}
          onClick={()=>{setMessage('');change(files.filter(f=>f!==file))}}><X/></Button>
      </li>
    })}</ul>}
    {!!files.length&&<div role="status" className="space-y-2">
      {!progress.clinic?<p>Выберите клинику, чтобы сохранить сканы.</p>:progress.error?<div className="flex flex-wrap items-center gap-2">
        <p className="text-destructive">{progress.error}</p>
        <Button type="button" variant="outline" size="sm" onClick={progress.retry}>Повторить загрузку</Button>
      </div>:progress.pending?<p>{progress.percent===100?'Проверяем':'Сохраняем'} {progress.current}
        {progress.percent<100?' · '+progress.percent+' %':''}. Оставьте страницу открытой.</p>:
        <p className="text-muted-foreground">{progress.notice||('Сканов в черновике · '+progress.done+' из '+files.length)}</p>}
    </div>}
    <Problem>{message}</Problem>
    {message&&onInvalid&&<Button type="button" size="sm" variant="outline" disabled={busy} onClick={()=>setMessage('')}>
      {files.length?'Оставить только файлы из списка':'Продолжить без сканов'}
    </Button>}
  </div>
}
