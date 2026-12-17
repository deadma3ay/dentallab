import { useId, useLayoutEffect, useRef, useState } from 'react'
import { Clock3 } from 'lucide-react'
import { Button } from './button'
import { Input } from './input'
import { Popover, PopoverAnchor, PopoverContent } from './popover'
import { cn } from '@/lib/utils'

const clock = /^(?:[01]\d|2[0-3]):[0-5]\d$/
const options = count => Array.from({length:count}, (_, index) => String(index).padStart(2, '0'))
const hours = options(24)
const minutes = options(60)

function TimeColumn({label, values, value, onPick}) {
  const list = useRef(null)
  useLayoutEffect(() => {
    const active = list.current?.querySelector('[aria-selected="true"]')
    if (active) list.current.scrollTop = Math.max(0, active.offsetTop - list.current.clientHeight / 2 + active.offsetHeight / 2)
  }, [])
  return <div className="min-w-0">
    <div className="mb-1 text-center text-xs font-medium text-muted-foreground">{label}</div>
    <div ref={list} role="listbox" aria-label={label} className="relative grid max-h-40 min-h-0 gap-0.5 overflow-auto overscroll-contain px-1"
      onKeyDown={event => {
        const index = values.indexOf(event.target.dataset.timeOption)
        const next = {ArrowUp:index-1, ArrowDown:index+1, Home:0, End:values.length-1}[event.key]
        if (next === undefined) return
        event.preventDefault()
        const option = list.current.children[Math.max(0, Math.min(values.length-1, next))]
        onPick(option.dataset.timeOption)
        option.focus()
      }}>
      {values.map(option => <Button key={option} type="button" role="option" data-time-option={option}
        aria-selected={value===option} tabIndex={value===option?0:-1}
        variant={value===option?'default':'ghost'} className="h-8 shadow-none"
        onClick={() => onPick(option)}>{option}</Button>)}
    </div>
  </div>
}

function TimePicker({value, choose}) {
  const [hour, setHour] = useState(value?.slice(0,2)||'00')
  const [minute, setMinute] = useState(value?.slice(3,5)||'00')
  return <>
    <div className="grid grid-cols-2 gap-2">
      <TimeColumn label="Часы" values={hours} value={hour} onPick={setHour}/>
      <TimeColumn label="Минуты" values={minutes} value={minute} onPick={setMinute}/>
    </div>
    <div className="mt-2 flex justify-between gap-2 border-t pt-2">
      <Button type="button" size="sm" variant="ghost" onClick={()=>choose('')}>Очистить</Button>
      <Button type="button" size="sm" onClick={()=>choose(hour+':'+minute)}>Выбрать</Button>
    </div>
  </>
}

export function TimeField({type, id, name, value, defaultValue='', onChange, disabled, readOnly, className, ...props}) {
  const [local, setLocal] = useState(defaultValue)
  const current = value ?? local
  const [draft, setDraft] = useState(null)
  const [open, setOpen] = useState(false)
  const [touched, setTouched] = useState(false)
  const anchor = useRef(null)
  const input = useRef(null)
  const popup = useRef(null)
  const labelId = useId()
  const effectiveOpen = open && !disabled && !readOnly
  const text = draft?.base===current ? draft.text : current
  const parsed = clock.test(text) ? text : ''
  const error = !!text && !parsed
  useLayoutEffect(() => {
    input.current.setCustomValidity(error?'Введите время в формате ЧЧ:ММ.':'')
  }, [error])
  useLayoutEffect(() => {
    const form = input.current.form
    function reset() { setLocal(defaultValue); setDraft(null); setOpen(false); setTouched(false) }
    form?.addEventListener('reset', reset)
    return () => form?.removeEventListener('reset', reset)
  }, [defaultValue])
  function emit(next) {
    if (value==null) setLocal(next)
    if (next!==current) onChange?.({target:{name,value:next}})
  }
  function edit(raw) {
    const digits = raw.replace(/\D/g,'')
    const next = /^\d{0,4}$/.test(digits)&&/^[\d:]*$/.test(raw)&&digits.length>2 ? digits.slice(0,2)+':'+digits.slice(2) : raw
    const valid = clock.test(next) ? next : ''
    setDraft({base:valid,text:next})
    setTouched(false)
    emit(valid)
  }
  function pick(next) {
    setOpen(false)
    setDraft(null)
    setTouched(false)
    emit(next)
    input.current?.focus({preventScroll:true})
  }
  return <Popover open={effectiveOpen} onOpenChange={setOpen}>
    <PopoverAnchor asChild>
      <div ref={anchor} className="relative min-w-0">
        {name&&<input name={name} type="hidden" form={props.form} disabled={disabled} value={parsed}/>}
        <Input {...props} id={id} ref={input} type="text" inputMode="numeric" autoComplete="off" disabled={disabled}
          readOnly={readOnly} placeholder="чч:мм" value={text} className={cn('pr-10 tabular-nums',className)}
          aria-invalid={touched&&error} aria-describedby={cn(props['aria-describedby'],touched&&error&&labelId)||undefined}
          onBlur={()=>setTouched(true)} onChange={event=>edit(event.target.value)}
          onKeyDown={event=>{
            if (event.key!=='ArrowDown'||readOnly) return
            event.preventDefault()
            setOpen(true)
            requestAnimationFrame(()=>popup.current?.querySelector('[aria-selected="true"]')?.focus({preventScroll:true}))
          }}/>
        <button type="button" aria-label="Выбрать время" aria-haspopup="dialog" aria-expanded={effectiveOpen} disabled={disabled||readOnly}
          className="absolute inset-y-0 right-0 grid w-10 place-items-center rounded-r-md text-muted-foreground hover:text-primary focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
          onClick={()=>setOpen(!open)}><Clock3 className="size-4" aria-hidden="true"/></button>
      </div>
    </PopoverAnchor>
    {touched&&error&&<p id={labelId} className="text-xs text-destructive">Введите время в формате ЧЧ:ММ.</p>}
    <PopoverContent ref={popup} align="start" collisionPadding={8} aria-label="Выбор времени"
      onInteractOutside={event=>{if(anchor.current?.contains(event.target))event.preventDefault()}}
      onOpenAutoFocus={event=>{event.preventDefault();popup.current?.querySelector('[aria-selected="true"]')?.focus({preventScroll:true})}}
      onCloseAutoFocus={event=>event.preventDefault()}
      onEscapeKeyDown={()=>input.current?.focus({preventScroll:true})}
      className="max-h-[var(--radix-popover-content-available-height)] w-[min(220px,calc(100vw-16px))] overflow-auto rounded-xl p-2.5">
      <TimePicker value={parsed} choose={pick}/>
    </PopoverContent>
  </Popover>
}
