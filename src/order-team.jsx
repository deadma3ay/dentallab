import { taskBlocker } from './task-status'

const states={started:'Работает',paused:'Пауза',assigned:'Назначен',free:'Без исполнителя',scan:'По бирке',done:'Выполнено'}

function stepLabel(order,t,item) {
  const progress=order.team_progress?.[t.task_id]
  const teeth=Array.isArray(item?.teeth)?item.teeth.join(', '):item?.teeth
  const step=[t.step,item?.name,teeth].filter(Boolean).join(' · ')
  if (!progress) return step
  const reason=taskBlocker({...progress,assignee:t.assignee,started_at:['started','paused'].includes(t.state),
    task_paused_at:t.state==='paused'})
  if (reason==='Нужен исполнитель'||reason==='Задание на паузе') return step
  return [step,reason||(['assigned','scan'].includes(t.state)?'Можно начать':'')].filter(Boolean).join(' · ')
}

export function OrderTeam({order,detail=false}) {
  if (!order.team) return null
  const paused=order.production_paused_at||order.paused
  const tasks=order.team.map(t=>({...t,state:paused&&t.state==='started'?'paused':t.state}))
  const pending=tasks.filter(t=>t.state!=='done')
  const visible=detail||!pending.length?tasks:pending
  if (!visible.length) {
    if (['new','waiting','accepted','modeling','production'].includes(order.status)) return <span className="text-sm text-muted-foreground">Не назначен</span>
    return <span className="text-sm text-muted-foreground">Нет данных</span>
  }
  const items=detail?new Map((order.items??[]).map(item=>[String(item.id),item])):null
  const lines=Object.keys(states).flatMap(state=>{
    const people=new Map()
    for (const t of visible.filter(t=>t.state===state)) {
      const key=t.worker||t.assignee
      if (!people.has(key)) people.set(key,{person:t.assignee,steps:new Set()})
      people.get(key).steps.add(stepLabel(order,t,items?.get(t.item_id)))
    }
    return [...people].map(([key,{person,steps}])=>({state,key,person,steps:[...steps].join(detail?'\n':', ')}))
  })
  return <span className="grid gap-1.5 whitespace-normal text-sm leading-5 [overflow-wrap:anywhere]">
    {lines.map(({state,key,person,steps})=><span key={state+'-'+key} className="block">
      <span className="block font-medium">{person||states[state]}</span>
      <span className="block whitespace-pre-line text-xs text-muted-foreground">{person&&states[state]+' · '}{steps}</span>
    </span>)}
  </span>
}
