import { LocalRegister, RegisterTools } from './register-tools'
import { Fragment, useEffect, useState } from 'react'

import { Coordination } from './order-leads'

import { TechnicianDecision } from './dispatch'
import { QualityModelUpload } from './quality-models'

import { ContractWork, ContractDeadline } from './contract-work'

import { CheckEditor, ReviewDetails } from './quality-review'
import { BookOpen, ListChecks, Users, CircleCheck, Clock3, Flag, Plus, Timer } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Checkbox } from '@/components/ui/checkbox'
import { Label } from '@/components/ui/label'

import { useMutation, useRegisterQuery, useQuery } from './api'

import { ProjectQueue } from './dental-projects'
import { TeamLoad, TeamOverview, workloadNames } from './team-load'

import { Actions, DeleteButton, Choice, Empty, Field, Heading, Problem, Result, date, fields } from './ui'

import { qty } from './task-status'

const reportAction=action=>action==='production-run'||action==='production-output'
const familiar=(task,result)=>result?.duplicate&&[...(task?.outputs||[]),...(task?.runs||[])].some(r=>r.id===result.id)

export function ProductionTemplate({ item, csrf, orderId, onSaved }) {
  const [revision,setRevision]=useState(item.production_revision)
  const [checks,setChecks]=useState(()=>(item.quality_checks??[]).map(label=>({key:crypto.randomUUID(),label})))
  const staff=useQuery('technicians')
  const pay=useQuery('piecework-settings')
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
    <p className="text-sm text-muted-foreground">Техники выполняют этапы по порядку. Для каждого этапа можно выбрать исполнителя и операцию для ФОТ.</p>
    <form className="space-y-4" onSubmit={event=>{
      event.preventDefault()
      const quality_checks=checks.map(row=>row.label.trim())
      const route=steps.map(step=>!step.outsourced&&!step.minutes?{...step,minutes:1}:step)
      if (orderId) mutation.send('production-plan-position',{order_id:orderId,item_id:String(item.id),steps:route,quality_checks},onSaved)
      else mutation.send('production-template',{id:item.id,steps:route,quality_checks,production_revision:revision},saved=>{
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
          <Result state={staff}>{people=><Choice label={orderId?'Техник':'Техник по умолчанию'} name={'technician-'+index}
            value={step.technician_id||'none'} onValueChange={value=>change(index,{technician_id:value==='none'?'':value,assignee:''})}
            options={[['none','Назначать в наряде'],...people.map(person=>[person.id,person.name])]} />}</Result>
          </>}
        </div>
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
    </form>
  </section>
}

export function ProductionQueue({ overviewOnly=false, technician=false, coordination=false, piecework=false, csrf, orderId,project,from }) {
  if (overviewOnly) return <><Heading title="Производство"/><TeamOverview/></>
  if (technician&&project) return <ProjectQueue key={project} focus={project} csrf={csrf}/>
  const back=orderId&&(/^#\/orders(?:\?|$)/.test(from||'')?from:'#/production')
  return <TaskQueue piecework={piecework} technician={technician} coordination={coordination} csrf={csrf} orderId={orderId} back={back}/>
}

function taskRank(task) {
  return task.prior_open?2:task.started_at?0:1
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
  const [state,setState]=useState('all')
  const params={...(term?{q:term}:{}),...(worker?{worker}:{}),...(orderId?{order:orderId}:{})}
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
  function run(action,task) {
    setNotice(null)
    return mutation.send(action,{id:task.id,order_id:task.order_id},saved=>{
      if (saved.work) setNotice({name:task.name,number:task.number})
      reload()
    },reload)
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
      ...(!technician?[['free','Без исполнителя'],['external','Внешнее производство']]:[]),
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
  return <><Heading back={back} title={technician?'Мои задания':'Производство'} description={technician?null:'Задания по исполнителям и срокам'}>
    {showLoad&&<div role="group" aria-label="Вид производства" className="inline-flex max-w-full items-stretch rounded-lg bg-secondary p-1">
      {[['tasks','Задания',ListChecks],['load','Загрузка техников',Users]].map(([key,title,Icon])=>
        <button key={key} type="button" aria-pressed={view===key} onClick={()=>setView(key)}
          className="inline-flex min-h-9 items-center justify-center gap-2 rounded-md px-3 text-sm font-medium text-muted-foreground transition-colors hover:text-foreground aria-pressed:bg-white aria-pressed:text-primary aria-pressed:shadow-sm max-lg:min-h-11 max-sm:px-2">
          <Icon className="size-4 shrink-0 max-sm:hidden" aria-hidden="true"/>{title}
        </button>)}
    </div>}
    {technician&&piecework&&<Button variant="outline" asChild><a href="#/piecework">Выработка</a></Button>}
    {orderId&&back!=='#/production'&&<Button variant="outline" asChild><a href="#/production">Все наряды</a></Button>}
  </Heading>
    {workload?<TeamLoad data={load} selected={worker||state} select={focusWorker}/>:<>
    {technician&&coordination&&!orderId&&<ProjectQueue csrf={csrf}/>}
    {coordination&&<Coordination key={orderId||'all'} orderId={orderId} version={refreshVersion} csrf={csrf}/>}
    <Problem>{mutation.error}</Problem>
    {notice&&<p className="panel mb-4 p-4 text-sm" role="status">№ {notice.number} · {notice.name} · Работа завершена.{' '}
      <a className="table-link" href="#/piecework">Моя выработка</a></p>}
    <section className="panel" aria-label="Задания">
      <RegisterTools label="Поиск заданий" query={query} onSearch={search}
        placeholder="Наряд, операция, конструкция, материал или исполнитель" groups={groups}
        values={{state,assignee}} changeDraft={changeDraft}
        onApply={next=>{setAssignee(next.assignee||'all');setState(next.state)}}
        columns={<span data-production-columns="" className="empty:hidden"/>}/>
      <Result state={result}>{tasks=>{
      if (result.dataKey!==JSON.stringify(params)||query.trim()!==term) return null
      const visible=tasks.filter(task=>(assignee==='all'||worker||'name:'+executor(task)===assignee)&&
        ((state==='free'&&!task.outsourced&&!task.assignee)||
        state==='all'||(state==='external'&&task.outsourced)||state===(task.prior_open||!task.assignee?'waiting':task.started_at?'active':'ready')))
      if (technician) visible.sort((a,b)=>taskRank(a)-taskRank(b))
      const stateLabel=technician?'Что делать':'Состояние'
      const columns=['Наряд','Операция','Конструкция','Зубы','Оттенок','Кол-во','Материал','Срок',...(!technician?['Исполнитель']:[]),stateLabel]
      return <>
        {visible.length?<Table className={technician?'tech-queue':'tech-queue owner-queue'} aria-label="Производственные задания">
          <TableHeader><TableRow>{columns.map(label=><TableHead key={label}>{label}</TableHead>)}</TableRow></TableHeader>
          <TableBody>{visible.map(task=>{
            const blocked=task.prior_open||!task.assignee
            const StateIcon=blocked?Clock3:task.started_at?Timer:CircleCheck
            const lead=task.lead_name&&<small className="block max-w-56 whitespace-normal break-words text-muted-foreground">Главный техник · {task.lead_name}</small>
            const whole=task.work_basis==='order'
            const material=task.item_material||task.material
            return <Fragment key={task.id}><TableRow>
            <TableCell data-label="Наряд">{technician?<><span>№ {task.number}</span>
              <small className="block text-muted-foreground">{task.item_tag||task.case_code}</small>
              </>:
              <a data-row-link="" className="table-link" href={'#/orders/'+task.order_id+'?tab=work'}>№ {task.number}</a>}</TableCell>
            <TableCell data-label="Операция"><span className="font-semibold">{task.name}</span>
              {technician&&!task.started_at&&<small className="block text-primary">
                {task.technician_id?'Назначено мне':'Свободно · по бирке'}
              </small>}
              {task.rework_of&&<p className="max-w-60 whitespace-normal break-words text-sm text-amber-800">Доработка · {task.rework_reason}</p>}
              {task.work_content&&task.work_content!==task.name&&<small className="block">{task.work_content}</small>}
              {technician&&lead}</TableCell>
            <TableCell data-label="Конструкция">{whole?'На весь наряд':task.item_name||'—'}
              {task.implant_system&&<small className="block">Система импланта · {task.implant_system}</small>}
              {!whole&&task.no_input_reason&&<small className="block">Без исходника · {task.no_input_reason}</small>}
              {task.technical_note&&<small className="block whitespace-pre-wrap">{task.technical_note}</small>}
              {task.order_comment&&<small className="block whitespace-pre-wrap">{task.order_comment}</small>}
            </TableCell>
            <TableCell data-label="Зубы" data-empty={whole||!task.item_teeth}>{whole?'—':task.item_teeth||'—'}</TableCell>
            <TableCell data-label="Оттенок" data-empty={whole||!task.item_shade}>{whole?'—':task.item_shade||'—'}</TableCell>
            <TableCell data-label="Кол-во" data-empty={whole||!task.item_quantity}>
              {whole||!task.item_quantity?'—':<>{task.item_quantity} {task.item_unit}</>}
            </TableCell>
            <TableCell data-label="Материал" data-empty={!material}>{material||'—'}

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
                <StateIcon aria-hidden size={16} className="mt-0.5 shrink-0"/>{workStatus(task)}
              </span>
              {technician&&task.contract&&<><small className="block">{executor(task)} · № {task.contract.reference} · до {date(task.contract.due_on)}</small>
                <ContractDeadline task={task}/></>}
              {task.outsourced?<a className="table-link block text-sm" href={'#/orders/'+task.order_id+'?tab=work'}>Открыть наряд</a>:
                technician&&<><WorkDecision task={task} pending={mutation.pending} run={run}/>
                  {task.started_at&&<QualityModelUpload order={task.order_id} item={{id:task.item_id,name:task.item_name,teeth:task.item_teeth}}
                    csrf={csrf} refresh={reload}/>}</>}
              </TableCell>
            </TableRow>
            </Fragment>
          })}</TableBody>
        </Table>:technician?<Empty title="Нет подходящих заданий"/>:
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
  if (!result.data?.length) return result.error?<div className="mt-4"><Problem>Не удалось загрузить наряды без плана: {result.error}</Problem></div>:null
  return <section className="panel mt-4" data-register="">
    <h2 className="px-5 py-4 text-[17px] font-bold">Наряды без плана работ</h2>
    {mutation.error&&<div className="px-5 pb-3"><Problem>{mutation.error}</Problem></div>}
    <Result state={result}>{rows=><LocalRegister rows={rows} label="Найти наряд без плана" placeholder="Номер или название наряда"
      searchText={order=>['№',order.number,order.title,date(order.due_on)]}
      groups={[{key:'priority',label:'Приоритет',options:[['all','Все'],['urgent','Срочный'],['normal','Обычный']]}]}
      matches={(order,{priority})=>priority==='all'||order.priority===priority}>
      {orders=><Table className="register-table" aria-label="Наряды без плана работ">
      <TableHeader><TableRow><TableHead>Наряд</TableHead><TableHead>Срок</TableHead><TableHead>Что мешает</TableHead>
        <TableHead className="text-right">Действия</TableHead></TableRow></TableHeader>
      <TableBody>{orders.map(order=><TableRow key={order.id}>
        <TableCell><a className="table-link" href={'#/orders/'+order.id+'?tab=work'}>№ {order.number} · {order.title}</a></TableCell>
        <TableCell>{date(order.due_on)}{order.priority==='urgent'&&<small className="block">Срочный</small>}</TableCell>
        <TableCell>
          {order.manual_work?'Уже начата ручная работа':
          Number(order.item_count)===0?'Нет позиций в наряде':
          <a className="table-link" href={'#/orders/'+order.id+'?tab=work'}>Нужен план для {order.unplanned_count} из {order.item_count}</a>}
        </TableCell>
        <TableCell className="text-right">
          {!order.manual_work&&Number(order.item_count)!==0&&Number(order.unplanned_count)>Number(order.manual_items)+Number(order.missing_templates)&&
            <Actions label={'Действия наряда № '+order.number} disabled={mutation.pending}
              items={[{text:'Взять из каталога',icon:BookOpen,onSelect:()=>mutation.send('production-plan',{order_id:order.id},()=>{
                result.refresh()
                onPlanned()
              })}]}/>}
        </TableCell>
      </TableRow>)}</TableBody>
    </Table>}</LocalRegister>}</Result>
  </section>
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

export function OrderProduction({ order, csrf, refresh }) {
  const mutation=useMutation(csrf)
  const staff=useQuery('technicians')
  const [planningItem,setPlanningItem]=useState(null)
  function send(action, data={}) {
    return mutation.send(action,{order_id:order.id,...data},result=>{
      if (!reportAction(action)||!familiar(order.tasks.find(t=>t.id===data.id),result)) refresh()
    })
  }
  const active=['accepted','production','quality'].includes(order.status)
  const canPlan=!order.production_paused_at&&(order.planned_production
    ? ['accepted','production'].includes(order.status)
    : order.status==='accepted'&&!order.operations.length&&!order.reserves.length&&!order.timer)
  const unplanned=canPlan?order.items.filter(item=>!item.canceled_at&&(!order.planned_production||item.production_state==='unplanned')):[]
  const selected=unplanned.find(item=>item.id===planningItem)
  const hasCatalogPlan=unplanned.some(item=>item.template_steps>0)
  if (!order.planned_production&&!unplanned.length) return null
  return <section className="space-y-4 p-5">
    <Problem>{mutation.error}</Problem>
    {unplanned.length>0&&<section className="rounded-lg border p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="font-semibold">Позиции без плана</h2>
        {hasCatalogPlan&&<Button disabled={mutation.pending}
          onClick={()=>send('production-plan')}>Взять планы из каталога</Button>}
      </div>
      <ul className="divide-y">{unplanned.map(item=><li key={item.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
        <span>{item.name}{item.teeth?' · '+item.teeth:''} · {item.quantity} {item.unit}{item.template_steps>0?' · доступен шаблон':''}</span>
        <Button size="sm" variant={hasCatalogPlan||selected?.id===item.id?'outline':'default'} onClick={()=>setPlanningItem(selected?.id===item.id?null:item.id)}>
          {selected?.id===item.id?'Закрыть форму':'Задать операции'}
        </Button>
      </li>)}</ul>
      {selected&&<ProductionTemplate key={selected.id} item={selected} orderId={order.id} csrf={csrf}
        onSaved={()=>{setPlanningItem(null);refresh()}} />}
    </section>}
    {active&&order.items.some(item=>!item.canceled_at&&!item.quality_checked_at)&&<section className="space-y-2 rounded-lg border p-4">
      <h2 className="font-semibold">Готовые модели</h2>
      {order.items.filter(item=>!item.canceled_at&&!item.quality_checked_at).map(item=><div key={item.id} className="flex flex-wrap items-center justify-between gap-2">
        <span>{[item.name,item.teeth].filter(Boolean).join(' · ')}</span>
        <QualityModelUpload order={order.id} item={item} csrf={csrf} refresh={refresh}/>
      </div>)}
    </section>}
    {order.tasks?.map(task=>{
      const waiting=active&&task.technician_id&&!task.item_canceled_at&&!task.outsourced&&!task.started_at&&!task.finished_at
      const canAssign=active&&!task.outsourced&&!task.finished_at&&!task.started_at&&!task.item_canceled_at
      const guided=order.handover_mode&&task.work_code_id&&task.can_pause_task
      return <article key={task.id} className="space-y-2 rounded-lg border p-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 className="font-semibold">{[task.name,task.item_name,task.item_teeth].filter(Boolean).join(' · ')}</h3>
          <span className="text-sm text-muted-foreground">{waiting&&!task.prior_open?'Ожидает принятия':workStatus(task)}</span>
        </div>
        {task.assignee&&<p className="text-sm text-muted-foreground">{task.assignee}</p>}
        {waiting&&<p className="text-sm text-muted-foreground" role="status">{task.prior_open?
          'Задание назначено. Техник сможет принять его после предыдущего этапа.':
          'Передано в работу. Техник может принять задание в разделе «Мои задания».'}</p>}
        {active&&task.outsourced&&<ContractWork task={task} active={active} csrf={csrf} refresh={refresh}/>}
        {canAssign&&(guided?<TechnicianDecision task={task} csrf={csrf} refresh={refresh}/>:
          <Result state={staff}>{people=>people.length?
            <TaskAssignment key={task.assignment_revision} task={task} people={people} csrf={csrf} refresh={refresh}/>:
            <p className="text-sm text-muted-foreground">Добавьте техника в разделе «Сотрудники».</p>}</Result>)}
      </article>
    })}
    {order.status==='quality'&&<section className="space-y-3 rounded-lg border p-4">
      <h2 className="font-semibold">Контроль качества</h2>
      {order.items.filter(item=>item.production_state==='finished'||item.quality_checked_at).map(item=><div key={item.id}>
        <strong>{item.name}{item.teeth?' · '+item.teeth:''}</strong>
        <ReviewDetails item={item} order={order} csrf={csrf} refresh={refresh}/>
      </div>)}
      {!order.items.some(item=>item.quality_checks?.length)&&<Button type="button" disabled={mutation.pending}
        onClick={()=>send('production-quality',{checked:true})}>Подтвердить готовность</Button>}
    </section>}
  </section>
}

function TaskAssignment({task,people,csrf,refresh}) {
  const replacing=Boolean(task.technician_id)
  const [editing,setEditing]=useState(false)
  const [selected,select]=useState(replacing?task.technician_id:people.length===1?people[0].id:'')
  const [saved,setSaved]=useState(false)
  const mutation=useMutation(csrf)
  const changed=Boolean(selected&&selected!==task.technician_id)
  if (saved) return <p className="text-sm text-muted-foreground" role="status">Назначение сохранено.</p>
  if (replacing&&!editing) return <Button type="button" variant="outline" onClick={()=>setEditing(true)}>Сменить техника</Button>
  return <form className="space-y-2" onSubmit={event=>{
    event.preventDefault()
    if (!changed||mutation.pending) return
    mutation.send('production-assign',{id:task.id,order_id:task.order_id,technician_id:selected,
      expected_assignment_revision:Number(task.assignment_revision)},()=>{setSaved(true);refresh()})
  }}>
    <div className="flex flex-wrap items-end gap-2">
      <Choice label="Техник" value={selected} onValueChange={select} disabled={mutation.pending}
        options={people.map(person=>[person.id,person.name])} placeholder="Выберите техника"/>
      <Button type="submit" disabled={!changed||mutation.pending}>
        {mutation.pending?'Сохраняем назначение…':replacing?'Передать другому технику':'Передать в работу'}
      </Button>
      {replacing&&<Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>{
        select(task.technician_id);mutation.setError('');setEditing(false)
      }}>Отмена</Button>}
    </div>
    <Problem>{mutation.error}</Problem>
  </form>
}

function workStatus(task) {
  if (task.finished_at) return 'Завершено'
  if (task.prior_open) return 'Ожидает предыдущий этап'
  return task.started_at?'В работе':task.assignee?'Назначено':'Нужен техник'
}

function WorkDecision({task,pending,run}) {
  if (!task.technician_id||task.finished_at||task.item_canceled_at||task.prior_open||task.fitting_blocked) return null
  return <Button className="mt-2" size="sm" type="button" disabled={pending}
    onClick={()=>run(task.started_at?'production-complete-work':'production-take-work',task)}>
    {task.started_at?'Завершить работу':'Принять в работу'}
  </Button>
}
