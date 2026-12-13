export const qty = amount => String(Number(amount)/1000).replace('.',',')
export const outstanding = task => Number(task.required_quantity)-Number(task.run_quantity||0)
export const deficit = task => outstanding(task)-Number(task.reserved_quantity)
export const supplies=task=>[task,...(task.extra_materials||[])].filter(s=>s.material_id)
export const shortages=task=>supplies(task).filter(s=>deficit(s)>0)

export function taskBlocker(task,preparation) {
  if (task.fitting_blocked) return task.fitting_status==='returning'?'Ожидает возврата с примерки':'Ожидает примерки'
  if (task.order_paused) return 'Заказ на паузе'
  if (task.cad_blocked) return task.cad_needs_replacement?'Нужна замена скана':'Ждём согласования CAD'
  if (task.task_paused_at) return 'Задание на паузе'
  if (!task.started_at&&(task.equipment_busy||task.equipment?.busy)) return 'Ожидает оборудование'
  if (task.material_short) return 'Не хватает материала'
  const missing=shortages(task)
  if (missing.length) return 'Дефицит '+missing.map(s=>(task.extra_materials?.length?s.material+' · ':'')+qty(deficit(s))+' '+s.unit).join(', ')
  if (task.expired_short&&!task.started_at) return 'Недостаточно доступных партий'
  if (task.samples_ready===false) return task.input_kind?'Ожидает проверки слепка':'Ожидает забора'
  if (task.batch_waiting) return 'Общая подготовка ждёт исходники других изделий'
  if (!task.source_ready) return 'Ожидает скан'
  if (task.prior_open) return preparation?'Сначала завершите «'+preparation.name+'»':'Ожидает предыдущую операцию'
  if (task.outsourced) return task.contract?(task.contract.overdue?'Подрядчик просрочил сдачу':'Ожидает приёмки'):'Выберите подрядчика'
  if (task.no_admission) return 'Требуется допуск к операции'
  if (!task.assignee&&task.work_dispatch==='scan') return ''
  if (!task.assignee) return 'Нужен исполнитель'
  return ''
}

export function taskState(task,preparation) {
  if (task.finished_at) return 'Завершено'
  if (task.item_canceled_at) return 'Отменено'
  if (['canceled','closed'].includes(task.order_status)) return 'Закрыто'
  return taskBlocker(task,preparation)||(task.started_at?'В работе':'Можно начать')
}
