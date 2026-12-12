const routeKey = 'dental-courier-offline-route'
const routeLifetime = 12 * 60 * 60 * 1000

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
  const points = plan.points.map(({ id, route_position, route_stop_id, route_stop_from, route_stop_to, order_number,
    kind, clinic, window_from, window_to, status, arrived_at, address, contact, comment, shipments, eta_seconds }) =>
    ({ id, route_position, route_stop_id, route_stop_from, route_stop_to, order_number, kind, clinic, window_from, window_to,
      status, arrived_at, address, contact, comment, shipments, eta_seconds }))
  const entry = { userId: user.id, plan: { date: plan.date, points }, expiresAt: Date.now() + routeLifetime }
  localStorage.setItem(routeKey, JSON.stringify(entry))
  return entry
}
