import { useRef, useState } from 'react'
import { FileBox, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Checkbox } from '@/components/ui/checkbox'
import { useMutation, useQuery } from './api'
import { Field, Choice, Problem, Result, date } from './ui'
import { readDentalProject } from './dental-project-file'

const labels={AnatomicCrown:'Коронка',Coping:'Каркас',Veneer:'Винир',AnatomicInlay:'Вкладка',
  AnatomicPontic:'Промежуточная часть моста',Antagonist:'Антагонист',HealthyTooth:'Без работы',MissingTooth:'Отсутствует'}
const states={pending:'На сверке',approved:'Сверено',rejected:'Требуется уточнение'}
const describe=t=>[Object.hasOwn(labels,t.type)?labels[t.type]+' ('+t.type+')':t.type,t.material,t.shade,
  t.incisal&&'режущий край '+t.incisal,t.gingival&&'шейка '+t.gingival,t.implant!=='None'&&t.implant,
  t.abutment,t.connector&&'соединитель',t.situ&&'предварительный скан'].filter(Boolean).join(' · ')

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
          state:last?.state,confirmed:checked,recheck:!!same},refresh)}>Передать технику</Button>
    </>}
  </div>
}

function ProjectSummary({row,onAttach,filled,changed}) {
  return <div className="space-y-2 border-t pt-3 text-sm">
    <p className="break-all font-medium">{row.guid}</p>
    <p>Версия {row.revision} · {states[row.state]} · {row.technician}</p>
    {row.note&&<p className="break-words">{row.note}</p>}
    <details>
      <summary className="mb-2 cursor-pointer text-primary">Зубы и материалы · {row.teeth.filter(t=>t.active).map(t=>t.tooth).join(', ')}</summary>
      <Comparison teeth={row.teeth} previous={row.previous}/>
    </details>
    {row.order_id?<Button type="button" asChild variant="outline">
      <a href={'#/orders/'+row.order_id+'?tab=files'}>Открыть наряд № {row.order_number}</a></Button>:
      row.mapping&&<div className="space-y-2">
        {row.mapping.map(w=><p key={w.teeth[0]}>{w.teeth.join(', ')} · {w.item.name} · {w.item.sku}</p>)}
        {changed?<p>Работы предыдущей версии доступны после снятия выбранного файла.</p>:
          filled?<p>Чтобы сохранить текущие работы, завершите этот наряд перед импортом.</p>:
          <Button type="button" onClick={()=>onAttach(row)}>Заполнить работы</Button>}
      </div>}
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
          <p className="break-all font-medium">Случай {file.guid}</p>
          <Comparison teeth={file.teeth} previous={last?.teeth}/>
          <p>Проверьте клинику и технические поля до передачи. Файл, сведения из раздела пациента и общие заметки останутся в браузере.</p>
          <Send key={file.source_hash+(last?.id||'')} clinic={clinic} csrf={csrf} meta={file} last={last}
            options={technicians} refresh={()=>{projects.refresh();onChange?.()}}/>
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
    <details className="space-y-2 text-sm"><summary className="cursor-pointer break-all text-primary">{row.guid} · версия {row.revision} · {row.technician}</summary>
      <Comparison teeth={row.teeth}/></details>:
    <Problem>Проект обновлён или уже в наряде. Уберите прежнюю привязку и откройте актуальную версию.</Problem>}</Result>
}

export function ProjectHistory({clinic,projects,csrf,refresh}) {
  const [open,set]=useState(false)
  if (!projects?.length) return null
  return <section className="min-w-0 space-y-3 rounded-xl border p-3 text-sm">
    <h3 className="break-all font-semibold">DentalCAD · {projects[0].guid}</h3>
    {projects.map((row,i)=><details key={row.revision} className="space-y-2">
      <summary className="cursor-pointer">Версия {row.revision} · {row.original?'Принята в наряд':states[row.state]} · {row.technician}</summary>
      <p>{row.author} · {date(row.created_at,true)}</p>
      <Comparison teeth={row.teeth} previous={projects[i+1]?.teeth}/>
      {row.decision_at&&<p className="break-words">Сверка · {date(row.decision_at,true)} · {row.note}</p>}
    </details>)}
    <p>Сверка описания не меняет изделия, сканы и расчёты. Замену скана согласуйте в списке исходников.</p>
    <Button type="button" variant="outline" size="sm" onClick={()=>set(!open)}>Сравнить выгрузку</Button>
    {open&&<Inbox clinic={clinic} orderGuid={projects[0].guid} csrf={csrf} onChange={refresh}/>}
  </section>
}

function Mapping({row,catalog,csrf,refresh}) {
  const active=row.teeth.filter(t=>t.active)
  const [groups,group]=useState(()=>Object.fromEntries(active.map(t=>[t.tooth,t.tooth])))
  const [choices,choose]=useState(row.suggested||{})
  const [confirmed,confirm]=useState(false)
  const [note,setNote]=useState('')
  const send=useMutation(csrf)
  const linked=!!row.order_number
  const roots=active.filter(t=>groups[t.tooth]===t.tooth)
  const sets=roots.map(r=>active.filter(t=>groups[t.tooth]===r.tooth))
  const items=sets.map(([t,...rest])=>catalog.filter(i=>i.journal_kind==='ask'||i.journal_kind===(rest.length?'bridge':'single')))
  const works=sets.map((list,i)=>{
    const item=items[i].find(p=>p.id===choices[list[0].tooth])
    return {teeth:list.map(t=>t.tooth),catalog_id:item?.id,production_revision:item?.production_revision}
  })
  const ready=linked?!!note.trim():works.length<=20&&works.every(w=>!!w.catalog_id)
  const submit=decision=>send.send('dental-project-review',{id:row.id,decision,note,confirmed,
    ...(decision==='approved'&&!linked&&{works})},refresh)
  return <fieldset disabled={send.pending} className="min-w-0 space-y-3 py-3 text-sm">
    <p className="break-all text-muted-foreground">Случай {row.guid} · {date(row.created_at,true)}</p>
    <Comparison teeth={row.teeth} previous={row.previous}/>
    {linked?<p>Сравните изменения с нарядом № {row.order_number}. Укажите, что нужно перепроверить. Сверка не меняет принятые работы или версии сканов.</p>:<>
      <p>Проверьте материал и выберите работу по каждой позиции. Для моста объедините его звенья с первым зубом конструкции. Антагонисты исключены.</p>
      {active.length>1&&<div className="grid gap-3 md:grid-cols-2">{active.slice(1).map(t=>{
        const rootsBefore=roots.filter(r=>r.tooth<t.tooth&&((+r.tooth<30)===(+t.tooth<30)))
        const parent=groups[t.tooth]
        if (!rootsBefore.length) return null
        return <Choice key={t.tooth} label={'Конструкция · '+t.tooth} value={parent}
          options={[[t.tooth,'Отдельное изделие'],...rootsBefore.map(r=>[r.tooth,'В мост с '+r.tooth])]}
          onValueChange={v=>{
            const next={...groups,[t.tooth]:v}
            for (const tooth in groups) if (groups[tooth]===t.tooth) next[tooth]=v
            group(next);choose({});confirm(false)
          }}/>
      })}</div>}
      {works.map((w,i)=>{
        const root=w.teeth[0]
        const selected=items[i].find(p=>p.id===w.catalog_id)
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
    </>}
    <Field label="Результат сверки" maxLength={400} value={note} onChange={e=>setNote(e.target.value)}/>
    <Confirm checked={confirmed} set={confirm}>{linked?'Изменения проверены':'Проверил состав, материалы и соответствие каталогу'}</Confirm>
    <Problem>{send.error}</Problem>
    <div className="flex flex-wrap gap-2">
      <Button type="button" disabled={!confirmed||!ready||send.pending} onClick={()=>submit('approved')}>Подтвердить сверку</Button>
      <Button type="button" variant="outline" disabled={!note.trim()||send.pending} onClick={()=>submit('rejected')}>Вернуть с замечанием</Button>
    </div>
  </fieldset>
}

export function ProjectQueue({csrf}) {
  const [page,set]=useState(1)
  const projects=useQuery('dental-projects',{page},30000)
  const data=projects.data
  if (projects.error) return <Problem>{projects.error}</Problem>
  if (!data||!data.rows.length&&page===1) return null
  return <section className="panel mb-4 min-w-0 space-y-2 p-4" aria-label="Сверка DentalCAD">
    <h2 className="font-semibold">Сверка DentalCAD</h2>
    {data.rows.map(row=><details key={row.id} className="min-w-0 border-t pt-2">
      <summary className="cursor-pointer break-words py-1 text-sm font-medium">{row.clinic} · {row.order_number?'Наряд № '+row.order_number:'Новый наряд'} · версия {row.revision} · {row.teeth.filter(t=>t.active).map(t=>t.tooth).join(', ')}</summary>
      <Mapping key={JSON.stringify([data.catalog,row.suggested])} row={row} catalog={data.catalog} csrf={csrf} refresh={projects.refresh}/>
    </details>)}
    <Pages page={page} set={set} more={data.more}/>
  </section>
}
