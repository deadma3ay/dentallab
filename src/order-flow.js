// The card groups events by purpose. The full log remains available on the status button.
export function orderFlow(order) {
  const {status,source,scan_state:scan}=order
  const items=order.items.filter(item=>!item.canceled_at)
  const progress=Object.values(order.team_progress??{}).filter(task=>!task.prior_open)
  const physical=source==='physical'||items.some(item=>['physical','both'].includes(item.input_kind))
  const digital=source==='digital'||items.some(item=>['digital','both'].includes(item.input_kind))
  const input=physical&&digital?'Исходники':physical?'Получение слепка':'Получение скана'
  const needInput=physical||digital
  const intake=['new','waiting'].includes(status)
  const steps=[['intake',intake?'Приёмка':'Принят'],...(needInput?[['input',input]]:[]),
    ['work','Изготовление'],['quality','Контроль'],['issue','Выдача']]
  const step=(key,label,tone='active')=>{
    if (intake&&key==='input') steps[0][1]='Создан'
    return {steps,index:steps.findIndex(s=>s[0]===key),label,tone}
  }
  if (status==='canceled') return {steps:[],index:-1,label:'Отменён',tone:'cancel'}
  if (status==='closed'||status==='delivered') return step('issue',status==='closed'?'Завершён':'Выдан','done')
  if (status==='transferred') return step('issue','В пути')
  if (status==='ready') return step('issue',order.handover_mode==='self'?'Готов к выдаче':'Готов к передаче','ready')
  if (intake) {
    if (order.clarification_pending) return step('intake','Ждём ответ','wait')
    if (status==='new') return step('intake','Новый')
    if (scan==='verified') return step('intake','Ждёт приёмки','wait')
    if (!needInput) return step('intake','Ожидает данных','wait')
  }
  const inWork=(order.team??[]).some(t=>t.state==='started')||items.some(item=>item.production_state==='active')
  const delivery=items.filter(item=>['transferred','delivered','delivery_scheduled','delivery_failed','ready'].includes(item.production_state))
  const pending=items.filter(item=>!delivery.includes(item))
  const checking=status==='quality'||(pending.length&&pending.every(i=>i.production_state==='finished'))
  const mixed=inWork||delivery.length>0
  const missingScan=digital&&['review','replace','missing'].includes(scan)
  const missingSample=physical&&(progress.some(t=>t.samples_ready===false)||order.office_samples?.unassigned_samples)
  const blocked=missingScan||missingSample
  const phase=blocked&&!mixed?'input':checking?'quality':'work'
  if (order.production_paused_at) return step(phase,'На паузе','wait')
  if (intake||blocked&&!mixed) {
    if (scan==='review') return step('input','Скан на проверке','wait')
    if (scan==='replace') return step('input','Нужна замена скана','wait')
    if (missingSample&&missingScan) return step('input','Ждём исходники','wait')
    if (missingSample||physical&&!digital) return step('input','Ожидает слепок','wait')
    return step('input','Ожидает скан','wait')
  }
  if (checking) return step('quality','Контроль качества')
  if (delivery.length&&delivery.length===items.length) return step('issue','Выдача')
  if (delivery.some(i=>i.production_state==='delivered')) return step('work','Выдан частично')
  if (status==='modeling') return step('work','Моделирование')
  if (!inWork&&pending.some(item=>item.production_state==='unplanned')) return step('work','Нужен план','wait')
  if (!inWork&&progress.some(t=>t.material_short)) return step('work','Ждём материал','wait')
  if (status==='accepted'&&!inWork) return step('work',order.planned_production?'В очереди':'Принят')
  return step('work','В производстве')
}
