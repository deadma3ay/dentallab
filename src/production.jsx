import { LocalRegister, RegisterTools } from './register-tools'
import { Fragment, useEffect, useRef, useState } from 'react'
import { ScanTag, isTag } from './labels'
import { TaskScans } from './cad'
import { Coordination } from './order-leads'
import { ReserveDelta } from './reserve-review'
import { guided, TechnicianDecision } from './dispatch'
import { ShiftControl, ShiftInbox } from './shift-handover'
import { StationControl } from './equipment'
import { ContractWork, ContractDeadline } from './contract-work'
import { Manufacturing, RunHistory } from './manufacturing'
import { useConsumption, UsedLots } from './production-lots'
import { usageLabel } from './consumption-source'
import { UsageCorrection, UsageHistory } from './usage-corrections'
import { CheckEditor, ReviewDetails } from './quality-review'
import { BookOpen, ListChecks, Users, CircleCheck, Clock3, Flag, Pause, Pencil, Play, Plus, Timer } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { useMutation, useRegisterQuery, useQuery } from './api'
import { TaskHelp } from './task-help'
import { operationUnitOptions } from './operation-billing'
import { EstimateControl, ProductionTimer } from './production-timer'
import { ProjectQueue } from './dental-projects'
import { TeamLoad, TeamOverview, workloadNames } from './team-load'
import { asMaterialLine, MaterialRule, ProductionMaterialForm } from './material-options'
import { Actions, DeleteButton, HistorySummary, Choice, Empty, Field, Heading, Problem, Result, SearchBox, date, fields, rub } from './ui'

import { qty, outstanding, deficit, supplies, shortages, taskBlocker, taskState } from './task-status'

const reserveStates={pending:'На согласовании',approved:'Согласовано дополнительно',rejected:'Запрос отклонён',canceled:'Запрос отменён'}
const reportAction=action=>action==='production-run'||action==='production-output'
const familiar=(task,result)=>result?.duplicate&&[...(task?.outputs||[]),...(task?.runs||[])].some(r=>r.id===result.id)

function TaskDigitalSource({ task }) {
  const source=task.source_snapshot
  if (!source) return null
  return <div className="text-xs text-muted-foreground">
    {source.versions?.length?source.versions.map(file=><a key={file.id} className="table-link block"
      href={'/api.php?action=cad-download&id='+file.id}>{file.title}.{file.format} · версия {file.version}</a>):
      source.reference&&<span>Проверенный исходник · {source.reference}</span>}
  </div>
}

function startTask(task,run) {
  return run('production-start',task,{start_version:task.start_version,material_revision:Number(task.material_revision)})
}

function TaskScanAction({task,run,pending}) {
  const [opened,setOpened]=useState(null)
  if (!task.technician_id||!task.uses_scan||task.outsourced||(!task.scan_ready&&!task.source_snapshot)) return null
  const item=[task.item_name,task.item_teeth,task.item_shade].filter(Boolean).join(' · ')
  const changed=opened&&(opened.start_version!==task.start_version||opened.started_at!==task.started_at)
  const blocked=taskBlocker(task)
  return <Dialog open={!!opened} onOpenChange={open=>setOpened(open?task:null)}>
    <DialogTrigger asChild>
      <Button variant="link" size="sm" className="px-0" aria-label={'Открыть сканы · '+item}>Открыть сканы</Button>
    </DialogTrigger>
    <DialogContent className="max-h-[92svh] overflow-y-auto text-sm sm:max-w-xl">
      <DialogHeader className="pr-5 text-left [overflow-wrap:anywhere]">
        <DialogTitle>Наряд № {task.number} · {item}</DialogTitle>
        <DialogDescription>{task.name}</DialogDescription>
      </DialogHeader>
      {changed?<Problem>Задание изменилось. Закройте окно и проверьте сканы заново.</Problem>:
        opened&&<TaskScans task={opened}>
          {blocked&&<p className="font-medium">{blocked}</p>}
          {!blocked&&!task.started_at&&<DialogFooter>
            <Button className="max-lg:min-h-11" disabled={pending} onClick={()=>startTask(opened,run)}>
              <Timer/>Взять в работу
            </Button>
          </DialogFooter>}
        </TaskScans>}
    </DialogContent>
  </Dialog>
}

function ExtraSupplies({step,materials,order,update}) {
  const rows=step.extra_materials??[]
  const available=materials.filter(m=>m.id!==step.material_id)
  function edit(index,patch) {update(rows.map((s,i)=>i===index?{...s,...patch}:s))}
  return <section className="space-y-3">
    {rows.map((row,i)=>{
      const current=materials.find(m=>m.id===row.material_id)
      return <div className="flex flex-wrap items-end gap-2" key={row.key}>
        <Choice className="min-w-0 flex-[2_1_210px]" label={'Дополнительный материал '+(i+1)}
          value={row.material_id} onValueChange={material_id=>edit(i,{material_id,replacement_ids:[]})}
          options={available.filter(m=>!rows.some((s,j)=>i!==j&&s.material_id===m.id))
            .map(m=>[m.id,m.name+' · '+m.sku+' ('+m.unit+')'])} />
        <Field className="min-w-0 flex-[1_1_150px]" required inputMode="decimal" value={row.quantity}
          label={(order?'На наряд':'На конструкцию')+(current?', '+current.unit:'')}
          onChange={event=>edit(i,{quantity:event.target.value})} />
        <DeleteButton size="icon" aria-label={'Убрать материал '+(i+1)}
          onClick={()=>update(rows.filter((_,j)=>i!==j))}/>
        <MaterialRule materials={materials} line={row} onChange={replacement_ids=>edit(i,{replacement_ids})}/>
      </div>
    })}
    {available.length>rows.length&&<Button size="sm" type="button" variant="outline" disabled={rows.some(s=>!s.material_id)}
      onClick={()=>update([...rows,{key:crypto.randomUUID(),material_id:'',quantity:''}])}><Plus />Ещё материал</Button>}
    {rows.length>0&&<p className="text-sm text-muted-foreground">Все материалы входят в себестоимость. При тарифе за грамм или миллилитр клиника оплачивает расход основного материала.</p>}
  </section>
}

export function ProductionTemplate({ item, csrf, orderId, onSaved }) {
  const [revision,setRevision]=useState(item.production_revision)
  const [checks,setChecks]=useState(()=>(item.quality_checks??[]).map(label=>({key:crypto.randomUUID(),label})))
  const stock=useQuery('stock',{options:'1'})
  const staff=useQuery('technicians')
  const pay=useQuery('piecework-settings')
  const work=step=>pay.data?.codes?.find(c=>c.id===step.work_code_id)
  const mutation=useMutation(csrf)
  const [steps,setSteps]=useState(()=>(item.production_template??[]).map(step=>({
    ...step,days:step.outsourced?step.minutes/1440:1,quantity:qty(step.quantity),key:crypto.randomUUID(),billing_rate:(Number(step.billing_rate??0)/100).toFixed(2),
    extra_materials:(step.extra_materials||[]).map(row=>({...row,quantity:qty(row.quantity),key:crypto.randomUUID()})),
    billing_unit:step.billing_unit??'minute',billing_included:step.billing_included??true,
    labor_cost_hour:step.labor_cost_hour==null?'':(step.labor_cost_hour/100).toFixed(2),
    equipment_cost_hour:step.equipment_cost_hour==null?'':(step.equipment_cost_hour/100).toFixed(2),
  })))
  const [saved,setSaved]=useState(false)
  function change(index,patch) {
    setSteps(rows=>rows.map((row,i)=>i===index?{...row,...patch}:row))
    setSaved(false)
  }
  return <section className="panel mt-4 space-y-4 p-5">
    <h2 className="font-semibold">{orderId?'План · '+item.name:'Шаблон производства'}</h2>
    <p className="text-sm text-muted-foreground">Операции выполняются по порядку. Время и расход задаются на одну конструкцию.</p>
    <Result state={stock}>{materials=><form className="space-y-4" onSubmit={event=>{
      event.preventDefault()
      const quality_checks=checks.map(row=>row.label.trim())
      if (orderId) mutation.send('production-plan-position',{order_id:orderId,item_id:String(item.id),steps,quality_checks},onSaved)
      else mutation.send('production-template',{id:item.id,steps,quality_checks,production_revision:revision},saved=>{
        setRevision(saved.production_revision)
        setSaved(true)
        onSaved?.(saved)
      })
    }}>
      {steps.map((step,index)=><fieldset key={step.key} className="space-y-3 rounded-lg border p-4">
        <div className="flex items-center justify-between"><legend className="text-sm font-semibold">Операция {index+1}</legend>
          <DeleteButton size="icon" aria-label="Убрать операцию" onClick={()=>{setSteps(rows=>rows.filter((_,i)=>i!==index));setSaved(false)}}/></div>
        <Label className="gap-2">
          <Checkbox checked={!!step.outsourced} onCheckedChange={v=>change(index,{outsourced:v===true,days:step.days||1,
            technician_id:'',assignee:'',work_code_id:'',material_id:'',quantity:'',extra_materials:[],replacement_ids:undefined,
            billing_included:true,billing_unit:'minute',billing_rate:'0',minutes:'',labor_cost_hour:'',equipment_cost_hour:''})}/>
          Внешнее производство
        </Label>
        <div className="form-grid">
          <Field label="Название" name={'name-'+index} required value={step.name} onChange={event=>change(index,{name:event.target.value})} />
          {step.outsourced?<Field label="Срок, дней" name={'days-'+index} type="number" min={1} max={365} required
            value={step.days} onChange={event=>change(index,{days:event.target.value})}/>:<>
          {pay.data?.enabled&&<Choice label="Операция для выработки" value={step.work_code_id||'none'} options={[
            ['none','Без сдельного начисления'],...pay.data.codes.map(c=>[c.id,c.code+' · '+c.title])]}
            onValueChange={id=>{
              const next=pay.data.codes.find(c=>c.id===id)
              change(index,{work_code_id:next?.id??'',assignee:'',technician_id:'',name:step.name||next?.title||''})
            }}/>}
          {work(step)?.dispatch==='scan'?<p className="self-end text-sm text-muted-foreground">По бирке · любой техник с допуском</p>:
          <Result state={staff}>{people=><Choice label={orderId?'Техник':'Техник по умолчанию'} name={'technician-'+index}
            value={step.technician_id||'none'} onValueChange={value=>change(index,{technician_id:value==='none'?'':value})}
            options={[['none',step.work_code_id?'По правилам календаря':'Назначать в заказе'],...people.map(person=>[person.id,person.name])]} />}</Result>}
          {!step.technician_id&&!step.work_code_id&&<Field label="Имя исполнителя без учётной записи" name={'assignee-'+index} value={step.assignee}
            onChange={event=>change(index,{assignee:event.target.value})} />}
          <Field label="Норматив, мин." name={'minutes-'+index} type="number" min={1} max={480} required
            value={step.minutes} onChange={event=>change(index,{minutes:event.target.value})} />
          <Choice label={step.extra_materials?.length?'Основной материал':'Складской материал'} name={'material-'+index} value={step.material_id||'none'}
            onValueChange={value=>change(index,{material_id:value==='none'?'':value,replacement_ids:value==='none'?undefined:[]})}
            options={[...(step.extra_materials?.length?[]:[['none','Без расхода']]),
              ...materials.filter(m=>!step.extra_materials?.some(s=>s.material_id===m.id)).map(row=>[row.id,row.name+' · '+row.sku+' ('+row.unit+')'])]} />
          {step.material_id&&<Field label={work(step)?.basis==='order'?'Расход на наряд':'Расход на конструкцию'} name={'quantity-'+index} value={step.quantity} required
            onChange={event=>change(index,{quantity:event.target.value})} inputMode="decimal" />}
          </>}
        </div>
        {step.outsourced?<p className="text-sm text-muted-foreground">Подрядчика и стоимость укажите в наряде. Склад и время техников не расходуются.</p>:<>
        <MaterialRule materials={materials} line={step} onChange={replacement_ids=>change(index,{replacement_ids})}/>
        {step.material_id&&<ExtraSupplies step={step} materials={materials} order={work(step)?.basis==='order'}
          update={extra_materials=>change(index,{extra_materials})} />}
        <div className="form-grid">
          <Field label="Себестоимость труда, ₽/ч" name={'labor-cost-'+index} inputMode="decimal" value={step.labor_cost_hour}
            onChange={event=>change(index,{labor_cost_hour:event.target.value})} />
          <Field label="Себестоимость оборудования, ₽/ч" name={'equipment-cost-'+index} inputMode="decimal" value={step.equipment_cost_hour}
            onChange={event=>change(index,{equipment_cost_hour:event.target.value})} />
        </div>
        <p className="text-sm text-muted-foreground">Укажите 0, если расхода нет. Пустое поле отмечается как неизвестный тариф.</p>
        {work(step)?.basis==='order'&&<p className="text-sm">Подготовку поставьте первой. Норма, резерв и начисление применяются один раз на наряд.</p>}
        <Label className="gap-2">
          <Checkbox checked={step.billing_included} onCheckedChange={value=>change(index,{billing_included:value===true})} />
          Включить в цену конструкции
        </Label>
        {!step.billing_included&&<div className="form-grid">
          <Choice label="Единица тарифа" name={'billing-unit-'+index} value={step.billing_unit}
            onValueChange={value=>change(index,{billing_unit:value})} options={operationUnitOptions} />
          <Field label="Тариф, ₽" name={'billing-rate-'+index} inputMode="decimal" value={step.billing_rate} required
            onChange={event=>change(index,{billing_rate:event.target.value})} />
        </div>}
        </>}
      </fieldset>)}
      <CheckEditor rows={checks} manual={Boolean(orderId)} onChange={values=>{setChecks(values);setSaved(false)}} />
      <Problem>{mutation.error}</Problem>
      {pay.data?.enabled&&<a className="table-link block text-sm" href="#/piecework/settings">Операции, допуски и ставки техников</a>}
      <div className="flex flex-wrap items-center gap-2">
        <Button type="button" variant="outline" disabled={steps.length>=12} onClick={()=>{
          setSteps(rows=>[...rows,{key:crypto.randomUUID(),name:'',assignee:'',minutes:'',material_id:'',quantity:'',
            billing_included:true,billing_unit:'minute',billing_rate:'0',labor_cost_hour:'',equipment_cost_hour:''}]);setSaved(false)
        }}><Plus />Операция</Button>
        <Button type="submit" disabled={mutation.pending||Boolean(orderId&&!steps.length)}>{orderId?'Сохранить план':'Сохранить шаблон'}</Button>
        {saved&&<span role="status" className="text-sm text-muted-foreground">Шаблон сохранён</span>}
      </div>
    </form>}</Result>
  </section>
}

export function ProductionQueue({ overviewOnly=false, technician=false, coordination=false, piecework=false, csrf, orderId,project,from }) {
  if (overviewOnly) return <><Heading title="Производство"/><TeamOverview/></>
  if (technician&&project) return <ProjectQueue key={project} focus={project} csrf={csrf}/>
  const back=orderId&&(/^#\/orders(?:\?|$)/.test(from||'')?from:'#/production')
  return <TaskQueue piecework={piecework} technician={technician} coordination={coordination} csrf={csrf} orderId={orderId} back={back}/>
}

function taskRank(task) {
  const blocked=taskBlocker(task)
  if (task.started_at&&!blocked) return 0
  if (task.task_paused_at&&!task.order_paused&&!task.cad_blocked) return 1
  return blocked?3:2
}

function NoTasks({code,legacy,valid,filtered,scoped}) {
  if (code&&!valid) return <Empty title={legacy?'Проверьте старый номер':'Введите номер наряда или полный код бирки'}
    message={legacy?'Введите старый номер без пробелов.':'Например, 125. Если на коробке есть QR-код, нажмите «Сканировать».'}/>
  if (code&&!filtered) return <Empty title="Для вас нет открытых заданий по этой бирке или номеру"
    message={scoped?'Поиск идёт в одном наряде. Для поиска по всем нарядам нажмите «Все заказы».':
      'Проверьте номер. Если он верный, уточните у старшего техника, кому назначена работа.'}/>
  return <Empty title="Нет подходящих открытых заданий" message={filtered?'Выберите «Все открытые» в поле «Состояние».':undefined}/>
}

function TaskQueue({technician,coordination,piecework,csrf,orderId,back}) {
  const [refreshVersion,bump]=useState(0)
  const mutation=useMutation(csrf)
  const [notice,setNotice]=useState(null)
  const showLoad=!technician&&!orderId
  const [view,changeView]=useState(()=>window.history.state?.productionView==='load'?'load':'tasks')
  function setView(next) {
    // Restore the table when returning from a linked order, without adding a history entry.
    window.history.replaceState({...window.history.state,productionView:next},'')
    changeView(next)
  }
  const workload=showLoad&&view==='load'
  const load=useRegisterQuery(showLoad?'orders':null,{workload:'1'},30000)
  const names=workloadNames(showLoad?load.data:[])
  const [query,search]=useState('')
  const [term,setTerm]=useState('')
  useEffect(()=>{
    const timer=setTimeout(()=>setTerm(query.trim()),200)
    return ()=>clearTimeout(timer)
  },[query])
  const [assignee,setAssignee]=useState('all')
  const worker=assignee.startsWith('worker:')?assignee.slice(7):''
  const [tag,setTag]=useState('')
  const tagInput=useRef(null)
  const [legacy,setLegacy]=useState(false)
  const [state,setState]=useState('all')
  const code=tag.trim().replace(/^№\s*/,'').toUpperCase()
  const [lookup,setLookup]=useState('')
  const valid=legacy?/^[А-ЯЁA-Z0-9][А-ЯЁA-Z0-9._/-]{0,79}$/u.test(code):isTag(code)||/^[1-9][0-9]{0,18}$/.test(code)
  useEffect(()=>{
    const timer=setTimeout(()=>setLookup(valid?code:''),160)
    return ()=>clearTimeout(timer)
  },[code,valid,legacy])
  const effectiveTag=lookup&&legacy?'LEGACY:'+lookup:lookup
  const params={...(term?{q:term}:{}),...(worker?{worker}:{}),...(orderId?{order:orderId}:{}),...(lookup?{tag:effectiveTag}:{}),...(state==='estimate'?{needs_estimate:'1'}:{})}
  const result=useRegisterQuery(workload?null:'production-queue',params,20000)
  const unplanned=useRegisterQuery(showLoad&&!workload?'production-unplanned':null)
  function reload() {
    result.refresh()
    if (showLoad) {load.refresh();unplanned.refresh()}
    bump(v=>v+1)
  }
  function focusWorker(row) {
    search('')
    setTerm('')
    setView('tasks')
    setAssignee(row.worker?'worker:'+row.worker:'all')
    setState(row.pool||'all')
  }
  const changeTag=value=>{setTag(value);setState('all');setNotice(null);mutation.setError('')}
  function changeTagType(checked) {
    const old=checked===true
    // Drop the previous lookup before switching between two number systems.
    setLookup('')
    setLegacy(old)
    changeTag(old&&isTag(code)?'':tag)
  }
  function run(action,task,data={}) {
    setNotice(null)
    const scan=lookup&&action==='production-start'?{tag:effectiveTag}:{}
    return mutation.send(action,{id:task.id,order_id:task.order_id,shift_id:task.shift_id,
      equipment_version:task.equipment?.version,...scan,...data},saved=>{
      if (saved.work) setNotice({...saved.work,name:task.name,number:task.number})
      if (reportAction(action)&&familiar(task,saved)) return
      reload()
    },reportAction(action)?undefined:reload)
  }
  const executor=task=>task.outsourced?task.contract?.supplier_name:task.assignee
  const options=[...names].map(([id,name])=>['worker:'+id,name])
  if (worker&&!names.has(worker)) options.push([assignee,'Выбранный исполнитель'])
  const manual=new Set((workload?[]:result.data||[]).filter(t=>!names.size||t.outsourced).map(executor).filter(Boolean))
  if (assignee.startsWith('name:')) manual.add(assignee.slice(5))
  for (const name of manual) options.push(['name:'+name,name])
  options.sort((a,b)=>a[1].localeCompare(b[1],'ru'))
  const groups=[
    ...(!technician?[{key:'assignee',label:'Исполнитель',select:true,options:[['all','Все'],...options]}]:[]),
    {key:'state',label:'Состояние',options:[
      ['all','Все открытые'],['ready','Можно начать'],['active','В работе'],['waiting','Ожидает'],
      ['estimate','Уточнить время'],...(!technician?[['free','Без исполнителя'],['scan','По бирке'],['external','Внешнее производство']]:[]),
    ]},
  ]
  function changeDraft(current,key,value) {
    const next={...current,[key]:value}
    if (['free','scan','external'].includes(next.state)&&next.assignee!=='all') {
      if (key==='state') next.assignee='all'
      else next.state='all'
    }
    return next
  }
  const tagLabel=legacy?'Старый номер или код случая':'Код бирки или номер наряда'
  return <><Heading back={back} title={technician?'Мои задания':'Производство'} description={technician?null:'Задания по исполнителям и срокам'}>
    {showLoad&&<div role="group" aria-label="Вид производства" className="inline-flex max-w-full items-stretch rounded-lg bg-secondary p-1">
      {[['tasks','Задания',ListChecks],['load','Загрузка техников',Users]].map(([key,title,Icon])=>
        <button key={key} type="button" aria-pressed={view===key} onClick={()=>setView(key)}
          className="inline-flex min-h-9 items-center justify-center gap-2 rounded-md px-3 text-sm font-medium text-muted-foreground transition-colors hover:text-foreground aria-pressed:bg-white aria-pressed:text-primary aria-pressed:shadow-sm max-lg:min-h-11 max-sm:px-2">
          <Icon className="size-4 shrink-0 max-sm:hidden" aria-hidden="true"/>{title}
        </button>)}
    </div>}
    {piecework&&<Button variant="outline" asChild><a href="#/piecework">Выработка</a></Button>}
    {orderId&&back!=='#/production'&&<Button variant="outline" asChild><a href="#/production">Все заказы</a></Button>}
  </Heading>
    {workload?<TeamLoad data={load} selected={worker||state} select={focusWorker}/>:<>
    {technician&&coordination&&!orderId&&<ProjectQueue csrf={csrf}/>}
    {coordination&&<Coordination key={orderId||'all'} orderId={orderId} version={refreshVersion} csrf={csrf}/>}
    {technician&&<ShiftInbox key={refreshVersion} orderId={orderId} csrf={csrf} reload={reload}/>}
    <Problem>{mutation.error}</Problem>
    {notice&&<p className="panel mb-4 p-4 text-sm" role="status">№ {notice.number} · {notice.name} · Выполнено, ожидает подтверждения · {rub(notice.amount)}.{' '}
      <a className="table-link" href="#/piecework">Моя выработка</a></p>}
    <section className="panel" aria-label="Задания">
      <RegisterTools label={technician?tagLabel:'Поиск заданий'} query={query} onSearch={search}
        placeholder="Наряд, операция, конструкция, материал или исполнитель" groups={groups}
        values={{state,assignee}} changeDraft={changeDraft}
        onApply={next=>{setAssignee(next.assignee||'all');setState(next.state)}}
        searchField={technician?<SearchBox inputRef={tagInput} label={tagLabel} maxLength={80}
          value={tag} placeholder={tagLabel} onChange={event=>changeTag(event.target.value)}
          onKeyDown={event=>{if (event.key==='Enter'&&valid) {
            event.preventDefault()
            setLookup(code)
            event.currentTarget.select()
          }}}/>:null}>
        <span data-production-columns="" className="empty:hidden"/>
        {technician&&<ScanTag legacy={legacy} onLegacyChange={changeTagType} manualRef={tagInput} onRead={changeTag}/>}
      </RegisterTools>
      {technician&&(tag||legacy)&&<div className="registry-results">
        {(legacy||code&&!isTag(code))&&<Label className="gap-2 max-lg:min-h-11">
          <Checkbox checked={legacy} onCheckedChange={changeTagType}/>Старая бирка перенесённого наряда
        </Label>}
        <Button variant="link" size="sm" onClick={()=>{setLegacy(false);setLookup('');changeTag('')}}>Все задания</Button>
      </div>}
      <Result state={result}>{tasks=>{
      if (result.dataKey!==JSON.stringify(params)||query.trim()!==term||((valid||!code)&&lookup!==code)) return null
      const visible=tasks.filter(task=>lookup===code&&
        (assignee==='all'||worker||'name:'+executor(task)===assignee)&&
        ((['free','scan'].includes(state)&&!task.outsourced&&!task.assignee&&state===(task.work_dispatch==='scan'?'scan':'free'))||
        state==='all'||state==='estimate'||(state==='external'&&task.outsourced)||state===(taskBlocker(task)?'waiting':task.started_at?'active':'ready')))
      // Keep active timers in reach after reload, and sort matches by readiness.
      // Stable sort preserves the server's deadline order within each group.
      if (technician) visible.sort((a,b)=>taskRank(a)-taskRank(b))
      if (!lookup) {
        const needsAction=t=>Boolean(t.help&&(technician?t.help.answer:!t.help.answer))
        visible.sort((a,b)=>Number(needsAction(b))-Number(needsAction(a)))
      }
      const byId=new Map(tasks.map(t=>[t.id,t]))
      const stateLabel=technician?'Что делать':'Состояние'
      const columns=['Наряд','Операция','Конструкция','Зубы','Оттенок','Кол-во','Материал','Срок',...(!technician?['Исполнитель']:[]),stateLabel]
      return <>
        {visible.length?<Table className={technician?'tech-queue':'tech-queue owner-queue'} aria-label="Производственные задания">
          <TableHeader><TableRow>{columns.map(label=><TableHead key={label}>{label}</TableHead>)}</TableRow></TableHeader>
          <TableBody>{visible.map(task=>{
            const expanded=technician&&task.started_at&&Boolean(task.material_id||task.extra_materials?.length)
            const preparation=technician&&task.prior_open&&byId.get(task.batch_task_id)
            const blocked=taskBlocker(task,preparation)
            const StateIcon=blocked?Clock3:task.started_at?Timer:CircleCheck
            const lead=task.lead_name&&<small className="block max-w-56 whitespace-normal break-words text-muted-foreground">Главный техник · {task.lead_name}</small>
            const whole=task.work_basis==='order'
            const material=task.item_material||task.material
            const shortMaterial=task.material&&task.material!==material&&!task.extra_materials?.length&&shortages(task).length>0
            return <Fragment key={task.id}><TableRow>
            <TableCell data-label="Наряд">{technician?<><span>№ {task.number}</span>
              <small className="block text-muted-foreground">{task.item_tag||task.case_code}</small>
              <TaskScanAction task={task} run={run} pending={mutation.pending}/></>:
              <a data-row-link="" className="table-link" href={'#/orders/'+task.order_id+'?tab=work'}>№ {task.number}</a>}</TableCell>
            <TableCell data-label="Операция"><span className="font-semibold">{task.name}</span>
              {technician&&!task.started_at&&<small className="block text-primary">
                {task.technician_id?'Назначено мне':'Свободно · по бирке'}
              </small>}
              {task.rework_of&&<p className="max-w-60 whitespace-normal break-words text-sm text-amber-800">Доработка · {task.rework_reason}</p>}
              {task.work_content&&task.work_content!==task.name&&<small className="block">{task.work_content}</small>}
              {technician?lead:<TaskDigitalSource task={task} />}</TableCell>
            <TableCell data-label="Конструкция">{whole?'На весь наряд':task.item_name||'—'}
              {task.implant_system&&<small className="block">Система импланта · {task.implant_system}</small>}
              {!whole&&task.no_input_reason&&<small className="block">Без исходника · {task.no_input_reason}</small>}
              {task.technical_note&&<small className="block whitespace-pre-wrap">{task.technical_note}</small>}
            </TableCell>
            <TableCell data-label="Зубы" data-empty={whole||!task.item_teeth}>{whole?'—':task.item_teeth||'—'}</TableCell>
            <TableCell data-label="Оттенок" data-empty={whole||!task.item_shade}>{whole?'—':task.item_shade||'—'}</TableCell>
            <TableCell data-label="Кол-во" data-empty={whole||!task.item_quantity}>
              {whole||!task.item_quantity?'—':<>{task.item_quantity} {task.item_unit}</>}
            </TableCell>
            <TableCell data-label="Материал" data-empty={!material}>{material||'—'}
              {shortMaterial&&<small className="block text-amber-900">Не хватает · {task.material}</small>}
            </TableCell>
            <TableCell data-label="Срок" className="task-deadline">{task.agreed_due_on?'Этап до '+date(task.agreed_due_on):task.finish_by?date(task.finish_by,true):date(task.due_on)}
              {task.agreed_due_on&&<small className="block">Сдача {date(task.due_on)}</small>}
              {task.finish_by&&<small className="block">К примерке {task.agreed_due_on?date(task.finish_by,true):'· сдача '+date(task.due_on)}</small>}
              {task.priority==='urgent'&&<small className="mt-1 flex items-center gap-1 text-amber-900"><Flag size={14} aria-hidden/>Срочный</small>}</TableCell>
            {!technician&&<TableCell data-label="Исполнитель">{executor(task)||(task.outsourced?'Внешний этап':task.work_dispatch==='scan'?'По бирке':'Не назначен')}
              {task.contract&&<small className="block">№ {task.contract.reference} · до {date(task.contract.due_on)}</small>}
              {task.contract&&<ContractDeadline task={task}/>}
              {lead}
              {!task.outsourced&&<TechnicianDecision task={task} csrf={csrf} refresh={reload}/>}
            </TableCell>}<TableCell data-label={stateLabel} className="whitespace-normal">
              <span className={'flex items-start gap-1.5 font-medium '+(blocked?'text-amber-900':task.started_at?'text-primary':'text-emerald-800')}>
                <StateIcon aria-hidden size={16} className="mt-0.5 shrink-0"/>{taskState(task,preparation)}
              </span>
              {technician&&task.contract&&<><small className="block">{executor(task)} · № {task.contract.reference} · до {date(task.contract.due_on)}</small>
                <ContractDeadline task={task}/></>}
              {task.help&&<TaskHelp task={task} technician={technician} csrf={csrf} refresh={reload}/>}
              {technician&&!task.started_at&&task.planned_minutes>0&&<small className="block text-muted-foreground">
                По плану {task.planned_minutes} мин
              </small>}
              {task.outsourced?<a className="table-link block text-sm" href={'#/orders/'+task.order_id+'?tab=work'}>Открыть наряд</a>:<>
              {!technician&&task.elapsed_seconds!=null&&<ProductionTimer task={task}/>}
              <EstimateControl task={task} csrf={csrf} refresh={()=>{mutation.setError('');reload()}}
                onConflict={message=>{mutation.setError(message);reload()}}/>
              <StationControl task={task} csrf={csrf} refresh={reload}/>
              <ShiftControl task={task} csrf={csrf} refresh={reload}/>
              {task.task_paused_at&&(!task.help||task.pauses[0].reason!=='Техник обратился к владельцу')&&
                <p className="max-w-60 whitespace-normal break-words text-sm text-muted-foreground">{task.pauses[0].reason}</p>}
              {!expanded&&<ReserveControl task={task} pending={mutation.pending} error={mutation.error} run={run} reviewer={!technician} />}
              {technician&&!expanded&&<TaskWork technician scanned={!!lookup} task={task} error={mutation.error} pending={mutation.pending} run={run} />}
              {technician&&!task.help&&<TaskHelp task={task} technician csrf={csrf} refresh={reload}/>}
              </>}</TableCell>
            </TableRow>
            {expanded&&<TableRow><TableCell colSpan={columns.length}>
              <div className="space-y-3 whitespace-normal font-normal">
                <TaskWork technician scanned={!!lookup} task={task} error={mutation.error} pending={mutation.pending} run={run} />
                <div className="flex flex-wrap gap-3">
                  {supplies(task).map(s=><ReserveLine key={s.material_id} task={{...task,...s}}
                    pending={mutation.pending} error={mutation.error} run={run} />)}
                </div>
              </div>
            </TableCell></TableRow>}
            </Fragment>
          })}</TableBody>
        </Table>:technician?<NoTasks code={code} valid={valid} legacy={legacy} filtered={state!=='all'} scoped={!!orderId}/>:
          <Empty title="Нет подходящих открытых заданий" />}
      </>
      }}</Result>
    </section>
    {!technician&&!orderId&&<UnplannedOrders result={unplanned} csrf={csrf} onPlanned={reload} />}
    </>}
  </>
}

function UnplannedOrders({ result,csrf,onPlanned }) {
  const mutation=useMutation(csrf)
  if (result.data?.length===0&&!result.error&&!mutation.error) return null
  return <section className="panel mt-4" data-register="">
    <h2 className="px-5 pt-4 font-semibold">Заказы с незапланированными позициями</h2>
    {mutation.error&&<div className="px-5 pb-3"><Problem>{mutation.error}</Problem></div>}
    <Result state={result}>{rows=><LocalRegister rows={rows} label="Найти наряд без плана" placeholder="Номер или название наряда"
      searchText={order=>['№',order.number,order.title,date(order.due_on)]}
      groups={[{key:'priority',label:'Приоритет',options:[['all','Все'],['urgent','Срочный'],['normal','Обычный']]}]}
      matches={(order,{priority})=>priority==='all'||order.priority===priority}>
      {orders=><Table className="register-table" aria-label="Заказы с незапланированными позициями">
      <TableHeader><TableRow><TableHead>Заказ</TableHead><TableHead>Срок</TableHead><TableHead>Что мешает</TableHead>
        <TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
      <TableBody>{orders.map(order=><TableRow key={order.id}>
        <TableCell><a className="table-link" href={'#/orders/'+order.id+'?tab=work'}>№ {order.number} · {order.title}</a></TableCell>
        <TableCell>{date(order.due_on)}{order.priority==='urgent'&&<small className="block">Срочный</small>}</TableCell>
        <TableCell>
          {order.manual_work?'Уже начата ручная работа':
          Number(order.item_count)===0?'Нет позиций в заказе':
          <a className="table-link" href={'#/orders/'+order.id+'?tab=work'}>Нужен план для {order.unplanned_count} из {order.item_count}</a>}
        </TableCell>
        <TableCell className="text-right">
          {!order.manual_work&&Number(order.item_count)!==0&&Number(order.unplanned_count)>Number(order.manual_items)+Number(order.missing_templates)&&
            <Actions label={'Действия заказа № '+order.number} disabled={mutation.pending}
              items={[{text:'Взять из каталога',icon:BookOpen,onSelect:()=>mutation.send('production-plan',{order_id:order.id},()=>{
                result.refresh()
                onPlanned()
              })}]}/>}
        </TableCell>
      </TableRow>)}</TableBody>
    </Table>}</LocalRegister>}</Result>
  </section>
}

function ReserveControl({task,...props}) {
  if (task.finished_at) return null
  if (!task.extra_materials?.length) return <ReserveLine task={task} {...props} />
  return <div className="max-w-72 space-y-2 whitespace-normal text-sm">
    {supplies(task).map(s=><div key={s.material_id} className="border-t pt-2">
      {s.material} · резерв {qty(s.reserved_quantity)} из {qty(outstanding(s))} {s.unit}
      <ReserveLine task={{...task,...s}} {...props} />
    </div>)}
  </div>
}

function ReserveLine({ task,pending,error,run,reviewer }) {
  const [open,setOpen]=useState(false)
  const [extra,setExtra]=useState('')
  const request=task.reserve_request
  const review=request?.status==='pending'
  const waiting=request?.status==='approved'&&deficit(task)>0
  const editable=task.started_at&&!task.finished_at&&!task.order_paused&&Boolean(task.material)
  const quantityLabel='Количество, '+task.unit
  return <div className="space-y-2 text-sm">
    {request&&<p className="text-muted-foreground">{reserveStates[request.status]} · {qty(request.quantity)} {task.unit}
      {waiting&&reviewer?' · Ожидается материал':''}
      {request.decision_note?' · '+request.decision_note:''}</p>}
    {review&&<><p className="text-muted-foreground">{request.reason}</p>
      <ReserveDelta unit={task.unit} request={request}/></>}
    {editable&&(!review||reviewer)&&<Dialog open={open} onOpenChange={value=>{setOpen(value);setExtra('')}}>
      <DialogTrigger asChild><Button type="button" size="sm" variant="outline" className="h-auto min-h-8 max-w-full whitespace-normal [overflow-wrap:anywhere]" disabled={pending}>
        {review?'Рассмотреть запрос':waiting?'Запросить сверх '+qty(task.required_quantity)+' '+task.unit:'Запросить материал'}{task.extra_materials?.length?' · '+task.material_sku:''}
      </Button></DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{review?'Дополнительный резерв':'Запросить дополнительный материал'}</DialogTitle>
          <DialogDescription>{task.material}{review?' · '+qty(request.quantity)+' '+task.unit+' · '+request.reason:
            waiting?' · Уже ждём '+qty(deficit(task))+' '+task.unit+'. Укажите только дополнительное количество.':''}</DialogDescription>
        </DialogHeader>
        <form className="space-y-3" onSubmit={async event=>{
          event.preventDefault()
          const decision=event.nativeEvent.submitter?.value
          const values=fields(event.currentTarget)
          const result=await run(review?'production-reserve-review':'production-reserve-request',task,{
            ...values,material_revision:Number(task.material_revision),material_id:task.material_id,
            ...(review&&{request_id:request.id,decision}),
          })
          if (result) setOpen(false)
        }}>
          {review?<Field name="note" label="Комментарий к решению" maxLength={300} />:<>
            <Field name="quantity" label={quantityLabel} inputMode="decimal" required value={extra} onChange={event=>setExtra(event.target.value)} />
            <Field name="reason" label="Причина запроса" maxLength={300} required />
          </>}
          <ReserveDelta unit={task.unit} request={review?request:{
            norm_at_request:task.base_material_quantity??task.required_quantity,required_at_request:task.required_quantity,
            quantity:/^\d+(?:[.,]\d{1,3})?$/.test(extra.trim())?Math.round(Number(extra.replace(',','.'))*1000):0,
          }}/>
          <Problem>{error}</Problem>
          <DialogFooter>
            {review&&<Button type="submit" variant="outline" value="rejected" disabled={pending}>Отклонить</Button>}
            <Button type="submit" value="approved" disabled={pending}>{review?'Согласовать':'Отправить запрос'}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>}
  </div>
}

function TaskPause({task,pending,run}) {
  const [release,setRelease]=useState(false)
  const [open,setOpen]=useState(false)
  const [reason,setReason]=useState('')
  const [error,setError]=useState('')
  return <Dialog open={open} onOpenChange={v=>{setOpen(v);setRelease(false);setError('')}}>
    <DialogTrigger asChild><Button type="button" variant="outline" disabled={pending}><Pause />Пауза</Button></DialogTrigger>
    <DialogContent>
      <DialogHeader><DialogTitle>Приостановить задание</DialogTitle>
        <DialogDescription>№ {task.number} · {[task.item_name,task.item_teeth,task.name].filter(Boolean).join(' · ')}.
          Остальные задания продолжат работу. Резерв сохранится.</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={async event=>{
        event.preventDefault()
        event.stopPropagation()
        const result=await run('production-task-pause',task,{reason:reason.trim(),last_pause_id:task.pauses?.[0]?.id,
          release_equipment:!!task.equipment?.held&&release})
        if (result) {setOpen(false);setReason('')}
        else setError('Не удалось подтвердить паузу. Обновите задание и проверьте его состояние.')
      }}>
        <Field label="Причина паузы" value={reason} onChange={event=>setReason(event.target.value)} required maxLength={300}
          placeholder="Например, ждём согласования врача" />
        {task.equipment?.held&&<div className="space-y-2 rounded-lg border p-3">
          <Label className="min-h-10 leading-5"><Checkbox checked={release} onCheckedChange={v=>setRelease(v===true)}/>
            Освободить станок до возобновления</Label>
          <p className="text-sm text-muted-foreground [overflow-wrap:anywhere]">{task.equipment.name} · {release?
            'Если станок займут, продолжить можно будет после его освобождения.':
            'Станок остаётся занят. Время оборудования продолжит учитываться.'}</p>
        </div>}
        <Problem>{error}</Problem>
        <DialogFooter><Button type="button" variant="outline" onClick={()=>setOpen(false)}>Отмена</Button>
          <Button type="submit" disabled={!reason.trim()||pending}>Приостановить</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}

function FinishTime({automatic,started}) {
  const [manual,setManual]=useState(false)
  if (!automatic) return <Field label="Факт, мин." name="minutes" type="number" min={1} max={1440} required={!started}/>
  return <div className="flex flex-wrap items-end gap-x-3 gap-y-1 text-sm">
    {manual?<Field label="Фактическое время, мин" autoFocus required name="minutes" type="number"
      className="w-full min-w-0 sm:w-44" min={1} max={1440} inputMode="numeric"
      onKeyDown={event=>{if (event.key==='Enter') event.preventDefault()}}/>:
      <span className="self-center text-muted-foreground">Время по таймеру</span>}
    <Button type="button" className="px-0" variant="link" size="sm" onClick={()=>setManual(!manual)}>
      {manual?'Вернуть время по таймеру':'Указать время вручную'}
    </Button>
  </div>
}

function TaskWork({ task,pending,run,error,technician=false,scanned=false }) {
  const usage=useConsumption(task)
  const [contributors,setCrew]=useState([])
  const [manual,setManual]=useState(false)
  const timer=task.elapsed_seconds!=null&&<ProductionTimer task={task}/>
  if (task.order_paused) return timer
  if (task.cad_blocked) return <div className="flex flex-wrap items-center gap-2">
    {timer}{task.started_at&&!task.task_paused_at&&task.can_pause_task&&<TaskPause task={task} pending={pending} run={run} />}
  </div>
  if (task.task_paused_at) return <div className="mt-2 flex flex-wrap items-center gap-2">
    {timer}<Button type="button" variant={task.help?.answer?'default':'outline'} disabled={pending||(task.equipment?.retry&&task.equipment?.busy)}
      onClick={()=>run('production-task-resume',task,{last_pause_id:task.pauses[0].id})}><Play />Продолжить</Button>
  </div>
  const claim=technician&&!task.assignee&&task.work_dispatch==='scan'
  if (task.finished_at||task.fitting_blocked||!task.source_ready||task.prior_open||task.no_admission||
    (!task.started_at&&shortages(task).length>0)||(!task.assignee&&!claim)) return timer
  const quick=technician&&(task.can_pause_task||scanned||!!task.started_at)
  const offerManual=technician&&!claim&&!task.shift_pending&&!quick&&!task.equipment
  const canFinish=!claim&&!task.shift_pending&&((!quick&&!task.equipment)||task.started_at)&&(!offerManual||manual)
  return <>
  {task.started_at&&task.material_id&&!task.shift_pending&&<Manufacturing task={task} run={run} pending={pending} error={error}/>}
  {technician&&<RunHistory task={task}/>}
  <form className="mt-2 flex flex-wrap items-end gap-2" onSubmit={event=>{
    event.preventDefault()
    if (canFinish&&usage.ready) run('production-finish',task,{...fields(event.currentTarget),...usage.data,
      ...(contributors.length?{contributors}:{}),start_version:task.start_version,material_revision:Number(task.material_revision)})
  }}>
    {timer}
    {task.started_at&&task.can_pause_task&&<TaskPause task={task} pending={pending} run={run} />}
    {!task.started_at&&<Button type="button" variant={technician&&!manual?'default':'outline'} disabled={pending||task.expired_short||task.equipment?.busy}
      onClick={()=>startTask(task,run)}><Timer />{quick?'Взять':'Запустить таймер'}</Button>}
    {offerManual&&<Button type="button" variant="outline" aria-expanded={manual} onClick={()=>setManual(!manual)}>
      <Pencil />{manual?'Скрыть ввод':'Внести вручную'}</Button>}
    {canFinish&&<>
    <FinishTime automatic={quick&&!!task.started_at} started={!!task.started_at}/>
    {usage.input}
    <Button type="submit" disabled={pending||!usage.ready}>{quick?'Готово':'Завершить операцию'}</Button>
    {task.crew?.length>0&&<details className="basis-full text-sm"><summary className="cursor-pointer">Разделить работу</summary>
      <p className="my-2 text-muted-foreground">{task.shift_allocated?'Распределено по сменам '+task.shift_allocated/100+' %. ':''}Остаток получит основной исполнитель. Доли проверит владелец.</p>
      {contributors.map((person,i)=><div key={i} className="mb-2 flex flex-wrap items-end gap-2">
        <Choice label="Соисполнитель" value={person.technician_id} options={task.crew.map(p=>[p.id,p.name])}
          onValueChange={v=>setCrew(rows=>rows.map((r,j)=>i===j?{...r,technician_id:v}:r))}/>
        <Field label="Доля, %" inputMode="decimal" value={person.percent} required className="w-24"
          onChange={e=>setCrew(rows=>rows.map((r,j)=>i===j?{...r,percent:e.target.value}:r))}/>
        <DeleteButton size="sm" onClick={()=>setCrew(rows=>rows.filter((_,j)=>i!==j))}>Убрать</DeleteButton>
      </div>)}
      {contributors.length<Math.min(9,task.crew.length)&&<Button type="button" variant="outline" size="sm" onClick={()=>{
        const person=task.crew.find(p=>!contributors.some(r=>r.technician_id===p.id))
        setCrew([...contributors,{technician_id:person.id,percent:''}])
      }}>Добавить соисполнителя</Button>}
    </details>}
    </>}
  </form></>
}

export function Technicians({ csrf }) {
  const mutation=useMutation(csrf)
  const [invite,setInvite]=useState('')
  return <><Heading back="#/production" title="Техники" description="Загрузка и доступ к заданиям" />
    <Problem>{mutation.error}</Problem>
    {invite&&<section className="panel mb-4 p-4"><Field label="Одноразовая ссылка на 24 часа" readOnly value={invite}
      onFocus={event=>event.target.select()} /></section>}
    <TeamOverview>
      <Button className="register-create" disabled={mutation.pending} onClick={()=>mutation.send('invite-technician',{},response=>{
        setInvite(location.origin+'/#/activate/'+response.token)
      })}>Пригласить техника</Button>
    </TeamOverview>
  </>
}

export function OrderProduction({ order, csrf, refresh, onCorrectTime }) {
  const mutation=useMutation(csrf)
  const staff=useQuery('technicians')
  const [planningItem,setPlanningItem]=useState(null)
  const [materialTask,setMaterialTask]=useState(null)
  function send(action, data={}) {
    return mutation.send(action,{order_id:order.id,...data},result=>{
      if (!reportAction(action)||!familiar(order.tasks.find(t=>t.id===data.id),result)) refresh()
    })
  }
  function submit(action,event,data={}) {
    event.preventDefault()
    send(action,{...fields(event.currentTarget),...data})
  }
  const active=['accepted','production','quality'].includes(order.status)
  const canPlan=!order.production_paused_at&&(order.planned_production
    ? ['accepted','production'].includes(order.status)
    : order.status==='accepted'&&!order.operations.length&&!order.reserves.length&&!order.timer)
  const unplanned=canPlan?order.items.filter(item=>!item.canceled_at&&(!order.planned_production||item.production_state==='unplanned')):[]
  const selected=unplanned.find(item=>item.id===planningItem)
  if (!order.planned_production&&!unplanned.length) return null
  return <section className="space-y-4 p-5">
    <Problem>{mutation.error}</Problem>
    {unplanned.length>0&&<section className="rounded-lg border p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="font-semibold">Позиции без плана</h2>
        {unplanned.some(item=>item.template_steps>0)&&<Button variant="outline" disabled={mutation.pending}
          onClick={()=>send('production-plan')}>Взять планы из каталога</Button>}
      </div>
      <ul className="divide-y">{unplanned.map(item=><li key={item.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
        <span>{item.name}{item.teeth?' · '+item.teeth:''} · {item.quantity} {item.unit}{item.template_steps>0?' · доступен шаблон':''}</span>
        <Button size="sm" variant="outline" onClick={()=>setPlanningItem(selected?.id===item.id?null:item.id)}>
          {selected?.id===item.id?'Закрыть форму':'Задать операции'}
        </Button>
      </li>)}</ul>
      {selected&&<ProductionTemplate key={selected.id} item={selected} orderId={order.id} csrf={csrf}
        onSaved={()=>{setPlanningItem(null);refresh()}} />}
    </section>}
    {order.planned_production&&active&&order.source==='digital'&&order.has_cad_files&&order.tasks.some(task=>!task.scan_ready)&&
      <p className="text-sm text-muted-foreground">{order.scan_state==='replace'?
        'В разделе «Файлы» нужен исправленный скан.':'Согласуйте текущие версии на вкладке «Файлы».'}</p>}
    {order.planned_production&&active&&order.source==='digital'&&!order.has_cad_files&&order.tasks.some(task=>!task.scan_ready)&&<form className="max-w-xl space-y-3" onSubmit={event=>submit('production-source',event)}>
      <Field label="Ссылка или номер проверенного исходного файла" name="reference" required maxLength={240} />
      <Button type="submit" variant="outline" disabled={mutation.pending}>Подтвердить получение файла</Button>
    </form>}
    {order.planned_production&&active&&order.tasks.some(task=>task.input_kind&&task.samples_ready===false)&&
      <p className="text-sm text-muted-foreground">Примите и проверьте нужные образцы в карточке наряда.</p>}
    {order.planned_production&&active&&order.source==='physical'&&order.tasks.some(task=>!task.input_kind&&!task.source_ready)&&
      <p className="text-sm text-muted-foreground">Производство откроется после завершения забора и передачи слепка в лабораторию.</p>}
    {order.tasks?.map(task=>{
      return <article key={task.id} className="space-y-3 rounded-lg border p-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <strong>{[task.name,task.item_name,task.item_teeth].filter(Boolean).join(' · ')}</strong>
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-sm">{taskState(task)}</span>
            {active&&!task.outsourced&&!order.production_paused_at&&!task.started_at&&!task.finished_at&&<>
              {[task,...(task.extra_materials||[])].map(s=><Button key={s.material_id||'none'} size="sm" type="button" variant="outline"
                onClick={()=>setMaterialTask(asMaterialLine(task,s))}>
                {task.extra_materials?.length?'Изменить · '+s.material_sku:task.material?'Изменить материал':'Назначить материал'}
              </Button>)}
              {task.material_id&&<Button size="sm" type="button" variant="outline"
                onClick={()=>setMaterialTask({...task,material_options:undefined,primary_id:task.material_id,adding:true,material_id:'',required_quantity:0})}>
                <Plus />Ещё материал
              </Button>}
            </>}
            {task.finished_at&&!task.outsourced&&<Button size="sm" type="button" variant="outline"
              onClick={()=>onCorrectTime({task_id:task.id,minutes:task.actual_minutes,
                name:[task.name,task.item_name,task.item_teeth].filter(Boolean).join(' · ')})}>
              Исправить время</Button>}
            {task.finished_at&&order.usage_history&&supplies(task).map(s=>
              <UsageCorrection key={s.material_id} task={{...task,...s}} order={order} csrf={csrf} refresh={refresh} />)}
          </div>
        </div>
        <TaskHelp task={task} csrf={csrf} refresh={refresh} history/>
        {task.outsourced?<p className="text-sm text-muted-foreground">Внешнее производство · включено в цену изделия</p>:
        <p className="text-sm text-muted-foreground">
          Норма {task.planned_minutes} мин. · {task.assignee||'Исполнитель не назначен'}
          {(!active||task.finished_at||!task.extra_materials?.length)&&supplies(task).map(s=>
            <span key={s.material_id}> · {s.material} ({s.material_sku}) · {task.finished_at?'списано '+qty(s.actual_quantity):'резерв '+qty(s.reserved_quantity)+' из '+qty(outstanding(s))} {s.unit}
              {task.finished_at&&s.usage_origin!=='runs'&&
                <span> · {order.usage_history?.some(event=>event.task_id===task.id&&event.material_id===s.material_id)
                  ?'Исправлено, при завершении · '+usageLabel(s.usage_origin):usageLabel(s.usage_origin)}</span>}
              {task.finished_at&&s.base_material_quantity>0&&s.actual_quantity!=null&&Number(s.actual_quantity)!==Number(s.base_material_quantity)&&
                <> (норма {qty(s.base_material_quantity)} {s.unit}, отклонение {Number(s.actual_quantity)>Number(s.base_material_quantity)?'+':''}{qty(s.actual_quantity-s.base_material_quantity)} {s.unit})</>}
            </span>)}
          {!task.billing_included&&(' · '+operationUnitOptions.find(([unit])=>unit===task.billing_unit)?.[1]+' '+rub(task.billing_rate))}
          {task.finished_at&&' · Факт '+task.actual_minutes+' мин.'}
          {task.timer_seconds!=null&&' · По таймеру '+Math.floor(task.timer_seconds/60)+' мин. '+task.timer_seconds%60+' сек.'}
        </p>}
        {task.pauses?.length>0&&<details className="text-sm" open={!!task.task_paused_at}>
          <HistorySummary count={task.pauses.length}>Паузы задания</HistorySummary>
          <ul className="divide-y">{task.pauses.map(p=><li className="break-words py-2" key={p.id}>
            <p>{p.reason}</p>
            <p className="text-muted-foreground">{date(p.paused_at,true)} · {p.author}</p>
            {p.ended_at&&<p className="text-muted-foreground">{p.outcome==='canceled'?'Отмена':'Возобновлено'} · {date(p.ended_at,true)} · {p.ended_by}</p>}
          </li>)}</ul>
        </details>}
        <TaskDigitalSource task={task} />
        {task.rework_of&&<p className="break-words text-sm text-amber-800">Доработка · {task.rework_reason}</p>}
        <ContractWork task={task} active={active} csrf={csrf} refresh={refresh}/>
        {!task.outsourced&&<>
        <UsedLots lots={task.used_lots} />
        <RunHistory task={task}/>
        <EstimateControl task={task} csrf={csrf} refresh={refresh}/>
        <StationControl task={task} csrf={csrf} refresh={refresh}/>
        <ShiftControl task={task} csrf={csrf} refresh={refresh}/>
        {task.finished_at&&order.usage_history&&<UsageHistory task={task} history={order.usage_history} />}
        {active&&<ReserveControl task={task} pending={mutation.pending} error={mutation.error} reviewer
          run={(action,selected,data)=>send(action,{...data,id:selected.id,shift_id:selected.shift_id})} />}
        {active&&guided(task)&&<TechnicianDecision task={task} csrf={csrf} refresh={refresh}/>}
        {active&&!task.finished_at&&!task.started_at&&!(task.can_pause_task&&task.journal_order&&task.work_code_id)&&<form className="flex flex-wrap items-end gap-2" onSubmit={event=>submit('production-assign',event,{id:task.id})}>
          <Result state={staff}>{people=>people.length?<Choice label="Техник с доступом" name="technician_id" required
            defaultValue={task.technician_id??undefined} options={people.map(person=>[person.id,person.name])} />:
            <Field label="Исполнитель" name="assignee" defaultValue={task.assignee} required maxLength={100} />}</Result>
          <Button type="submit" variant="outline" disabled={mutation.pending}>Назначить</Button>
        </form>}
        {active&&<TaskWork task={task} error={mutation.error} pending={mutation.pending} run={(action,selected,data)=>send(action,
          {...data,id:selected.id,shift_id:selected.shift_id,equipment_version:selected.equipment?.version})} />}
        </>}
      </article>
    })}
    {order.reserve_request_history?.length>0&&<details className="rounded-lg border p-4">
      <HistorySummary>История запросов материала</HistorySummary>
      <ul className="mt-2 divide-y text-sm">{order.reserve_request_history.map(request=><li key={request.id} className="space-y-1 py-2">
        <p>{request.item_name} · {request.operation} · {request.material} · {qty(request.quantity)} {request.unit} · {reserveStates[request.status]}</p>
        <p className="text-muted-foreground">{request.requester} · {date(request.requested_at,true)} · {request.reason}</p>
        <ReserveDelta unit={request.unit} request={request}/>
        {request.decided_at&&<p className="text-muted-foreground">
          {request.reviewed_under?'Старший техник · ':''}
          {request.automatic?'Автоматически':request.reviewer} · {date(request.decided_at,true)}
          {request.decision_note?' · '+request.decision_note:''}
        </p>}
      </li>)}</ul>
    </details>}
    {order.planned_production&&(active||order.handover_mode&&order.status==='ready')&&order.items.some(item=>item.production_state==='finished'||item.quality_checked_at||item.quality_history?.length)&&<section className="rounded-lg border p-4">
      <h2 className="mb-2 font-semibold">Контроль качества</h2>
      <ul className="divide-y">
        {order.items.map((item,index)=><li className="flex flex-wrap items-center justify-between gap-2 py-2" key={item.id}>
          <div className="min-w-0 max-w-full break-words">Позиция {index+1} · {item.name}{item.teeth?' · '+item.teeth:''} · {item.quantity} {item.unit}
            <ReviewDetails item={item} order={order} csrf={csrf} refresh={refresh} /></div>
          {item.cad_blocked?<span className="text-sm text-muted-foreground">Ждём согласования CAD</span>:
            item.fitting_id?<span className="text-sm text-muted-foreground">Ожидает завершения примерки</span>:
            item.production_state==='finished'?<span className="text-sm text-muted-foreground">Ожидает контроля</span>:
            <span className="text-sm text-muted-foreground">{item.quality_checked_at?'Проверена':item.production_state==='unplanned'?'Нужен план':'Операции не завершены'}</span>}
        </li>)}
      </ul>
    </section>}
    <Dialog open={Boolean(materialTask)} onOpenChange={open=>{if (!open) setMaterialTask(null)}}>
      {materialTask&&<ProductionMaterialForm key={materialTask.id} orderId={order.id} task={materialTask} csrf={csrf}
        onSaved={()=>{setMaterialTask(null);refresh()}} />}
    </Dialog>
  </section>
}
