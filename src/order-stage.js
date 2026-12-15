import { taskBlocker } from './task-status.js'

const route=['new','waiting','accepted','modeling','production','quality','ready','transferred','delivered','closed']

export function orderTone({status,production_paused_at}) {
  if (status==='canceled') return 'cancel'
  if (status==='delivered'||status==='closed') return 'done'
  if (status==='ready') return 'ready'
  if (production_paused_at||status==='waiting') return 'wait'
  return 'active'
}

// Unlike the dialog, the card receives newest-first events. Show the latest
// occurrence of each stage, retaining the stage's place on repeat visits.
export function cardStages({status,created_at,history}) {
  const rows=orderTimeline({status,created_at,history:[...history].reverse()})
  return [...new Map(rows.map(row=>[row.status,row])).values()]
}

// Keep real returns to production in sequence. Never mark optional or missing
// events as completed, and never promise another step after cancellation.
export function orderTimeline({status,created_at,history}) {
  const events=[{status:'new',created_at}]
  for (const event of history) if (event.status!==events.at(-1).status) events.push(event)
  if (events.at(-1).status!==status) events.push({status})
  const rows=[]
  let next=0
  for (const event of events) {
    const index=route.indexOf(event.status)
    if (index>next) for (const key of route.slice(next,index)) rows.push({status:key,state:'skipped'})
    rows.push({...event,state:event===events.at(-1)?'current':'past'})
    next=index+1
  }
  if (status!=='canceled') for (const key of route.slice(next)) rows.push({status:key,state:'future'})
  return rows
}

const waiting=text=>({text,tone:'waiting'})
const progress=text=>({text,tone:'progress'})
const ready=text=>({text,tone:'ready'})
const actions={
  help:'Вопрос техника',price:'Нужна цена',plan:'Нужен план',assign:'Нужен техник',
  reserve:'Запрос материала',stock:'Ждём материал',scan:'Нужна проверка скана',
  receive:'Слепок у курьера',review:'Проверка слепка',link:'Ждём слепок',replace:'Нужен новый слепок',
  incident:'Проблема передачи',reschedule:'Уточнить забор',act:'Нужен акт',
}

function taskStage(row) {
  const pending=(row.team||[]).filter(t=>t.state!=='done'&&!t.prior_open)
  const current=pending.find(t=>t.state==='started')
  if (current) return progress(['В работе',current.step].filter(Boolean).join(' · '))
  const task=pending.find(t=>t.state==='paused')||pending.find(t=>t.supply_gaps?.length)||pending[0]
  if (!task) return null
  // The list has only a subset of production fields. An absent scan
  // state does not establish a missing input (e.g. a legacy order).
  const reason=taskBlocker({
    task_paused_at:task.state==='paused',material_short:!!task.supply_gaps?.length,
    source_ready:row.scan_state!=='missing',assignee:task.assignee,work_dispatch:task.state,
  })
  if (reason) return waiting(reason)
  if (task.state==='scan') return progress('По бирке')
  return progress(['Назначено',task.step].filter(Boolean).join(' · '))
}

// The menu can open a filtered part of the order. The stage must always
// describe the actual order, regardless of which filter brought it here.
export function orderStage(row,office) {
  const {status,office_action:action,scan_state:scan,sample_states:samples=[],office_ready:batch}=row
  if (status==='canceled'||status==='closed'&&action!=='act') return null
  if (!office) {
    if (row.reply_requested) return waiting('Лаборатория ждёт ответ')
    if (scan==='review') return {...progress('Скан на проверке'),link:'files'}
    if (scan==='replace') return waiting('Нужна замена скана')
    return row.production_paused_at?waiting('На паузе'):null
  }
  if (row.production_paused_at) return waiting('На паузе')
  if (row.waiting_since) return {...waiting('Ждём ответ врача'),link:'order'}
  if (action==='delivery'||action==='handoff') {
    const label=action==='delivery'?'К доставке':'К выдаче'
    if (!batch?.partial) return ready(label)
    const pieces=batch.teeth?(/^[1-4][1-8]$/.test(batch.teeth)?'зуб ':'')+batch.teeth:'позиций '+batch.count
    return ready(label+' · '+pieces)
  }
  if (action==='close') return ready('Можно завершить')
  if (action==='check'||action==='quality') return progress(status==='quality'?'Ждёт проверки':'Контроль качества')
  if (actions[action]) return waiting(actions[action])
  if (row.unpriced) return waiting('Нужна цена')
  if (row.missing_fields) return waiting('Уточнить данные')
  if (row.answer_received) return progress('Ответ врача получен')
  if (row.needs_plan) return waiting('Нужен план')
  if (scan==='replace') return waiting('Нужна замена скана')
  if (scan==='review') return waiting('Нужна проверка скана')
  if (scan==='missing'||action==='source') return waiting('Ждём скан')
  if (samples.some(s=>['pickup','legacy_pickup','link'].includes(s))) return waiting('Ждём слепок')
  if (status==='new'||status==='waiting') return waiting('Ждёт приёмки')
  if (status==='quality') return progress('Ждёт проверки')
  if (!['accepted','production','modeling'].includes(status)) return null
  return taskStage(row)||(samples.includes('checked')?ready('Слепок проверен'):null)
}
