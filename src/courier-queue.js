// One key per operation. A second tab appending a mark cannot overwrite a
// simultaneous acknowledgement, and a crash between replies loses no other rows.
const prefix=id=>'dental-courier:'+id+':pending:'
const changed='dental:courier-marks'
export const lifetime=12*60*60*1000

export function pendingMarks(id) {
  const rows=[]
  try {
    for (const key of Object.keys(localStorage)) {
      if (!key.startsWith(prefix(id))) continue
      let row
      try {row=JSON.parse(localStorage.getItem(key))} catch {continue}
      if (row?.data?.id&&row.data.step&&key===prefix(id)+row.requestId) rows.push(row)
    }
  } catch { /* A write is refused if the browser blocks storage. */ }
  return rows.sort((a,b)=>a.sequence-b.sequence||a.requestId.localeCompare(b.requestId))
}

export function observeMarks(id,update) {
  const reload=()=>update(pendingMarks(id))
  const storage=e=>{if (!e.key||e.key.startsWith(prefix(id))) reload()}
  window.addEventListener(changed,reload)
  window.addEventListener('storage',storage)
  reload()
  return ()=>{
    window.removeEventListener(changed,reload)
    window.removeEventListener('storage',storage)
  }
}

export function writeMark(id,row) {
  try {
    const key=prefix(id)+row.requestId
    const raw=JSON.stringify(row)
    localStorage.setItem(key,raw)
    if (localStorage.getItem(key)!==raw) throw new Error()
  } catch {throw new Error('Не удалось сохранить отметку на устройстве. Проверьте доступ и свободное место в браузере.')}
  window.dispatchEvent(new Event(changed))
}

export function removeMark(id,key) {
  localStorage.removeItem(prefix(id)+key)
  window.dispatchEvent(new Event(changed))
}

export function enqueueMark(id,plan,data) {
  const now=Date.now()
  if (!plan?.published?.revision||!plan.synced_at||now-plan.synced_at>=lifetime)
    throw new Error('Подключитесь к сети и обновите маршрут перед новой отметкой.')
  const point=plan.points.find(p=>p.id===data.id)
  if (!point) throw new Error('Точка отсутствует в маршруте.')
  if (data.step==='incident'&&(!data.note?.trim()||data.shipment_ids?.length!==1||
      !['lost','damaged'].includes(data.incident_kind))) throw new Error('Проверьте место, вид инцидента и обстоятельства.')
  if (['collect','deliver'].includes(data.step)) {
    if (point.receipt_required&&!data.recipient?.trim()) throw new Error('Укажите получателя.')
    if (!data.shipment_ids?.length) throw new Error('Отметьте фактически переданные места.')
  }
  const queue=pendingMarks(id)
  if (['incident','deliver'].includes(data.step)) {
    const current=localPoints(plan,queue).find(p=>p.id===data.id)
    if (data.shipment_ids?.some(id=>current.shipments.some(s=>s.id===id&&(s.incident||s.waiting))))
      throw new Error('Передача этого места остановлена или уже ожидает отправки.')
  }
  const row={requestId:crypto.randomUUID(),sequence:Math.max(now,(queue.at(-1)?.sequence||0)+1),
    data:{...data,offline:{date:plan.date,revision:plan.published.revision,synced_at:plan.synced_at,marked_at:now}}}
  writeMark(id,row)
  return row
}

async function digest(data) {
  const raw=new TextEncoder().encode('courier-action\n'+JSON.stringify(data))
  const bytes=await crypto.subtle.digest('SHA-256',raw)
  return [...new Uint8Array(bytes)].map(n=>n.toString(16).padStart(2,'0')).join('')
}

// Reconcile even an expired entry. The server may already have the original
// result. A missing, obsolete mark is submitted as evidence for review only.
export async function sendPending(id,csrf,api,freshKey) {
  const send=async()=>{
    let received=0,reviews=0,problem=''
    for (const row of pendingMarks(id)) {
      const {requestId,data}=row
      if (row.blocked) continue
      try {
        let state='missing'
        if (freshKey!==requestId) {
          const receipt=await api('courier-receipt',{key:requestId,digest:await digest(data)},
            {signal:AbortSignal.timeout(15000)})
          state=receipt.state
        }
        if (state==='missing') {
          if (!data.offline) {
            writeMark(id,{...row,blocked:'Старая отметка без версии маршрута. Сверьте её с диспетчером.'})
            continue
          }
          const response=await api('courier-action',{}, {data,csrf,requestId,signal:AbortSignal.timeout(20000)})
          state=response.review?'review':'received'
        }
        if (!['review','received'].includes(state)) throw new Error('Нет подтверждения сервера.')
        removeMark(id,requestId)
        if (state==='review') reviews++
        else received++
      } catch (failure) {
        if ([400,404,409,422].includes(failure.status)) {
          writeMark(id,{...row,blocked:failure.message})
          continue
        }
        problem=failure.status===401?'Войдите снова под той же учётной записью для сверки отметок.':
          failure.status===403?failure.message:'Связь прервалась. Отметки сохранены. Повторите отправку после восстановления связи.'
        break
      }
    }
    return {received,reviews,problem}
  }
  return navigator.locks?.request?navigator.locks.request(prefix(id),send):send()
}

export function localPoints(plan,queue) {
  const points=plan.points.map(p=>({...p,shipments:p.shipments?.map(s=>({...s}))??[],pending:[]}))
  // A combined stop must not set off with only the pickup half available.
  for (const point of points) {
    if (!point.strict_handoff||point.kind==='pickup'||point.status!=='scheduled') continue
    if (point.shipments.some(s=>s.state==='courier')&&point.shipments.every(s=>['courier','received'].includes(s.state))) continue
    for (const member of points) if (point.id===member.id||point.route_stop_id&&member.route_stop_id===point.route_stop_id)
      member.actions=member.actions?.filter(step=>step!=='depart')
  }
  for (const {data,blocked} of queue) {
    const current=points.find(p=>p.id===data.id)
    if (!current) continue
    const group=data.route_stop_id&&['depart','arrive'].includes(data.step)
    const members=group?points.filter(p=>p.route_stop_id===data.route_stop_id):[current]
    for (const p of members) {
      if (!p.pending.includes(data.step)) p.pending.push(data.step)
      if (blocked||data.offline?.date!==plan.date||data.offline?.revision!==plan.published?.revision) {
        p.actions=[]
        continue
      }
      if (data.step==='incident') {
        for (const s of p.shipments) if (data.shipment_ids?.includes(s.id)) {
          s.waiting=true
          s.incident=data.incident_kind
        }
        continue
      }
      if (!p.actions?.includes(data.step)) continue
      if (data.step==='depart') {
        p.actions=['arrive','problem']
        if (p.kind!=='pickup'&&!p.strict_handoff) {
          for (const s of p.shipments) if (s.state==='origin'||s.state==='unknown') s.localDispatch=true
        }
      } else if (data.step==='arrive') {
        p.actions=[p.kind==='pickup'?'collect':'deliver','problem']
      } else if (data.step==='problem') p.actions=[]
      else if (data.step==='delay') p.actions=p.actions.filter(a=>a!=='delay')
      else {
        for (const s of p.shipments) if (!data.shipment_ids||data.shipment_ids.includes(s.id)) s.waiting=true
        const more=p.shipments.some(s=>!s.waiting&&!s.incident&&(p.kind==='pickup'?['origin','unknown'].includes(s.state):s.state==='courier'||s.localDispatch))
        if (!more) p.actions=[]
      }
    }
  }
  return points
}
