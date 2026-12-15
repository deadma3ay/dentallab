import { ChevronDown } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { qty, taskBlocker } from './task-status'
import { date } from './ui'
import { workerMatch } from './worker-search'

const states={started:'В работе',paused:'Приостановлено',assigned:'Назначено',free:'Без исполнителя',scan:'По бирке',done:'Выполнено'}

// Neither an accepted order nor a named assignee implies a running timer.
// Only consider operations of this item. A sibling can already be in QC.
export function itemExecution(order,item,fallback) {
  const steps=order.team?.filter(t=>t.item_id!=null&&String(t.item_id)===String(item.id)&&t.state!=='done')??[]
  if (order.paused||order.production_paused_at) return ['Наряд приостановлен',order.pause_reason].filter(Boolean).join(' · ')
  const active=steps.filter(t=>['started','paused'].includes(t.state))
  const current=active.length?active:steps.filter(t=>!(order.team_progress?.[t.task_id]?.prior_open??t.prior_open))
  if (!current.length) return steps.length?'Ожидает предыдущую операцию':fallback
  return current.map(t=>{
    return [states[t.state],t.assignee,stepLabel(order,t),t.pause_reason].filter(Boolean).join(' · ')
  }).join('\n')
}

export function executionSummary(row) {
  if (!['accepted','production','modeling'].includes(row.status)) return ''
  const pending=row.team?.filter(t=>t.state!=='done'&&!t.prior_open)??[]
  if (pending.some(t=>t.state==='started')) return 'В работе'
  if (pending.some(t=>t.state==='paused')) return 'Приостановлено'
  if (pending.some(t=>t.state==='free')) return 'Нужен исполнитель'
  if (pending.some(t=>t.state==='assigned')) return 'Назначено'
  if (pending.length) return 'По бирке'
  return row.team?.some(t=>t.prior_open)?'Ждём предыдущую операцию':''
}

export function supplyTiming(gap) {
  if (!gap.expected_on) return gap.scheduled?'Для остатка дата не подтверждена':'Дата поставки не подтверждена'
  return 'Ждём '+date(gap.expected_on)+(gap.expected_on>gap.need_by?' · позже срока '+date(gap.need_by):'')
}

function gapText(gap) {
  const material=gap.name?gap.name+' · не хватает '+qty(gap.missing)+' '+gap.unit:'Ожидает материал'
  return material+' · '+supplyTiming(gap)
}

function stepLabel(order,t,item,includeGaps=true) {
  const progress=order.team_progress?.[t.task_id]
  const teeth=Array.isArray(item?.teeth)?item.teeth.join(', '):item?.teeth
  const gaps=t.supply_gaps??[]
  const step=[t.step,item?.name,teeth,...(includeGaps?gaps.map(gapText):[])].filter(Boolean).join(' · ')
  if (!progress||t.prior_open) return step
  const reason=taskBlocker({...progress,assignee:t.assignee,started_at:['started','paused'].includes(t.state),
    task_paused_at:t.state==='paused'})
  if (reason==='Нужен исполнитель'||reason==='Задание на паузе'||(gaps.length&&(!reason||reason==='Не хватает материала'))) return step
  return [step,reason||(['assigned','scan'].includes(t.state)?'Можно начать':'')].filter(Boolean).join(' · ')
}

// Show the tooth beside the step only when several positions could be
// confused. The full card already names the position and lists its teeth.
const multipleItems=tasks=>new Set(tasks.map(t=>t.item_id).filter(Boolean)).size>1
const rowStep=(order,t,multiple)=>stepLabel(order,t,multiple?{teeth:t.item_teeth}:null)
const priority=t=>t.prior_open?4:t.state==='started'?0:t.state==='paused'?1:t.state==='done'?3:2

// A compact row leaves one line below the work title. Keep all steps
// available on the link and in the card, with matching staff first.
export function CompactTeam({order,search,href,onClick}) {
  const match=workerMatch(search)
  const paused=order.production_paused_at||order.paused
  const tasks=(order.team||[]).map(t=>paused&&t.state==='started'?{...t,state:'paused'}:t)
  const sorted=tasks.sort((a,b)=>Number(match(b.assignee))-Number(match(a.assignee))||priority(a)-priority(b))
  const current=sorted.filter(t=>(!t.prior_open&&t.state!=='done')||match(t.assignee))
  const people=[...new Set((current.length?current:sorted).map(t=>t.assignee||states[t.state]))]
  const progress=order.active&&order.item_count>1?'Готово '+order.checked_count+'/'+order.item_count:''
  const name=people[0]||order.lead_name
  if (!name&&!progress) return null
  const first=sorted[0]
  const role=first?.prior_open?'Дальше · ':first?.state==='done'&&first.assignee?'Выполнено · ':''
  const summary=[name&&role+name,people.length>1?'Ещё '+(people.length-1):'',progress].filter(Boolean).join(' · ')
  const multiple=multipleItems(tasks)
  const details=[...new Set(sorted.map(t=>[t.assignee,states[t.state],rowStep(order,t,multiple)].filter(Boolean).join(' · ')))]
  if (order.lead_name) details.unshift('Главный техник · '+order.lead_name)
  if (progress) details.push(progress)
  return <a className="block truncate text-xs text-muted-foreground hover:text-primary hover:underline"
    href={href} onClick={onClick} title={details.join('\n')}>{summary}</a>
}

export function RegisterTeam({order,search='',filtered}) {
  const tasks=order.team||[]
  if (!tasks.length) return <OrderTeam order={order}/>
  const match=workerMatch(search)
  // Keep the reason for a search result or a delay visible in the list.
  if (filtered||tasks.some(t=>match(t.assignee)||t.supply_gaps?.length||t.pause_reason)||order.pause_reason)
    return <OrderTeam order={order} detail/>
  const pending=tasks.filter(t=>t.state!=='done')
  const sorted=[...(pending.length?pending:tasks)].sort((a,b)=>priority(a)-priority(b))
  const first=sorted[0]
  const people=new Map(sorted.filter(t=>t.assignee).map(t=>[t.worker||t.assignee,t.assignee]))
  const more=people.size-(first.assignee?1:0)
  const name=first.prior_open?'Ждём предыдущую операцию':first.assignee||states[first.state]
  const label='Исполнители и этапы наряда № '+order.number
  return <Popover>
    <PopoverTrigger asChild>
      <Button type="button" variant="ghost" size="sm" className="-ml-1 max-w-full gap-1 !px-1 text-left font-normal"
        title={[...people.values()].join(', ')||name} aria-label={label+' · '+name+(more>0?' и ещё '+more:'')}>
        <span className="truncate">{name}</span>
        {more>0&&<span className="shrink-0 font-medium text-primary">+{more}</span>}
        <ChevronDown className="shrink-0 text-muted-foreground"/>
      </Button>
    </PopoverTrigger>
    <PopoverContent align="start" collisionPadding={12} aria-label={label}
      className="max-h-[var(--radix-popover-content-available-height)] w-80 max-w-[calc(100vw-24px)] overflow-y-auto">
      <p className="mb-3 text-sm font-semibold">{label}</p>
      <OrderTeam order={order} detail/>
    </PopoverContent>
  </Popover>
}

export function OrderTeam({order,detail=false,search=''}) {
  if (!order.team) return null
  const paused=order.production_paused_at||order.paused
  const tasks=order.team.map(t=>({...t,state:paused&&t.state==='started'?'paused':t.state}))
  const pending=tasks.filter(t=>t.state!=='done')
  // Keep the current assignee visible alongside the completed step that
  // matched the search. Do not expand the entire history in the register.
  const match=workerMatch(search)
  const visible=detail||!pending.length?tasks:
    search?tasks.filter(t=>t.state!=='done'||match(t.assignee)):pending
  if (!visible.length) {
    if (['new','waiting','accepted','modeling','production'].includes(order.status)) return <span className="text-sm text-muted-foreground">Не назначен</span>
    return <span className="text-sm text-muted-foreground">Нет данных</span>
  }
  const items=detail?new Map((order.items??[]).map(item=>[String(item.id),item])):null
  const multiple=multipleItems(tasks)
  const step=(t,includeGaps=true)=>stepLabel(order,t,items?.get(t.item_id)??(multiple?{teeth:t.item_teeth}:null),includeGaps)
  const lines=Object.keys(states).flatMap(state=>{
    const people=new Map()
    for (const t of visible.filter(t=>t.state===state&&!t.prior_open)) {
      const key=t.worker||t.assignee
      if (!people.has(key)) people.set(key,{person:t.assignee,steps:new Set(),waiting:[]})
      const person=people.get(key)
      const label=[step(t,false),t.pause_reason].filter(Boolean).join(' · ')
      if (t.supply_gaps?.length) person.waiting.push({label,task:t})
      else person.steps.add(label)
    }
    return [...people].map(([key,{person,steps,waiting}])=>({state,key,person,waiting,steps:[...steps].join(detail?'\n':', ')}))
  })
  const later=[...new Set(visible.filter(t=>t.prior_open).map(t=>
    [step(t),t.assignee||states[t.state]].filter(Boolean).join(' · ')))]
  return <span className="grid gap-1.5 whitespace-normal text-sm leading-5 [overflow-wrap:anywhere]">
    {paused&&<span className="font-medium">Наряд приостановлен{order.pause_reason&&' · '+order.pause_reason}</span>}
    {!lines.length&&later.length>0&&<span className="font-medium">Ждём предыдущую операцию</span>}
    {lines.map(({state,key,person,steps,waiting})=><span key={state+'-'+key} className="block">
      <span className="block font-medium">{person||states[state]}</span>
      {steps&&(!detail&&state==='done'&&person?
        <span className="block text-xs text-muted-foreground" title={steps}>{states[state]}</span>:
        <span className="block whitespace-pre-line text-xs text-muted-foreground">{person&&states[state]+' · '}{steps}</span>)}
      {waiting.map(({task,label})=><span key={task.task_id} className="mt-1 block text-xs text-muted-foreground">
        {person&&states[state]+' · '}{label}
        {task.supply_gaps.map((gap,i)=><span key={i} className="block text-amber-800">{gapText(gap)}</span>)}
      </span>)}
    </span>)}
    {!!later.length&&<span className="block whitespace-pre-line text-xs text-muted-foreground">
      Дальше · {later.join(detail?'\n':', ')}
    </span>}
  </span>
}
