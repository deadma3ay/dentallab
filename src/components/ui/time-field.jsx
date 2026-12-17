import { useId, useLayoutEffect, useRef, useState } from 'react'
import { Clock3 } from 'lucide-react'
import { Button } from './button'
import { Input } from './input'
import { Popover, PopoverAnchor, PopoverContent } from './popover'
import { cn } from '@/lib/utils'

const clock = /^(?:[01]\d|2[0-3]):[0-5]\d$/
const pad = number => String(number).padStart(2, '0')
const hours = Array.from({length:24}, (_, index) => pad(index))
const minutes = Array.from({length:12}, (_, index) => pad(index*5))

function TimeGrid({label, values, value, onPick, onConfirm=onPick}) {
  const list = useRef(null)
  return <div className="min-w-0">
    <div ref={list} role="listbox" aria-label={label} className="grid grid-cols-6 gap-1"
      onKeyDown={event => {
        const index = values.indexOf(event.target.dataset.timeOption)
        const next = {ArrowLeft:index-1, ArrowRight:index+1, ArrowUp:index-6, ArrowDown:index+6,
          Home:0, End:values.length-1}[event.key]
        if (next === undefined) return
        event.preventDefault()
        const option = list.current.children[Math.max(0, Math.min(values.length-1, next))]
        onPick(option.dataset.timeOption)
        option.focus()
      }}>
      {values.map(option => <Button key={option} type="button" role="option" data-time-option={option}
        aria-selected={value===option} tabIndex={value===option||(!values.includes(value)&&option===values[0])?0:-1}
        variant="ghost" className={cn('h-8 min-w-0 rounded-md px-0 text-xs tabular-nums shadow-none',
          value===option&&'bg-accent font-semibold text-primary')}
        onClick={() => onConfirm(option)}>{option}</Button>)}
    </div>
  </div>
}

function TimePicker({value, choose}) {
  const [hour, setHour] = useState(value?.slice(0,2)||'00')
  const [minute, setMinute] = useState(value?.slice(3,5)||'00')
  const [part, setPart] = useState('hour')
  const validMinute = /^[0-5]?\d$/.test(minute)
  return <>
    <div className="mb-2 grid grid-cols-2 gap-1 rounded-lg bg-muted p-1" role="group" aria-label="Часть времени">
      {[['hour','Часы',hour],['minute','Минуты',validMinute?pad(minute):'–']].map(([key,label,number]) =>
        <Button key={key} type="button" size="sm" variant="ghost" aria-pressed={part===key}
          className={cn('min-w-0 px-1.5',part===key&&'bg-background text-primary shadow-sm')}
          onClick={()=>setPart(key)}>{label}<span className="tabular-nums">{number}</span></Button>)}
    </div>
    <div className="min-h-35">
      {part==='hour'?<TimeGrid label="Часы" values={hours} value={hour} onPick={setHour}
        onConfirm={option=>{setHour(option);setPart('minute')}}/>:
      <div className="space-y-2">
        <TimeGrid label="Минуты" values={minutes} value={minute.length===1?pad(minute):minute} onPick={setMinute}/>
        <label className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
          Точные минуты
          <Input type="text" inputMode="numeric" autoComplete="off" maxLength={2} value={minute}
            className="h-8 w-12 px-1 text-center text-sm tabular-nums"
            aria-invalid={!validMinute}
            onChange={event=>setMinute(event.target.value.replace(/\D/g,''))}
            onBlur={()=>{if(validMinute)setMinute(pad(minute))}}/>
        </label>
      </div>}
    </div>
    <div className="mt-2 grid grid-cols-2 gap-2 border-t pt-2">
      <Button type="button" size="sm" variant="ghost" className="min-w-0 px-1.5" onClick={()=>choose('')}>Очистить</Button>
      <Button type="button" size="sm" className="min-w-0 px-1.5" disabled={!validMinute}
        onClick={()=>choose(hour+':'+pad(minute))}>Выбрать</Button>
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
      className="max-h-[var(--radix-popover-content-available-height)] w-[min(260px,calc(100vw-16px))] overflow-x-hidden overflow-y-auto overscroll-contain rounded-xl p-3">
      <TimePicker value={parsed} choose={pick}/>
    </PopoverContent>
  </Popover>
}
