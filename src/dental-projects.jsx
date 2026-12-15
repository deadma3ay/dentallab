import { useRef, useState } from 'react'
import { ChevronDown, FileBox, Link2, Package, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Checkbox } from '@/components/ui/checkbox'
import { useMutation, useQuery } from './api'
import { Field, Choice, Heading, Problem, Result, date } from './ui'
import { readDentalProject } from './dental-project-file'

const labels={AnatomicCrown:'Коронка',Coping:'Каркас',Veneer:'Винир',AnatomicInlay:'Вкладка',
  AnatomicPontic:'Промежуточная часть моста',Antagonist:'Антагонист',HealthyTooth:'Без работы',MissingTooth:'Отсутствует'}
const states={pending:'На сверке',approved:'Сверено',rejected:'Требуется уточнение'}
const describe=t=>[Object.hasOwn(labels,t.type)?labels[t.type]:t.type,t.material,t.shade,
  t.incisal&&'режущий край '+t.incisal,t.gingival&&'шейка '+t.gingival,t.implant!=='None'&&t.implant,
  t.abutment,t.connector&&'соединитель',t.situ&&'предварительный скан'].filter(Boolean).join(' · ')

function ProjectNumber({row}) {
  return <details className="text-sm text-muted-foreground">
    <summary className="w-fit cursor-pointer py-2">Номер проекта · {row.guid.slice(0,8)}…</summary>
    <p className="select-all break-all pb-2">{row.guid}</p>
    <ul className="space-y-1 pb-2 [overflow-wrap:anywhere]">
      {row.teeth.map(t=><li key={t.tooth}>{t.tooth} · {t.type}</li>)}
    </ul>
  </details>
}

const amount=(qty,unit)=>(qty/1000).toLocaleString('ru-RU',{maximumFractionDigits:3})+' '+unit

function StockPlan({teeth,works}) {
  if (!works.length||works.some(w=>w.stock_plan===undefined)) return null
  if (works.some(w=>w.stock_plan===null)) return <Problem>Материал не найден. Попросите владельца проверить шаблон работы.</Problem>
  const totals=new Map(),batches=new Set(),without=[]
  for (const work of works) {
    if (!work.stock_plan.length) without.push(...work.teeth)
    const source=[...new Set(teeth.filter(t=>work.teeth.includes(t.tooth)).map(t=>t.material).filter(Boolean))]
    const label=[work.teeth.join(', '),...source].join(' · ')
    for (const supply of work.stock_plan) {
      const {sku,name,unit,batch,quantity}=supply
      if (batch&&batches.has(batch)) continue
      const key=batch?'Подготовка на весь наряд':label
      const qty=quantity*(batch?1:work.teeth.length)
      if (!totals.has(sku)) totals.set(sku,{sku,name,unit,total:0,parts:new Map()})
      const line=totals.get(sku)
      line.total+=qty
      line.parts.set(key,(line.parts.get(key)||0)+qty)
    }
    // Count all supplies in a shared preparation, then skip the step on subsequent works.
    for (const {batch} of work.stock_plan) if (batch) batches.add(batch)
  }
  const rows=[...totals.values()]
  if (!rows.length) return <p className="text-muted-foreground">В этих работах не указаны нормы расхода. Материалы не будут зарезервированы.</p>
  return <details className="group/plan rounded-lg border bg-background px-3 text-sm [overflow-wrap:anywhere]">
    <summary className="flex min-h-11 cursor-pointer list-none items-center gap-2 py-2 font-medium text-primary">
      <Package className="size-4 shrink-0" aria-hidden="true"/>
      {rows.length===1?'Со склада · '+rows[0].name+' · '+amount(rows[0].total,rows[0].unit):'Материалы со склада · '+rows.length}
      <ChevronDown className="ml-auto size-4 shrink-0 group-open/plan:rotate-180" aria-hidden="true"/>
    </summary>
    {rows.map(r=><div key={r.sku} className="space-y-1 border-t py-3">
      <div className="flex flex-wrap justify-between gap-x-3 font-semibold"><span>{r.name}</span><span>{amount(r.total,r.unit)}</span></div>
      <p className="text-muted-foreground">Артикул {r.sku}</p>
      {[...r.parts].map(([key,qty])=><div key={key} className="flex flex-wrap justify-between gap-x-3">
        <span>{key}</span><span>{amount(qty,r.unit)}</span>
      </div>)}
    </div>)}
    {without.length>0&&<p className="pb-2">Для зубов {without.join(', ')} нормы расхода не указаны.</p>}
    <p className="border-t py-3 text-muted-foreground">Расчёт по нормам. При приёмке наряда склад зарезервирует доступное количество. Сверка ничего не списывает.</p>
  </details>
}

function Comparison({teeth,previous}) {
  const prior=new Map(previous?.map(t=>[t.tooth,t]))
  return <div className="divide-y rounded-lg border px-3 text-sm [overflow-wrap:anywhere]" aria-label="Состав проекта">
    {teeth.map(t=>{
      const old=prior.get(t.tooth)
      const changed=old&&describe(old)!==describe(t)
      return <div className="py-2" key={t.tooth}>
        <strong>{t.tooth}</strong> · {describe(t)}{!t.active&&' · Без начисления'}
        {!!previous&&!old&&<strong className="ml-2 text-primary">Добавлено</strong>}
        {changed&&<p className="text-muted-foreground">Было · {describe(old)}</p>}
      </div>
    })}
    {previous?.filter(p=>!teeth.some(t=>t.tooth===p.tooth)).map(p=>
      <p className="py-2" key={p.tooth}>Убрано · {p.tooth} · {describe(p)}</p>)}
  </div>
}

function Confirm({checked,set,children}) {
  return <Label className="flex items-start gap-2 text-sm font-normal leading-5">
    <Checkbox className="mt-0.5" checked={checked} onCheckedChange={v=>set(v===true)} />{children}
  </Label>
}

function Pages({page,set,more}) {
  return (page>1||more)&&<div className="flex items-center justify-between gap-2">
    <Button variant="outline" type="button" disabled={page===1} onClick={()=>set(page-1)}>Назад</Button>
    <span>Страница {page}</span>
    <Button variant="outline" type="button" disabled={!more} onClick={()=>set(page+1)}>Далее</Button>
  </div>
}

function Send({csrf,clinic,options,meta,last,refresh}) {
  const send=useMutation(csrf)
  const [tech,assign]=useState(options.length===1?options[0].id:'')
  const [checked,confirm]=useState(false)
  const same=last?.source_hash===meta?.source_hash
  const canRepeat=!same||!last.order_id
  return <div className="space-y-3">
    {same&&<p role="status">Этот файл уже есть в Dental. Повторно добавлять работы не нужно.</p>}
    {last&&!same&&<p>Файл изменился. После отправки предыдущая сверка останется в истории.
      {last.order_id?' Состав и расчёты принятого наряда останутся прежними.':' До новой сверки прежний состав нельзя принять.'}</p>}
    {canRepeat&&<>
      {options.length?<Choice label="Техник для сверки" value={tech} onValueChange={v=>{assign(v);confirm(false)}}
        options={options.map(t=>[t.id,t.name])}/>:<p>Сначала добавьте действующего техника в команду.</p>}
      {last&&<Confirm checked={checked} set={confirm}>{same?'Нужна повторная сверка этого файла':'Отправить новую версию на сверку'}</Confirm>}
      <Problem>{send.error}</Problem>
      <Button type="button" disabled={!tech||!!last&&!checked||send.pending}
        onClick={()=>send.send('dental-project-submit',{...meta,clinic,technician_id:tech,previous:last?.id,
          state:last?.state,assignment_revision:last?.assignment_revision??0,confirmed:checked,recheck:!!same},refresh)}>Передать технику</Button>
    </>}
  </div>
}

function ProjectSummary({row,onAttach,filled,changed}) {
  return <div className="space-y-2 border-t pt-3 text-sm">
    <p>Версия {row.revision} · {states[row.state]} · {row.technician}</p>
    <ProjectNumber row={row}/>
    {row.state==='pending'&&row.technician_enabled===false&&<Problem>Доступ техника отозван. Передайте сверку.</Problem>}
    {row.note&&<p className="break-words">{row.note}</p>}
    <details>
      <summary className="mb-2 cursor-pointer text-primary">Зубы и материалы · {row.teeth.filter(t=>t.active).map(t=>t.tooth).join(', ')}</summary>
      <Comparison teeth={row.teeth} previous={row.previous}/>
    </details>
    {row.order_id?<Button type="button" asChild variant="outline">
      <a href={'#/orders/'+row.order_id+'?tab=files'}>Открыть наряд № {row.order_number}</a></Button>:
      row.mapping&&<div className="space-y-2">
        {row.mapping.map(w=><p key={w.teeth[0]}>{w.teeth.join(', ')} · {w.item.name} · {w.item.sku}</p>)}
        <StockPlan teeth={row.teeth} works={row.mapping}/>
        {changed?<p>Работы предыдущей версии доступны после снятия выбранного файла.</p>:
          filled?<p>Чтобы сохранить текущие работы, завершите этот наряд перед импортом.</p>:
          onAttach&&<Button type="button" onClick={()=>onAttach(row)}>Заполнить работы</Button>}
      </div>}
    <Button asChild size="sm" variant="outline"><a href={detailLink(row.id)}>
      {row.state==='pending'?'Открыть назначение':'Открыть сверку'}</a></Button>
  </div>
}

function Inbox({clinic,csrf,onAttach,filled,orderGuid,onChange}) {
  const [file,setFile]=useState(null)
  const [busy,reading]=useState(false)
  const [error,setError]=useState('')
  const [page,setPage]=useState(1)
  const input=useRef(null)
  const guid=file?.guid||orderGuid
  const projects=useQuery('dental-projects',{clinic,guid,page})
  async function pick(event) {
    const picked=event.target.files?.[0]
    if (!picked) return
    reading(true);setError('');setFile(null);setPage(1)
    try {
      const result=await readDentalProject(picked)
      if (orderGuid&&result.guid!==orderGuid) throw new Error('В файле другой ProjectGUID. Проверьте номер случая.')
      setFile(result)
    } catch (e) {
      setError(e instanceof Error&&/^[А-ЯЁ]/.test(e.message)?e.message:'Не удалось прочитать файл. Выберите .dentalProject.')
    } finally {reading(false)}
  }
  return <div className="mt-3 min-w-0 space-y-3 text-sm">
    <p className="text-muted-foreground">Выберите .dentalProject до 1 МБ или ZIP с одним проектом. Браузер читает только описание работ. Сканы загрузите в «Файлы» после приёмки.</p>
    <Label className="block space-y-2"><span>Файл проекта</span>
    <Input aria-label="Файл проекта" type="file" ref={input} accept=".dentalProject,.zip" disabled={busy} onChange={pick}
      className="block h-10 w-full min-w-0 rounded-lg border bg-background px-2 py-1 text-sm file:mr-2 file:cursor-pointer file:rounded-md file:bg-muted file:px-2 file:py-1" /></Label>
    {busy&&<p role="status">Читаем проект…</p>}
    <Problem>{error}</Problem>
    <div className="flex flex-wrap gap-2">
      {file&&<Button type="button" variant="ghost" size="sm" onClick={()=>{input.current.value='';setFile(null)}}>Убрать файл</Button>}
      <Button type="button" variant="outline" size="sm" onClick={projects.refresh}><RefreshCw />Обновить сверку</Button>
    </div>
    <Result state={projects}>{({rows,technicians,more})=>{
      const last=rows[0]
      if (projects.dataKey!==JSON.stringify({clinic,guid,page})) return null
      return <>
        {file&&<section aria-label="Предпросмотр проекта" className="space-y-3">
          <ProjectNumber row={file}/>
          <Comparison teeth={file.teeth} previous={last?.teeth}/>
          <p>Проверьте клинику и технические поля до передачи. Файл, сведения из раздела пациента и общие заметки останутся в браузере.</p>
          <Send key={file.source_hash+(last?.id||'')+last?.assignment_revision+last?.state} clinic={clinic} csrf={csrf} meta={file} last={last}
            options={technicians} refresh={saved=>{projects.refresh();onChange?.(saved)}}/>
        </section>}
        {rows.map(r=><ProjectSummary key={r.id} row={r} changed={file&&r.source_hash!==file.source_hash} filled={filled} onAttach={onAttach}/>)}
        {!guid&&<Pages page={page} set={setPage} more={more}/>}
      </>
    }}</Result>
  </div>
}

export function DentalIntake({projectId,onRemove,...props}) {
  const [open,setOpen]=useState(false)
  const [remove,setRemove]=useState(false)
  return <section aria-label="Импорт DentalCAD" className="min-w-0 space-y-2 rounded-xl border p-3">
    {projectId?<div className="flex flex-wrap items-center justify-between gap-3">
      <strong className="text-sm">Работы из DentalCAD</strong>
      <Button type="button" variant="ghost" size="sm" onClick={()=>setRemove(!remove)}>Убрать проект</Button>
    </div>:<Button type="button" variant="ghost" className="px-1" aria-expanded={open} onClick={()=>setOpen(!open)}>
      <FileBox/>Импорт DentalCAD</Button>}
    {projectId&&remove&&<div className="space-y-2 text-sm">
      <p>Работы и привязки образцов будут убраны из формы. Сам проект останется в списке.</p>
      <Button type="button" variant="outline" onClick={()=>{setOpen(true);setRemove(false);onRemove()}}>Убрать с работами</Button>
    </div>}
    {projectId?<Selected key={projectId} id={projectId} clinic={props.clinic}/>:open&&<Inbox {...props}/>}
  </section>
}

function Selected({id,clinic}) {
  const query=useQuery('dental-projects',{clinic,id})
  return <Result state={query}>{({rows:[row]})=>row?.id===id&&!row.order_id?
    <details className="space-y-2 text-sm"><summary className="cursor-pointer break-words text-primary">Версия {row.revision} · {row.technician}</summary>
      <ProjectNumber row={row}/><Comparison teeth={row.teeth}/><StockPlan teeth={row.teeth} works={row.mapping||[]}/></details>:
    <Problem>Проект обновлён или уже в наряде. Уберите прежнюю привязку и откройте актуальную версию.</Problem>}</Result>
}

export function ProjectHistory({clinic,projects,csrf,refresh}) {
  const [open,set]=useState(false)
  if (!projects?.length) return null
  return <section className="min-w-0 space-y-3 rounded-xl border p-3 text-sm">
    <h3 className="font-semibold">История проекта DentalCAD</h3>
    <ProjectNumber row={projects[0]}/>
    {projects.map((row,i)=><details key={row.revision} className="space-y-2">
      <summary className="cursor-pointer">Версия {row.revision} · {row.original?'Принята в наряд':states[row.state]} · {row.technician}</summary>
      <p>{row.author} · {date(row.created_at,true)}</p>
      <Comparison teeth={row.teeth} previous={projects[i+1]?.teeth}/>
      {row.decision_at&&<p className="break-words">Сверка · {date(row.decision_at,true)} · {row.note}</p>}
      <Transfers changes={row.transfers}/>
      {i===0&&row.state==='pending'&&<Button asChild size="sm" variant="outline"><a href={detailLink(row.id)}>Открыть назначение</a></Button>}
    </details>)}
    <p>Сверка описания не меняет изделия, сканы и расчёты. Замену скана согласуйте в списке исходников.</p>
    <Button type="button" variant="outline" size="sm" onClick={()=>set(!open)}>Сравнить выгрузку</Button>
    {open&&<Inbox clinic={clinic} orderGuid={projects[0].guid} csrf={csrf} onChange={refresh}/>}
  </section>
}

function Mapping({row,catalog,csrf,refresh}) {
  const active=row.teeth.filter(t=>t.active)
  const [grouping,toggleGrouping]=useState(()=>active.some(t=>t.connector))
  const [groups,group]=useState(()=>Object.fromEntries(active.map(t=>[t.tooth,t.tooth])))
  const [choices,choose]=useState(row.suggested||{})
  const [confirmed,confirm]=useState(false)
  const [note,setNote]=useState('')
  const send=useMutation(csrf)
  const linked=!!row.order_number
  const roots=active.filter(t=>groups[t.tooth]===t.tooth)
  const sets=roots.map(r=>active.filter(t=>groups[t.tooth]===r.tooth))
  const allowBridge=active.some((t,i)=>i>0&&(+active[i-1].tooth<30)===(+t.tooth<30))
  const items=sets.map(([t,...rest])=>catalog.filter(i=>i.journal_kind==='ask'||i.journal_kind===(rest.length?'bridge':'single')))
  const selectedItems=sets.map(([t],i)=>items[i].find(p=>p.id===choices[t.tooth]))
  const works=sets.map((list,i)=>{
    const item=selectedItems[i]
    return {teeth:list.map(t=>t.tooth),catalog_id:item?.id,production_revision:item?.production_revision}
  })
  const complete=works.length<=20&&works.every(w=>!!w.catalog_id)
  const preparations=selectedItems.flatMap(i=>i?.preparation?[i.preparation]:[])
  const conflict=preparations.some(a=>preparations.some(b=>a.batch===b.batch&&a.variant!==b.variant))
  const ready=linked?!!note.trim():complete&&!conflict&&selectedItems.every(i=>i.stock_plan!==null)
  const submit=decision=>send.send('dental-project-review',{id:row.id,decision,note,confirmed,assignment_revision:row.assignment_revision??0,
    ...(decision==='approved'&&!linked&&{works})},refresh)
  return <fieldset disabled={send.pending} className="min-w-0 space-y-3 py-3 text-sm">
    <div className="flex flex-wrap items-center gap-x-4 text-muted-foreground"><span>Версия {row.revision} · {date(row.created_at,true)}</span><ProjectNumber row={row}/></div>
    {row.transfer_reason&&<p className="break-words">Основание передачи · {row.transfer_reason}</p>}
    <Comparison teeth={row.teeth} previous={row.previous}/>
    {linked?<p>Сравните изменения с нарядом № {row.order_number}. Укажите, что нужно перепроверить. Сверка не меняет принятые работы или версии сканов.</p>:<>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="font-semibold">Выберите работы из прайса</p>
        {allowBridge&&<Button type="button" size="sm" variant="outline" aria-expanded={grouping} onClick={()=>toggleGrouping(!grouping)}>
          <Link2 aria-hidden="true"/>{grouping?'Скрыть настройку моста':sets.length<active.length?'Изменить мост':'Объединить в мост'}
        </Button>}
      </div>
      {allowBridge&&grouping&&<div className="space-y-2 rounded-lg border bg-background p-3">
        <p>Для каждого звена выберите первый зуб моста. Остальные зубы оставьте отдельными.</p>
        <div className="grid gap-3 md:grid-cols-2">{active.slice(1).map(t=>{
        const rootsBefore=roots.filter(r=>r.tooth<t.tooth&&((+r.tooth<30)===(+t.tooth<30)))
        const parent=groups[t.tooth]
        if (!rootsBefore.length) return null
        return <Choice key={t.tooth} label={'Конструкция · '+t.tooth} value={parent}
          options={[[t.tooth,'Отдельное изделие'],...rootsBefore.map(r=>[r.tooth,'В мост с '+r.tooth])]}
          onValueChange={v=>{
            const next={...groups,[t.tooth]:v}
            for (const tooth in groups) if (groups[tooth]===t.tooth) next[tooth]=v
            const keep={...choices}
            for (const key of [parent,t.tooth,v]) delete keep[key]
            group(next);choose(keep);confirm(false)
          }}/>
        })}</div>
      </div>}
      {works.map((w,i)=>{
        const root=w.teeth[0]
        const selected=selectedItems[i]
        return <div key={root} className="space-y-1">
          <Choice label={(w.teeth.length>1?'Мост · ':'Зуб ')+w.teeth.join(', ')} value={selected?.id||''}
            onValueChange={v=>{choose({...choices,[root]:v});confirm(false)}}
            options={items[i].map(p=>[p.id,[p.name,p.sku,p.material].filter(Boolean).join(' · ')])}/>
          {selected&&w.teeth.length===1&&row.suggested?.[root]===selected.id&&
            <p className="text-muted-foreground">Подставлено по сверенным работам этой клиники с таким же типом и материалом.</p>}
          {!items[i].length&&<p>Нет подходящего шаблона производства. Попросите владельца проверить каталог.</p>}
        </div>
      })}
      {works.length>20&&<Problem>В наряде может быть до 20 изделий. Проверьте объединение в мосты.</Problem>}
      {conflict?<Problem>В работах разные правила общей подготовки. Попросите владельца сверить шаблоны.</Problem>:
        complete&&<StockPlan teeth={row.teeth} works={works.map((w,i)=>({...w,stock_plan:selectedItems[i].stock_plan}))}/>}
    </>}
    <Field label="Результат сверки" placeholder={linked?'Что изменилось в файле?':'Для возврата укажите причину'} maxLength={400} value={note} onChange={e=>setNote(e.target.value)}/>
    <Confirm checked={confirmed} set={confirm}>{linked?'Изменения проверены':'Проверил состав, материалы и соответствие каталогу'}</Confirm>
    <Problem>{send.error}</Problem>
    <div className="flex flex-wrap gap-2">
      <Button type="button" disabled={!confirmed||!ready||send.pending} onClick={()=>submit('approved')}>Подтвердить сверку</Button>
      <Button type="button" variant="outline" disabled={!note.trim()||send.pending} onClick={()=>submit('rejected')}>Вернуть с замечанием</Button>
    </div>
  </fieldset>
}

const detailLink=id=>'#/journal/dental?project='+id
const mappingKey=(row,catalog)=>JSON.stringify([row.assignment_revision,catalog,row.suggested])

function Transfer({row,technicians,csrf,refresh}) {
  const available=technicians.filter(t=>t.id!==row.technician_id)
  const [tech,select]=useState(available.length===1?available[0].id:'')
  const [reason,describe]=useState('')
  const transfer=useMutation(csrf)
  const disabled=!row.technician_enabled
  return <details className="space-y-3 border-t pt-4" open={disabled||undefined}>
    <summary className="cursor-pointer font-medium text-primary">Передать другому технику</summary>
    {disabled&&<Problem>У назначенного техника больше нет доступа. Передайте задание для продолжения работы.</Problem>}
    {available.length?<div className="space-y-3">
      <Choice label="Новый исполнитель" value={tech} onValueChange={select}
        options={available.map(t=>[t.id,t.name])}/>
      <Field label="Основание передачи" value={reason} onChange={e=>describe(e.target.value)} maxLength={300}/>
      <p className="text-sm text-muted-foreground">Прежний исполнитель потеряет доступ к этой сверке. Файл и номер версии сохранятся.</p>
      <Problem>{transfer.error}</Problem>
      <Button type="button" disabled={!reason.trim()||transfer.pending||!available.some(t=>t.id===tech)}
        onClick={()=>transfer.send('dental-project-transfer',{id:row.id,technician_id:tech,reason,
          assignment_revision:row.assignment_revision},refresh)}>Передать сверку</Button>
    </div>:<p className="text-muted-foreground">Для передачи нужен ещё один действующий техник.</p>}
  </details>
}

function LoadProject({row,csrf}) {
  const open=useMutation(csrf)
  const {revision,mode,draft_id}=row.draft
  const link=id=>id?'#/journal/new?draft='+id:'#/journal/new'
  const transfer=separate=>open.send('dental-project-open',
    {id:row.id,draft_revision:separate?null:revision,...(separate&&{separate:true})},
    result=>{window.location.hash=link(result.draft_id)})
  if (mode==='same') return <div className="space-y-3">
    <p>Проект уже в вашем черновике.</p>
    <Button asChild variant="outline"><a href={link(draft_id)}>Продолжить черновик</a></Button>
  </div>
  return <div className="space-y-3">
    <p className="text-muted-foreground">{mode==='busy'?'Для проекта можно начать отдельный наряд. Другой черновик сохранится.':
      mode==='compatible'?'Заполним только работы. Данные приёмки этой клиники сохранятся.':
      'После переноса выберите врача и проверьте параметры. Резерв появится при приёмке наряда.'}</p>
    <Problem>{open.error}</Problem>
    <div className="flex flex-wrap gap-2">
      {mode!=='busy'&&<Button type="button" disabled={open.pending} onClick={()=>transfer(false)}>Перенести в черновик</Button>}
      {mode!=='free'&&<Button type="button" variant={mode==='busy'?'default':'outline'} disabled={open.pending}
        onClick={()=>transfer(true)}>В отдельный черновик</Button>}
      {mode==='busy'&&<Button asChild variant="outline"><a href={link(draft_id)}>Продолжить черновик</a></Button>}
    </div>
  </div>
}

function Transfers({changes}) {
  if (!changes?.length) return null
  return <details className="space-y-2 text-sm">
    <summary className="cursor-pointer font-medium">История передач · {changes.length}</summary>
    {changes.map(h=><div key={h.revision} className="border-t pt-2 [overflow-wrap:anywhere]">
      <p>{h.previous} → {h.technician}</p>
      <p>{h.reason}</p>
      <p className="text-muted-foreground">{h.author} · {date(h.changed_at,true)}</p>
    </div>)}
  </details>
}

export function ProjectDecision({focus,csrf}) {
  const result=useQuery('dental-projects',{focus:focus||''},30000)
  const [feedback,setFeedback]=useState('')
  const [compare,setCompare]=useState(false)
  return <>
    <Heading title="Сверка DentalCAD" back="#/notifications">
      <Button variant="outline" type="button" onClick={result.refresh}><RefreshCw/>Обновить</Button>
    </Heading>
    <Result state={result}>{({rows:[row],technicians})=>!row?
      <p className="panel p-5">Версия больше недоступна. Проверьте последние уведомления.</p>:
      <section className="panel min-w-0 space-y-4 p-4 sm:p-5" aria-label="Сверка проекта">
        <header className="space-y-1">
          <h2 className="text-lg font-semibold [overflow-wrap:anywhere]">{row.clinic}</h2>
          <p className="text-sm">Версия {row.revision} · {states[row.state]} · {row.technician} · {date(row.decision_at||row.created_at,true)}</p>
          <ProjectNumber row={row}/>
        </header>
        {row.note&&<div className="rounded-lg border p-3 text-sm [overflow-wrap:anywhere]">
          <strong>Результат сверки</strong><p className="mt-1">{row.note}</p></div>}
        {feedback&&<p role="status" className="text-sm text-primary">{feedback}</p>}
        <Comparison teeth={row.teeth} previous={row.previous}/>
        {row.mapping&&<div className="space-y-2 text-sm [overflow-wrap:anywhere]">
          <strong>Работы из каталога</strong>
          {row.mapping.map(w=><p key={w.teeth[0]}>{w.teeth.join(', ')} · {w.item.name} · {w.item.sku}</p>)}
          {!row.order_id&&<StockPlan teeth={row.teeth} works={row.mapping}/>}
        </div>}
        {row.order_id?<Button asChild><a href={'#/orders/'+row.order_id+'?tab=files'}>Открыть наряд № {row.order_number}</a></Button>:
          row.mapping&&<LoadProject row={row} csrf={csrf}/>}
        {row.state==='pending'&&<Transfer key={row.assignment_revision} row={row} technicians={technicians} csrf={csrf}
          refresh={()=>{setFeedback('Сверка передана. Новое задание появится у назначенного техника.');result.refresh()}}/>}
        <Transfers changes={row.transfers}/>
        {!row.order_id&&<>
          <Button type="button" variant="outline" aria-expanded={compare} onClick={()=>setCompare(!compare)}>Сравнить выгрузку</Button>
          {compare&&<Inbox clinic={row.clinic_id} orderGuid={row.guid} csrf={csrf}
            onChange={saved=>{window.location.hash=detailLink(saved.id);result.refresh()}}/>}
        </>}
      </section>}
    </Result>
  </>
}

export function ProjectQueue({csrf,focus}) {
  const [page,set]=useState(1)
  const [sent,done]=useState(false)
  const projects=useQuery('dental-projects',focus?{focus}:{page},30000)
  const data=projects.data
  if (focus) return <>
    <Heading title="Сверка DentalCAD" back="#/production"/>
    {sent?<div className="panel space-y-3 p-5" role="status">
      <p>Результат отправлен сотруднику приёмки.</p>
      <Button asChild variant="outline"><a href="#/production">К моим заданиям</a></Button>
    </div>:<Result state={projects}>{({rows:[row],catalog})=>row?
      <section className="panel min-w-0 p-4 sm:p-5" aria-label="Сверка DentalCAD">
        <h2 className="text-lg font-semibold [overflow-wrap:anywhere]">{row.clinic} · {row.order_number?'Наряд № '+row.order_number:'Новый наряд'}</h2>
        <Mapping key={mappingKey(row,catalog)} row={row} catalog={catalog} csrf={csrf} refresh={()=>done(true)}/>
      </section>:<p className="panel p-5">Сверка закрыта или передана другому сотруднику. Проверьте свои задания.</p>}</Result>}
  </>
  if (projects.error) return <Problem>{projects.error}</Problem>
  if (!data||!data.rows.length&&page===1) return null
  return <section className="panel mb-4 min-w-0 space-y-2 p-4" aria-label="Сверка DentalCAD">
    <h2 className="font-semibold">Сверка DentalCAD</h2>
    {data.rows.map(row=><details key={row.id} className="min-w-0 border-t pt-2">
      <summary className="cursor-pointer break-words py-1 text-sm font-medium">{row.clinic} · {row.order_number?'Наряд № '+row.order_number:'Новый наряд'} · {row.teeth.filter(t=>t.active).map(t=>t.tooth).join(', ')}</summary>
      <Mapping key={mappingKey(row,data.catalog)} row={row} catalog={data.catalog} csrf={csrf} refresh={projects.refresh}/>
    </details>)}
    <Pages page={page} set={set} more={data.more}/>
  </section>
}
