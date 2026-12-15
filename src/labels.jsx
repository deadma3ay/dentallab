import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { Printer, ScanLine } from 'lucide-react'
import { QRCodeSVG } from 'qrcode.react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Field, Problem } from './ui'

const validTag=/^(?:DL-[A-F0-9]{12}(?:-I[1-9][0-9]{0,18})?|DLP-[A-F0-9]{32})$/
export const placeTag=id=>'DLP-'+id.replaceAll('-','').toUpperCase()
export const isTag=value=>validTag.test(value)
export const isLotTag=value=>/^DLL-[1-9][0-9]{0,18}$/.test(value)
export const lotTag=id=>'DLL-'+id
export function LabelCode({value,size=104}) {
  if (!isTag(value)&&!isLotTag(value)) return null
  return <QRCodeSVG value={value} level="M" marginSize={4} size={size} title={'Бирка '+value} />
}

function TagBody({code,title,subtitle}) {
  return <>
    <LabelCode value={code} />
    <span className="min-w-0 space-y-1">
      <strong className="block leading-5">{title}</strong>
      <span className="block break-words leading-5">{subtitle}</span>
      <span className="block break-all font-mono text-xs leading-4">{code}</span>
    </span>
  </>
}

export function PrintLabels({labels,title='Бирки'}) {
  const [open,setOpen]=useState(false)
  const [omit,setOmit]=useState([])
  const selected=labels.filter(l=>!omit.includes(l.code))
  const count=selected.length
  if (!labels.length) return null
  return <Dialog open={open} onOpenChange={v=>{setOpen(v);setOmit([])}}>
    <DialogTrigger asChild><Button type="button" size="sm" className="max-lg:min-h-11" variant="outline"><Printer />{title}</Button></DialogTrigger>
    <DialogContent className="tag-print flex max-h-[90dvh] flex-col overflow-hidden">
      <DialogHeader className="no-print"><DialogTitle>Печать бирок</DialogTitle>
        <DialogDescription>Отметьте нужные бирки. При повторной печати коды сохраняются.</DialogDescription>
        {labels.length>2&&<Button type="button" variant="link" className="h-auto self-start px-0 max-lg:min-h-11"
          onClick={()=>setOmit(count===labels.length?labels.map(l=>l.code):[])}>
          {count===labels.length?'Снять все отметки':'Выбрать все'}
        </Button>}
      </DialogHeader>
      <div className="tag-list min-h-0 space-y-3 overflow-y-auto overscroll-contain p-1">
        {labels.map(({code,title,subtitle})=><Label key={code} data-included={!omit.includes(code)}
          className="tag-sheet flex cursor-pointer items-center gap-2 rounded-lg border bg-white p-2 text-sm text-black">
          <Checkbox className="no-print" aria-label={[title,subtitle].filter(Boolean).join(' · ')} checked={!omit.includes(code)}
            onCheckedChange={v=>setOmit(v?omit.filter(x=>x!==code):[...omit,code])} />
          <TagBody code={code} title={title} subtitle={subtitle} />
        </Label>)}
      </div>
      <DialogFooter className="no-print shrink-0 sm:flex-wrap max-lg:[&_button]:min-h-11">
        <Button type="button" variant="outline" onClick={()=>setOpen(false)}>Закрыть</Button>
        <Button type="button" onClick={()=>window.print()} disabled={!count}><Printer />Печать · {count}</Button>
      </DialogFooter>
    </DialogContent>
    {open&&createPortal(<div className="tag-page" aria-hidden="true">
      {selected.map(label=><div key={label.code} className="tag-sheet flex items-center gap-2 rounded-lg border text-sm text-black">
        <TagBody {...label} />
      </div>)}
    </div>,document.body)}
  </Dialog>
}

export function OrderLabels({order}) {
  if (!isTag(order.label_code)||order.status==='canceled') return null
  const title='Наряд № '+order.number
  const labels=[{code:order.label_code,title,subtitle:'Весь наряд'}]
  for (const item of order.items) if (!item.canceled_at&&isTag(item.item_tag)) labels.push({
    code:item.item_tag,title,subtitle:[item.name,item.teeth,item.shade].filter(Boolean).join(' · ')
  })
  const card=order.office_samples||order
  for (const place of card.samples||[]) {
    if (place.withdrawn_at||place.replaced||place.only_canceled||place.decision==='rejected'||
        place.status==='canceled'||place.return_request) continue
    const works=card.items.filter(i=>!i.canceled_at&&i.sample_ids?.split(',').includes(place.id))
    if (!works.length) continue
    const teeth=[...new Set(works.map(i=>i.teeth).filter(Boolean))].join(', ')
    labels.push({code:placeTag(place.id),title,subtitle:['Слепки и модели · место '+place.number,teeth].filter(Boolean).join(' · ')})
  }
  return <PrintLabels labels={labels} />
}

async function decode(source,width,height) {
  if (!width||!height) return null
  const scale=Math.min(1,1280/Math.max(width,height))
  const canvas=document.createElement('canvas')
  canvas.width=Math.round(width*scale)
  canvas.height=Math.round(height*scale)
  const ctx=canvas.getContext('2d',{willReadFrequently:true})
  ctx.drawImage(source,0,0,canvas.width,canvas.height)
  const {data}=ctx.getImageData(0,0,canvas.width,canvas.height)
  const {default:jsQR}=await import('jsqr')
  return jsQR(data,canvas.width,canvas.height,{inversionAttempts:'dontInvert'})?.data
}

function Camera({accept,validate}) {
  const video=useRef(null)
  const [error,setError]=useState('')
  const [reading,setReading]=useState(false)
  const busy=useRef(false)
  const alive=useRef(true)
  useEffect(()=>{
    const player=video.current
    let stopped=false,stream,timer
    alive.current=true
    const release=()=>stream?.getTracks().forEach(t=>t.stop())
    async function read() {
      if (stopped) return
      if (!busy.current && player.readyState>=2) {
        try {
          const value=await decode(player,player.videoWidth,player.videoHeight)
          if (stopped) return
          if (!busy.current && value && validate(value)) {accept(value);return}
          if (value&&!validate(value)) setError('Этот QR-код не подходит. Проверьте тип бирки.')
        } catch {setError('Не удалось прочитать изображение. Введите код вручную.');release();return}
      }
      if (!stopped) timer=setTimeout(read,300)
    }
    async function start() {
      try {
        stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}},audio:false})
        if (stopped) {release();return}
        player.srcObject=stream
        await player.play()
        read()
      } catch {
        release()
        if (!stopped) setError('Камера недоступна. Выберите фото бирки или введите код вручную.')
      }
    }
    start()
    return ()=>{alive.current=false;stopped=true;clearTimeout(timer);release();player.srcObject=null}
  },[])
  async function photo(event) {
    const file=event.target.files?.[0]
    event.target.value=''
    if (!file) return
    if (file.size>12*1024*1024) {setError('Выберите фото размером до 12 МБ.');return}
    let frame
    setReading(true)
    busy.current=true
    try {
      frame=await createImageBitmap(file)
      const value=await decode(frame,frame.width,frame.height)
      if (!alive.current) return
      if (validate(value)) accept(value)
      else setError('Бирка не распознана. Попробуйте снять один QR-код крупнее.')
    } catch {if(alive.current) setError('Не удалось открыть фото. Попробуйте PNG или JPEG.')}
    finally {frame?.close();busy.current=false;if(alive.current)setReading(false)}
  }
  return <div className="space-y-3">
    <video ref={video} autoPlay muted playsInline className="aspect-video w-full rounded-lg bg-muted object-contain" />
    <Problem>{error}</Problem>
    <Field type="file" label="Фото бирки" accept="image/png,image/jpeg,image/webp" disabled={reading} onChange={photo} />
  </div>
}

const isLegacyTag=value=>typeof value==='string'&&/^[А-ЯЁA-Z0-9][А-ЯЁA-Z0-9._/-]{0,79}$/iu.test(value)

export function ScanTag({onRead,lot=false,legacy=false,onLegacyChange,fallback='Ввести номер вручную',manualRef,compact=false}) {
  const [open,setOpen]=useState(false)
  const manual=useRef(false)
  return <Dialog open={open} onOpenChange={setOpen}>
    <DialogTrigger asChild>{compact?
      <Button size="icon" className="size-8" variant="ghost" type="button" aria-label="Найти наряд по бирке" title="Найти наряд по бирке"><ScanLine /></Button>:
      <Button variant="outline" type="button"><ScanLine />{lot?'Сканировать партию':'Сканировать'}</Button>}</DialogTrigger>
    <DialogContent className="max-h-[90dvh] overflow-y-auto" onCloseAutoFocus={event=>{
      if (manual.current&&manualRef?.current) {
        event.preventDefault()
        const group=manualRef.current.closest('details')
        if (group) group.open=true
        manualRef.current.focus()
        manualRef.current.select()
      }
      manual.current=false
    }}>
      <DialogHeader><DialogTitle>{lot?'Сканировать партию':'Сканировать бирку'}</DialogTitle>
        <DialogDescription>Наведите камеру на один QR-код. Изображение обрабатывается на устройстве. Сервер получает только код бирки.</DialogDescription>
      </DialogHeader>
      {open&&<Camera key={String(legacy)} validate={lot?isLotTag:legacy?isLegacyTag:isTag} accept={value=>{onRead(value);setOpen(false)}} />}
      {onLegacyChange&&<Label className="min-h-11 gap-2 leading-5">
        <Checkbox checked={legacy} onCheckedChange={onLegacyChange}/>Старая бирка перенесённого наряда
      </Label>}
      <DialogFooter><Button variant="outline" type="button" onClick={()=>{manual.current=true;setOpen(false)}}>{fallback}</Button></DialogFooter>
    </DialogContent>
  </Dialog>
}
