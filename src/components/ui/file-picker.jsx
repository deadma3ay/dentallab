import { useEffect, useId, useImperativeHandle, useLayoutEffect, useRef, useState } from 'react'
import { Paperclip, X } from 'lucide-react'
import { Button } from './button'

function selection(input) {
  return Array.from(input?.files||[],file=>file.name)
}

// Only handle files. A nested picker owns its drop even inside a journal form.
export function useFileDrop(receive,disabled=false) {
  const [over,setOver]=useState(false)
  const depth=useRef(0)
  function stop(event) {
    if (!event.dataTransfer.types.includes('Files')&&!event.dataTransfer.files.length) return false
    event.preventDefault()
    event.stopPropagation()
    return true
  }
  function blocked(target) {
    return disabled||target.matches(':disabled')||!!target.querySelector('input[type=file]:disabled')
  }
  function reset() { depth.current=0;setOver(false) }
  return {
    'data-dragging':over&&!disabled?'true':undefined,
    onDragEnter(event) {
      if (!stop(event)) return
      depth.current++
      setOver(!blocked(event.currentTarget))
    },
    onDragOver(event) {
      if (!stop(event)) return
      event.dataTransfer.dropEffect=blocked(event.currentTarget)?'none':'copy'
    },
    onDragLeave() {
      if (--depth.current<=0) reset()
    },
    onDrop(event) {
      reset()
      if (!stop(event)||blocked(event.currentTarget)) return
      if (event.dataTransfer.files.length) receive(event.dataTransfer.files)
    },
  }
}

function formats(accept) {
  return [...new Set(accept.split(',').map(value=>value.trim().split('/').pop().replace(/^\./,'').toUpperCase()))].join(', ')
}

function accepts(file,accept) {
  if (!accept) return true
  const name=file.name.toLowerCase()
  return accept.toLowerCase().split(',').some(value=>{
    const format=value.trim()
    if (format.startsWith('.')) return name.endsWith(format)
    if (format.endsWith('/*')) return file.type.startsWith(format.slice(0,-1))
    return file.type===format||(!file.type&&format.startsWith('image/')&&
      (format==='image/jpeg'?/\.jpe?g$/.test(name):name.endsWith('.'+format.slice(6))))
  })
}

export function FilePicker({ref,id,accept='',multiple,disabled,onChange,clearable,actionLabel,hint,onAdd,...props}) {
  const fallback=useId()
  const controlId=id??fallback
  const input=useRef(null)
  const [names,setNames]=useState([])
  const photo=accept.startsWith('image/')
  const label=actionLabel||(photo?'Прикрепите фото':multiple?'Выберите файлы':'Выберите файл')
  const [problem,setProblem]=useState('')
  const drop=useFileDrop(files=>{
    const control=input.current
    if (!multiple&&files.length>1) return setProblem('Перетащите только один файл.')
    // Scan batches report valid and invalid files separately.
    if (!onAdd&&Array.from(files).some(file=>!accepts(file,accept))) {
      return setProblem('Неподходящий формат. Выберите '+formats(accept)+'.')
    }
    // Preserve native required checks, FormData and the form's change capture.
    control.files=files
    control.dispatchEvent(new Event('change',{bubbles:true}))
  },disabled)
  const caption=names.length<2?names[0]:photo?'Фото · '+names.length:'Файлов · '+names.length
  useImperativeHandle(ref,()=>input.current,[])
  // The composer clears the native control only after a confirmed send.
  useLayoutEffect(()=>{
    if (names.length&&!input.current?.files?.length) setNames([])
  })
  useEffect(()=>{
    const form=input.current?.form
    function reset() {queueMicrotask(()=>{if(input.current){setNames(selection(input.current));setProblem('')}})}
    form?.addEventListener('reset',reset)
    return ()=>form?.removeEventListener('reset',reset)
  },[])
  function clear() {
    input.current.value=''
    input.current.dispatchEvent(new Event('change',{bubbles:true}))
    input.current.focus()
  }
  function select(event) {
    setProblem('')
    if (onAdd) {
      onAdd(event.target.files)
      event.target.value=''
    } else {
      onChange?.(event)
      setNames(selection(event.target))
    }
  }
  return <div className="min-w-0 max-w-full" data-file-picker="">
    <div className="file-zone" {...drop}>
      <div className="file-target">
        <span className="file-clip" aria-hidden="true"><Paperclip size={18}/></span>
        <div id={controlId+'-selection'} className="min-w-0" aria-live="polite">
          {caption?<span className="block truncate font-medium" title={names.join('\n')}>{caption}</span>:
            <div className="file-prompt"><span>{label}</span> <span>или перетащите {multiple?'файлы':'файл'} сюда</span></div>}
          {hint&&<p className="mt-0.5 text-xs text-muted-foreground">{hint}</p>}
        </div>
        <input {...props} id={controlId} type="file" ref={input} accept={accept} multiple={multiple} disabled={disabled}
          title={names.join('\n')||label} onChange={select}
          aria-describedby={[props['aria-describedby'],controlId+'-selection',problem&&controlId+'-error'].filter(Boolean).join(' ')}
          className="absolute inset-0 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed"/>
      </div>
      {clearable&&names.length>0&&<Button type="button" size="icon" variant="ghost" aria-label="Убрать выбранные фото" disabled={disabled} onClick={clear}><X/></Button>}
    </div>
    {problem&&<p id={controlId+'-error'} role="alert" className="mt-1 text-sm text-destructive">{problem}</p>}
  </div>
}
