import { useEffect, useRef, useState } from 'react'

let activeWorkspace = null

export function cadDownloadUrl(row) {
  if (row.layer&&!row.file) return '/api.php?action=quality-model-download&id='+encodeURIComponent(row.version_id)
  if (row.officeDraft) return '/api.php?action=office-draft-download&draft='+encodeURIComponent(row.officeDraft)+'&id='+encodeURIComponent(row.version_id)
  if (row.incoming) return '/api.php?action=journal-scan-download&incoming='+encodeURIComponent(row.incoming)+'&id='+encodeURIComponent(row.version_id)
  return '/api.php?action=cad-download&id='+encodeURIComponent(row.version_id)+
    (row.task_id?'&task='+encodeURIComponent(row.task_id):'')
}

let zoneRevision = 0
export function setActiveWorkspace(id, revision = 0) {
  activeWorkspace = id
  zoneRevision = revision
}

export function transferMesh(data,csrf,signal,progress,action='cad-upload') {
  return new Promise((resolve,reject)=>{
    const request=new XMLHttpRequest()
    request.open('POST','/api.php?action='+action)
    request.timeout=180000
    request.responseType='json'
    request.setRequestHeader('X-CSRF-Token',csrf)
    request.setRequestHeader('X-Request-Id',crypto.randomUUID())
    if (activeWorkspace) request.setRequestHeader('X-Dental-Workspace',activeWorkspace)
    if (activeWorkspace) request.setRequestHeader('X-Dental-Clock',String(zoneRevision))
    request.upload.onprogress=e=>{
      if (e.lengthComputable&&e.total) progress(Math.min(99,Math.floor(100*e.loaded/e.total)))
    }
    request.upload.onload=()=>progress(100)
    request.onload=()=>{
      const {status,response}=request
      if (status===200&&response?.id) return resolve(response)
      if ([401,403,409].includes(status)) window.dispatchEvent(new Event('dental:check-access'))
      const fallback=status===413?'Максимальный размер файла — 100 МБ.':'Сервер не подтвердил загрузку.'
      reject(Object.assign(new Error(response?.error??fallback),{status:status===200?0:status}))
    }
    request.ontimeout=request.onerror=()=>reject(new Error('Связь прервалась. При повторе одинаковый файл не создаст новую версию.'))
    request.onabort=()=>reject(new Error('Загрузка прервана.'))
    signal.addEventListener('abort',()=>request.abort(),{once:true})
    request.send(data)
  })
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
      ...(activeWorkspace && action!=='session' && {'X-Dental-Clock':String(zoneRevision)}),
      ...(!multipart&&{'Content-Type': 'application/json'}),
      'X-CSRF-Token': csrf,
      'X-Request-Id': requestId ?? crypto.randomUUID(),
    },
    body: multipart?data:JSON.stringify(data),
    signal,
  }
  const response = await fetch('/api.php?' + query, request)
  if (action==='journal-month-zip'&&response.ok) {
    if (response.headers.get('Content-Type')?.split(';')[0]!=='application/zip')
      throw new Error('Вместо архива пришёл другой файл. Обновите список документов.')
    return response.blob()
  }
  let result
  try { result = await response.json() } catch {
    throw new Error('Сервер вернул неожиданный ответ.')
  }
  if (!response.ok) {
    if (action!=='session'&&[401,403,409].includes(response.status)) window.dispatchEvent(new Event('dental:check-access'))
    throw Object.assign(new Error(result.error ?? 'Запрос не выполнен.'), {
      status: response.status, clinicMatches: result.clinic_matches, invoiceState:result.invoice_state,
    })
  }
  return result
}

// Disabled dependencies (e.g. no clinic selected) need no placeholder session request.
const emptyQuery={data:{},refresh:()=>{}}
// Only list reads opt in. Never replay a mutation or a request for a quote on focus.
export function useRegisterQuery(action,params={},pollMs=30000,bodyCsrf=null,paused=false) {
  const hold=useRef({paused})
  useEffect(()=>{
    hold.current.paused=paused
    if (!paused) hold.current.resume?.()
  },[paused])
  return useQuery(action,params,pollMs,bodyCsrf,hold)
}

export function useQuery(action, params = {}, pollMs = 0, bodyCsrf = null, register = null) {
  const key = JSON.stringify(params)
  const [version, setVersion] = useState(0)
  const [result, setResult] = useState({ loading: true })
  useEffect(() => {
    if (action===null) {
      setResult(current=>current.loading?current:{loading:true})
      return
    }
    const controller = new AbortController()
    let timer,loading=false,stopped=false,lastRead=0
    setResult(current=>current.loading?current:{ loading: true })
    function blocked() {
      return document.visibilityState!=='visible'||register&&(register.current.paused||
        document.querySelector('[role="dialog"][data-state="open"],[role="menu"][data-state="open"],[role="listbox"]')||
        document.activeElement?.matches('textarea,[contenteditable=true],input:not([type=search])'))
    }
    function schedule() {
      clearTimeout(timer)
      if (pollMs&&!stopped&&!controller.signal.aborted) timer=setTimeout(check,pollMs)
    }
    function check() {
      if (loading||stopped||controller.signal.aborted) return
      if (blocked()) return schedule()
      load(true)
    }
    async function load(background=false) {
      loading=true
      clearTimeout(timer)
      try {
        const data=bodyCsrf
          ? await api(action, {}, { signal:controller.signal, data:JSON.parse(key), csrf:bodyCsrf })
          : await api(action, JSON.parse(key), { signal: controller.signal })
        if (!controller.signal.aborted&&!(background&&register&&blocked())) setResult({ data, dataKey: key })
      } catch (error) {
        if (controller.signal.aborted) return
        stopped=[401,403].includes(error.status)
        const transient=!error.status||error.status>=500
        setResult(previous=>register&&background&&transient&&previous.dataKey===key?
          {...previous,stale:true}:{ error:error.message, expired:error.status===401, status:error.status })
      } finally {
        loading=false
        lastRead=Date.now()
        schedule()
      }
    }
    load()
    if (register&&pollMs) {
      // A paused tab may have missed a poll. Revalidate it without clearing its rows.
      register.current.resume=()=>{if (Date.now()-lastRead>=pollMs) check()}
      document.addEventListener('visibilitychange',check)
      window.addEventListener('online',check)
    }
    return () => {
      controller.abort()
      clearTimeout(timer)
      if (register) delete register.current.resume
      document.removeEventListener('visibilitychange',check)
      window.removeEventListener('online',check)
    }
  }, [action, key, version, pollMs, bodyCsrf,register])
  if (action===null) return emptyQuery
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
