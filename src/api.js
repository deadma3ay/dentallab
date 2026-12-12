import { useEffect, useRef, useState } from 'react'

let activeWorkspace = null

export function setActiveWorkspace(id) {
  activeWorkspace = id
}

export async function api(action = 'session', params = {}, options = {}) {
  const { data, csrf, requestId, signal } = options
  const query = new URLSearchParams({ action, ...params })
  const multipart=data instanceof FormData
  const workspace = activeWorkspace && action!=='session' ? { 'X-Dental-Workspace': activeWorkspace } : {}
  const request = data === undefined ? { signal,headers:workspace } : {
    method: 'POST',
    headers: {
      ...workspace,
      ...(!multipart&&{'Content-Type': 'application/json'}),
      'X-CSRF-Token': csrf,
      'X-Request-Id': requestId ?? crypto.randomUUID(),
    },
    body: multipart?data:JSON.stringify(data),
    signal,
  }
  const response = await fetch('/api.php?' + query, request)
  let result
  try { result = await response.json() } catch {
    throw new Error('Сервер вернул неожиданный ответ.')
  }
  if (!response.ok) {
    if (action!=='session'&&[401,403,409].includes(response.status)) window.dispatchEvent(new Event('dental:check-access'))
    throw Object.assign(new Error(result.error ?? 'Запрос не выполнен.'), {
      status: response.status, clinicMatches: result.clinic_matches,
    })
  }
  return result
}

export function useQuery(action, params = {}, pollMs = 0, bodyCsrf = null) {
  const key = JSON.stringify(params)
  const [version, setVersion] = useState(0)
  const [result, setResult] = useState({ loading: true })
  useEffect(() => {
    const controller = new AbortController()
    let timer
    setResult({ loading: true })
    function schedule() {
      if (pollMs&&!controller.signal.aborted) timer=setTimeout(()=>{
        if (document.visibilityState==='visible') load()
        else schedule()
      },pollMs)
    }
    async function load() {
      try {
        const data=bodyCsrf
          ? await api(action, {}, { signal:controller.signal, data:JSON.parse(key), csrf:bodyCsrf })
          : await api(action, JSON.parse(key), { signal: controller.signal })
        if (!controller.signal.aborted) setResult({ data, dataKey: key })
      } catch (error) {
        if (controller.signal.aborted) return
        setResult({ error: error.message, expired: error.status === 401, status: error.status })
        if ([401,403].includes(error.status)) return
      }
      schedule()
    }
    load()
    return () => {controller.abort();clearTimeout(timer)}
  }, [action, key, version, pollMs, bodyCsrf])
  return { ...result, refresh: () => setVersion(v => v + 1) }
}

export function useMutation(csrf) {
  const [pending, setPending] = useState(false)
  const [error, setError] = useState('')
  const submitting = useRef(false)
  const last = useRef(null)
  async function send(action, data = {}, onSuccess, onFailure) {
    if (submitting.current) return
    submitting.current = true
    setPending(true)
    setError('')
    const key = JSON.stringify([action, data])
    const requestId = last.current?.key === key ? last.current.requestId : crypto.randomUUID()
    last.current = { key, requestId }
    try {
      const result = await api(action, {}, { data, csrf, requestId })
      last.current = null
      await onSuccess?.(result)
      return result
    } catch (failure) {
      if (failure.status && failure.status < 500) last.current = null
      setError(failure.message)
      onFailure?.(failure)
    } finally {
      submitting.current = false
      setPending(false)
    }
  }
  return { send, pending, error, setError }
}
