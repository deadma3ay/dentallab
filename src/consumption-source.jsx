const usageLabels={norm:'По норме',declared:'Указано вручную',measured:'Измерено'}
const quantity=value=>String(Number(value)/1000).replace('.',',')

export function usageLabel(origin) {
  return usageLabels[origin]||'Основание не записано'
}

export function estimateLabel(model,unit) {
  if (model.estimate==null) return 'Оценка не указана'
  const source=model.estimate_basis==='software'?'Расчёт программы · '+model.estimate_program:
    model.estimate_basis==='manual'?'Оценка сотрудника · '+(model.estimate_author||model.author):'Источник оценки не записан'
  return source+' · '+quantity(model.estimate)+' '+unit
}

export function VersionEstimate({model,task}) {
  const norm=Number(task.base_material_quantity??task.required_quantity)
  const difference=model.estimate==null?0:Number(model.estimate)-norm
  return <div className="space-y-1 [overflow-wrap:anywhere]">
    <p>Норма задания · {quantity(norm)} {task.unit}</p>
    <p>{estimateLabel(model,task.unit)}</p>
    {difference!==0&&<p className="text-muted-foreground">Отклонение оценки от нормы · {difference>0?'+':''}{quantity(difference)} {task.unit}</p>}
  </div>
}
