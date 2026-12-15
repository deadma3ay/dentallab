import { lifetime } from './courier-queue'

const routeKey = 'dental-courier-offline-route'

export function clearOfflineCourierRoute() {
  try { localStorage.removeItem(routeKey) } catch { /* Storage can be disabled. */ }
}

export function readOfflineCourierRoute() {
  try {
    const entry = JSON.parse(localStorage.getItem(routeKey))
    if (!entry) return null
    if (Date.now() >= entry.expiresAt) {
      clearOfflineCourierRoute()
      return null
    }
    return entry
  } catch { return null }
}

export async function saveOfflineCourierRoute(user, plan, signal) {
  if (!('serviceWorker' in navigator)) throw new Error('В этом браузере офлайн-режим недоступен.')
  const registration = await navigator.serviceWorker.register('/courier-offline.js')
  const worker = registration.installing || registration.waiting || registration.active
  if (!worker) throw new Error('Не удалось подготовить офлайн-режим.')
  if (worker.state !== 'activated') await new Promise((resolve, reject) => {
    const changed = () => {
      if (worker.state !== 'activated' && worker.state !== 'redundant') return
      worker.removeEventListener('statechange', changed)
      if (worker.state === 'activated') resolve()
      else reject(new Error('Не удалось подготовить офлайн-режим.'))
    }
    worker.addEventListener('statechange', changed)
    changed()
  })
  signal.throwIfAborted()
  return refreshOfflineRoute(user,plan)
}

// Keep the day's address book and package codes, never a free-form order
// comment, case information, shipment contents or recipient names.
export function refreshOfflineRoute(user,plan,until=Date.now()+lifetime) {
  const points=plan.points.map(({id,route_position,route_stop_id,route_stop_from,route_stop_to,order_number,
    kind,clinic,window_from,window_to,status,arrived_at,address,contact,shipments,eta_seconds,
    actions,fitting_id,strict_handoff,receipt_required,branch_check,navigation_point})=>({
    id,route_position,route_stop_id,route_stop_from,route_stop_to,order_number,kind,clinic,window_from,window_to,
    status,arrived_at,address,contact,eta_seconds,actions,fitting_id,strict_handoff,receipt_required,branch_check,navigation_point,
    shipments:shipments.map(({id,number,state,incident,custody_revision,in_custody})=>
      ({id,number,state,incident,custody_revision,in_custody})),
  }))
  const entry={userId:user.id,time_zone:user.time_zone,plan:{date:plan.date,points,published:plan.published,synced_at:plan.synced_at},
    expiresAt:Math.min(until,plan.synced_at+lifetime)}
  localStorage.setItem(routeKey,JSON.stringify(entry))
  return entry
}
