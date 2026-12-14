import { useEffect, useRef, useState } from 'react'
import { api, transferMesh } from './api'

// Files stay in this tab until the doctor submits a validated order.
// The server expires abandoned batches if the tab goes away offline.
function discard(batch) {
  if (batch?.token && !batch.registering)
    api('clinic-scan-clear',{}, {csrf:batch.csrf,data:batch.token}).catch(()=>{})
}

export function useClinicScans(csrf,mutation) {
  const [files,setFiles]=useState([])
  const [invalid,setInvalid]=useState(false)
  const [upload,setUpload]=useState(null)
  const [failed,setFailed]=useState(false)
  const [uncertain,setUncertain]=useState(null)
  const batch=useRef(null)
  const active=useRef(null)
  const mounted=useRef(true)
  useEffect(()=>{
    mounted.current=true
    return ()=>{
      mounted.current=false
      active.current?.abort()
      discard(batch.current)
    }
  },[])
  useEffect(()=>{
    if (!files.length) return
    const warn=event=>{event.preventDefault();event.returnValue=true}
    window.addEventListener('beforeunload',warn)
    return ()=>window.removeEventListener('beforeunload',warn)
  },[files.length])

  function change(next) {
    if (active.current||batch.current?.registering) return
    discard(batch.current)
    batch.current=null
    setFiles(next)
    setInvalid(false)
    setFailed(false)
    mutation.setError('')
  }

  async function submit(data,success,failure) {
    if (active.current||invalid||uncertain) return
    const {clinic,branch,doctor_id,doctor}=data
    const recipient={clinic,branch,doctor_id,doctor}
    const scope=JSON.stringify(recipient)
    if (batch.current?.scope!==scope) {
      discard(batch.current)
      batch.current={scope,csrf,requestId:crypto.randomUUID(),ids:[],keys:files.map(()=>crypto.randomUUID())}
    }
    const selection=batch.current
    const controller=new AbortController()
    const signal=controller.signal
    active.current=controller
    setFailed(false)
    mutation.setError('')
    setUpload({current:'комплект сканов',percent:0})
    try {
      selection.token??=await api('clinic-scan-prepare',{}, {
        data:{...recipient,scan_keys:selection.keys},requestId:selection.requestId,signal,csrf,
      })
      while (selection.ids.length<files.length) {
        if (signal.aborted) return
        const index=selection.ids.length
        const file=files[index]
        const current='скан '+(index+1)+' из '+files.length+' · '+file.name
        const body=new FormData()
        body.set('mesh',file)
        body.set('scan_key',selection.keys[index])
        body.set('draft_id',selection.token.draft_id)
        body.set('revision',selection.token.revision)
        const progress=percent=>{if (!signal.aborted) setUpload({current,percent})}
        progress(0)
        const result=await transferMesh(body,csrf,signal,progress,'clinic-scan-upload')
        selection.ids.push(result.id)
      }
      if (signal.aborted) return
    } catch (error) {
      if (signal.aborted) return
      const file=selection.token&&files[selection.ids.length]
      if (error.status===404) batch.current=null
      setFailed(true)
      const message=error.status?error.message:'Связь прервалась. Проверьте подключение и повторите отправку.'
      mutation.setError('Заказ не отправлен. '+(file?file.name+' — ':'')+message)
      return
    } finally {
      active.current=null
      if (mounted.current) setUpload(null)
    }
    const payload={...data,clinic_scans:{...selection.token,ids:selection.ids}}
    // Unknown commit outcome: keep the exact payload and request ID so
    // checking the result never silently creates another order.
    async function register() {
      selection.registering=true
      await mutation.send('new-order',payload,result=>{
        batch.current=null
        if (mounted.current) {
          setUncertain(null)
          setFiles([])
          success(result)
        }
      },error=>{
        if (!error.status||error.status>=500) {
          setUncertain(()=>register)
          mutation.setError('Не получили подтверждение от лаборатории. Проверьте отправку, чтобы не создать второй заказ.')
        } else {
          selection.registering=false
          setUncertain(null)
          if (error.status===404) {discard(selection);batch.current=null}
          failure(error)
        }
      })
    }
    await register()
  }

  return {files,change,submit,invalid,setInvalid,failed,uncertain,upload,
    progress:{clinic:true,pending:!!upload,...upload,
      notice:mutation.pending?'Отправляем заказ…':uncertain?'Ждём подтверждения отправки.':
        failed?'Проверьте ошибку внизу формы.':'Отправятся вместе с заказом.'}}
}
