const states={started:'Работает',paused:'Пауза',assigned:'Назначен',free:'Без исполнителя',done:'Выполнено'}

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
      if (!people.has(t.assignee)) people.set(t.assignee,new Set())
      const item=items?.get(t.item_id)
      const teeth=Array.isArray(item?.teeth)?item.teeth.join(', '):item?.teeth
      people.get(t.assignee).add([t.step,item?.name,teeth].filter(Boolean).join(' · '))
    }
    return [...people].map(([person,steps])=>({state,person,steps:[...steps].join(detail?'\n':', ')}))
  })
  return <span className="grid gap-1.5 whitespace-normal text-sm leading-5 [overflow-wrap:anywhere]">
    {lines.map(({state,person,steps})=><span key={state+'-'+person} className="block">
      <span className="block font-medium">{person||states[state]}</span>
      <span className="block whitespace-pre-line text-xs text-muted-foreground">{person&&states[state]+' · '}{steps}</span>
    </span>)}
  </span>
}
