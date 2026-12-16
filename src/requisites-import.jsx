import { useId, useRef, useState } from 'react'
import { ScanText } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { FilePicker } from '@/components/ui/file-picker'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { DeleteButton, Problem } from './ui'
import { extractRequisites } from './requisites'

export function RequisitesImport({ onReview }) {
  const inputId=useId()
  const textId=useId()
  const input=useRef(null)
  const [value,setValue]=useState('')
  const [file,setFile]=useState(null)
  const [busy,setBusy]=useState(false)
  const [progress,setProgress]=useState(null)
  const [error,setError]=useState('')

  function choose(candidate) {
    setError('')
    if (!candidate) {setFile(null);return}
    if (!/\.(png|jpe?g|txt|csv)$/i.test(candidate.name) || candidate.size>5*1024*1024) {
      setError('Выберите PNG, JPG, TXT или CSV размером до 5 МБ.')
      setFile(null)
      return
    }
    setFile(candidate)
  }

  async function extract() {
    if (!file && !value.trim()) return
    setBusy(true)
    setProgress(null)
    setError('')
    let worker
    try {
      let raw=value
      if (file && /\.(txt|csv)$/i.test(file.name)) {
        const bytes=await file.arrayBuffer()
        try { raw=new TextDecoder('utf-8',{fatal:true}).decode(bytes) }
        catch { raw=new TextDecoder('windows-1251').decode(bytes) }
      } else if (file) {
        const bitmap=await createImageBitmap(file)
        const tooLarge=bitmap.width*bitmap.height>16_000_000
        bitmap.close()
        if (tooLarge) throw new Error('Изображение слишком большое. Используйте до 16 мегапикселей.')
        const {createWorker}=await import('tesseract.js')
        worker=await createWorker(['rus','eng'],1,{
          workerPath:'/ocr/worker.min.js',corePath:'/ocr',langPath:'/ocr/lang',workerBlobURL:false,
          logger:update=>{if(update.status==='recognizing text')setProgress(Math.round(update.progress*100))},
        })
        const result=await worker.recognize(file)
        raw=result.data.text
      }
      const values=extractRequisites(raw.slice(0,20000))
      if (!Object.values(values).some(Boolean)) throw new Error('Реквизиты не найдены. Проверьте текст или возьмите более чёткое изображение.')
      onReview(values)
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Не удалось прочитать реквизиты.')
    } finally {
      if (worker) await worker.terminate()
      setBusy(false)
    }
  }

  return <div className="space-y-4 pt-3">
    <div className="field">
      <Label htmlFor={textId}>Текст реквизитов</Label>
      <Textarea id={textId} value={value} onChange={event=>setValue(event.target.value)} maxLength={20000}
        onPaste={event=>{
          const image=Array.from(event.clipboardData.files).find(item=>['image/png','image/jpeg'].includes(item.type))
          if (image) { event.preventDefault(); choose(new File([image],image.type==='image/png'?'Скриншот.png':'Скриншот.jpg',{type:image.type})) }
        }}
        placeholder="Вставьте наименование, ИНН и адрес" rows={4} disabled={busy}/>
    </div>
    <div className="min-w-0 space-y-2">
      <FilePicker id={inputId} ref={input} accept=".png,.jpg,.jpeg,.txt,.csv" disabled={busy}
        aria-label="Выбрать файл с реквизитами" aria-describedby={inputId+'-chosen'} hint="PNG, JPG, TXT или CSV до 5 МБ"
        onChange={event=>{choose(event.target.files[0]);event.target.value=''}} />
      <div className="flex flex-wrap items-center gap-2 text-sm">
        <span id={inputId+'-chosen'} aria-live="polite" className="min-w-0 [overflow-wrap:anywhere]">{file?.name}</span>
        {file&&<DeleteButton disabled={busy} onClick={()=>{choose(null);input.current?.focus()}}>Убрать файл</DeleteButton>}
      </div>
    </div>
    <Problem>{error}</Problem>
    <Button type="button" disabled={busy||(!file&&!value.trim())} onClick={extract}>
      <ScanText />{busy?(progress===null?'Читаю реквизиты…':'Распознаю · '+progress+'%'):'Заполнить форму'}
    </Button>
  </div>
}
