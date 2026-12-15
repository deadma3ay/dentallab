import { useEffect, useImperativeHandle, useLayoutEffect, useRef, useState } from 'react'
import { Paperclip, X } from 'lucide-react'
import { Button } from './button'

function selection(input) {
  return Array.from(input?.files||[],file=>file.name)
}

export function FilePicker({ref, id, accept='', multiple, disabled, onChange, clearable, ...props}) {
  const input=useRef(null)
  const [names,setNames]=useState([])
  const photo=accept.startsWith('image/')
  const label=photo?'Прикрепить фото':multiple?'Выбрать файлы':'Выбрать файл'
  const caption=names.length<2?names[0]:photo?'Фото · '+names.length:'Файлов · '+names.length
  useImperativeHandle(ref,()=>input.current,[])
  // The composer clears the native control only after a confirmed send.
  useLayoutEffect(()=>{
    if (names.length&&!input.current?.files?.length) setNames([])
  })
  useEffect(()=>{
    const form=input.current?.form
    function reset() {queueMicrotask(()=>{if(input.current)setNames(selection(input.current))})}
    form?.addEventListener('reset',reset)
    return ()=>form?.removeEventListener('reset',reset)
  },[])
  function clear() {
    input.current.value=''
    input.current.dispatchEvent(new Event('change',{bubbles:true}))
    input.current.focus()
  }
  return <div className="flex min-w-0 max-w-full items-center gap-1.5" data-file-picker="">
    <Button asChild variant="outline" className="relative min-w-0 max-w-full shrink overflow-hidden focus-within:ring-2 focus-within:ring-ring has-disabled:opacity-50">
      <span>
        <Paperclip aria-hidden="true"/>
        <span className="truncate" id={id+'-selection'} aria-live="polite">{caption||label}</span>
        <input {...props} id={id} type="file" ref={input} accept={accept} multiple={multiple} disabled={disabled}
          title={names.join('\n')||label} aria-describedby={[props['aria-describedby'],id+'-selection'].filter(Boolean).join(' ')}
          className="absolute inset-0 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed"
          onChange={event=>{onChange?.(event);setNames(selection(event.target))}}/>
      </span>
    </Button>
    {clearable&&names.length>0&&<Button type="button" size="icon" variant="ghost" aria-label="Убрать выбранные фото" disabled={disabled} onClick={clear}><X/></Button>}
  </div>
}
