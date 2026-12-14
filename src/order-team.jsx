import { taskBlocker } from './task-status'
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

function stepLabel(order,t,item) {
  const progress=order.team_progress?.[t.task_id]
  const teeth=Array.isArray(item?.teeth)?item.teeth.join(', '):item?.teeth
  const step=[t.step,item?.name,teeth].filter(Boolean).join(' · ')
  if (!progress||t.prior_open) return step
  const reason=taskBlocker({...progress,assignee:t.assignee,started_at:['started','paused'].includes(t.state),
    task_paused_at:t.state==='paused'})
  if (reason==='Нужен исполнитель'||reason==='Задание на паузе') return step
  return [step,reason||(['assigned','scan'].includes(t.state)?'Можно начать':'')].filter(Boolean).join(' · ')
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
  const lines=Object.keys(states).flatMap(state=>{
    const people=new Map()
    for (const t of visible.filter(t=>t.state===state&&!t.prior_open)) {
      const key=t.worker||t.assignee
      if (!people.has(key)) people.set(key,{person:t.assignee,steps:new Set()})
      people.get(key).steps.add([stepLabel(order,t,items?.get(t.item_id)),t.pause_reason].filter(Boolean).join(' · '))
    }
    return [...people].map(([key,{person,steps}])=>({state,key,person,steps:[...steps].join(detail?'\n':', ')}))
  })
  const later=[...new Set(visible.filter(t=>t.prior_open).map(t=>
    [stepLabel(order,t,items?.get(t.item_id)),t.assignee||states[t.state]].filter(Boolean).join(' · ')))]
  return <span className="grid gap-1.5 whitespace-normal text-sm leading-5 [overflow-wrap:anywhere]">
    {paused&&<span className="font-medium">Наряд приостановлен{order.pause_reason&&' · '+order.pause_reason}</span>}
    {!lines.length&&later.length>0&&<span className="font-medium">Ждём предыдущую операцию</span>}
    {lines.map(({state,key,person,steps})=><span key={state+'-'+key} className="block">
      <span className="block font-medium">{person||states[state]}</span>
      <span className="block whitespace-pre-line text-xs text-muted-foreground">{person&&states[state]+' · '}{steps}</span>
    </span>)}
    {!!later.length&&<span className="block whitespace-pre-line text-xs text-muted-foreground">
      Дальше · {later.join(detail?'\n':', ')}
    </span>}
  </span>
}
