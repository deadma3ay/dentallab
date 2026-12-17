import { useId, useLayoutEffect, useRef, useState } from 'react'
import { CalendarDays, ChevronLeft, ChevronRight, ChevronDown } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { TimeField } from '@/components/ui/time-field'
import { Popover, PopoverAnchor, PopoverContent } from '@/components/ui/popover'
import { cn } from '@/lib/utils'
import { labDay } from '../../lab-time'

const months = ['Январь','Февраль','Март','Апрель','Май','Июнь','Июль','Август','Сентябрь','Октябрь','Ноябрь','Декабрь']
const weekdays = ['Пн','Вт','Ср','Чт','Пт','Сб','Вс']
const fullDate = new Intl.DateTimeFormat('ru-RU',{dateStyle:'long',timeZone:'UTC'})
const pad = n => String(n).padStart(2,'0')
const stamp = date => date.toISOString().slice(0,10)
const shift = (iso,days) => stamp(new Date(Date.parse(iso+'T00:00:00Z')+days*86400000))
const inside = (value,min,max) => (!min||value>=min)&&(!max||value<=max)
const display = iso => {
  const [day,clock] = (iso||'').split('T')
  return day.split('-').reverse().join('.')+(clock?' '+clock.slice(0,5):'')
}

// Values passed to forms and APIs stay ISO calendar strings, never browser-local instants.
function parse(text,month,timed) {
  const [day,clock] = text.trim().split(/[ T]/)
  const iso=day.split('.').reverse().join('-')
  if (month) return /^\d{4}-(0[1-9]|1[0-2])$/.test(iso)?iso:''
  if (!/^\d{4}-\d{2}-\d{2}$/.test(iso)||!Number.isFinite(Date.parse(iso))||stamp(new Date(iso))!==iso) return ''
  if (timed) return /^([01]\d|2[0-3]):[0-5]\d$/.test(clock)?iso+'T'+clock:''
  return iso
}

function formatInput(text,month,timed) {
  if (/^\d{4}-\d{2}(-\d{2}([ T]\d{2}:\d{2})?)?$/.test(text)) return display(text.replace(' ','T'))
  if (/[^\d. :]/.test(text)) return text
  const digits=text.replace(/\D/g,'')
  const parts=month?[2,4]:timed?[2,2,4,2,2]:[2,2,4]
  if (digits.length>parts.reduce((a,b)=>a+b)) return text
  let offset=0
  return parts.map((size,i)=>{
    const start=offset
    offset+=size
    return digits.length>start?['','.','.',' ',':'][i]+digits.slice(start,offset):''
  }).join('')
}

function Calendar({value,monthOnly,timed,min,max,onPick}) {
  const today=labDay()
  const initial=value?.slice(0,10)||today
  const lower=min?.slice(0,7)||'0001-01'
  const upper=max?.slice(0,7)||'9999-12'
  const start=initial.slice(0,7)
  const [page,setPage]=useState(start<lower?lower:start>upper?upper:start)
  const [mode,setMode]=useState(monthOnly?'months':'days')
  const [year,month]=page.split('-').map(Number)
  const [pending,setPending]=useState(value?.slice(0,10)||'')
  const [time,setTime]=useState(value?.slice(11,16)||'')
  const selected=timed?pending:value
  const grid=useRef(null)
  const target=useRef('')
  const first=page+'-01'
  const startOffset=(new Date(first).getUTCDay()+6)%7
  const yearsStart=Math.floor(year/12)*12
  const range=mode==='years'?12:1
  const title=mode==='days'?months[month-1]+' '+year:mode==='months'?year:yearsStart+' – '+(yearsStart+11)
  const unit=mode==='days'?'месяц':mode==='months'?'год':'период'
  const inRange=iso=>inside(iso,(min||'0001-01-01').slice(0,iso.length),(max||'9999-12-31').slice(0,iso.length))
  const dayEnabled=iso=>inside(iso,min?.slice(0,10),max?.slice(0,10))
  function adjacent(dir) {
    if(mode==='days') {
      if(dir<0&&page<=lower||dir>0&&page>=upper) return ''
      return shift(first,dir<0?-1:31).slice(0,7)
    }
    const next=year+range*dir
    if(mode==='years'?(dir<0?yearsStart<=Number(lower.slice(0,4)):yearsStart+11>=Number(upper.slice(0,4))):!inRange(String(next).padStart(4,'0'))) return ''
    return String(Math.min(9999,Math.max(1,next))).padStart(4,'0')+page.slice(4)
  }
  function chooseDay(iso) {
    if (timed) setPending(iso)
    else onPick(iso)
  }
  function keyDay(e,day) {
    const delta={ArrowLeft:-1,ArrowRight:1,ArrowUp:-7,ArrowDown:7}[e.key]
    if (!delta) return
    e.preventDefault()
    const next=shift(day,delta)
    if (!dayEnabled(next)) return
    if (next.slice(0,7)===page) grid.current.querySelector('[data-day="'+next+'"]')?.focus()
    else {target.current=next; setPage(next.slice(0,7))}
  }
  useLayoutEffect(()=>{
    if (target.current) grid.current?.querySelector('[data-day="'+target.current+'"]')?.focus()
    target.current=''
  },[page])
  const cells=Array.from({length:42},(_,i)=>shift(first,i-startOffset))
  const focusDay=[selected,today,...cells].find(d=>d?.startsWith(page)&&dayEnabled(d))
  const now=monthOnly?today.slice(0,7):today
  return <>
    <div className="mb-2 flex items-center justify-between gap-1">
      <Button type="button" variant="ghost" size="icon" aria-label={'Предыдущий '+unit}
        disabled={!adjacent(-1)} onClick={()=>setPage(adjacent(-1))}><ChevronLeft/></Button>
      <Button type="button" variant="ghost" className="font-semibold" aria-live="polite"
        onClick={()=>setMode(mode==='days'?'months':mode==='months'?'years':'months')}>{title}<ChevronDown/></Button>
      <Button type="button" variant="ghost" size="icon" aria-label={'Следующий '+unit}
        disabled={!adjacent(1)} onClick={()=>setPage(adjacent(1))}><ChevronRight/></Button>
    </div>
    {mode==='days'?<div ref={grid} className="grid grid-cols-7 gap-y-1 text-center">
      {weekdays.map(d=><span className="py-1.5 text-xs font-medium text-muted-foreground" key={d}>{d}</span>)}
      {cells.slice(0,cells[35].startsWith(page)?42:35).map(day=>{
        const active=day===selected
        return <Button key={day} type="button" variant={active?'default':'ghost'} size="icon"
          className={cn('h-9 w-full font-normal shadow-none',!day.startsWith(page)&&!active&&'text-muted-foreground/60',
            day===today&&!active&&'bg-accent font-semibold text-primary',active&&'font-semibold')}
          data-day={day} tabIndex={day===focusDay?0:-1} aria-label={fullDate.format(new Date(day))}
          aria-current={day===today?'date':undefined} aria-pressed={active} disabled={!dayEnabled(day)}
          onKeyDown={e=>keyDay(e,day)} onClick={()=>chooseDay(day)}>{Number(day.slice(8))}</Button>
      })}
    </div>:<div className="grid grid-cols-3 gap-1">
      {months.map((name,i)=>{
        const years=mode==='years'
        const key=years?String(yearsStart+i).padStart(4,'0'):page.slice(0,5)+pad(i+1)
        return <Button key={key} type="button" className="h-11 px-1 text-[13px]" disabled={!inRange(key)||(years&&key.length!==4)}
          aria-pressed={!!selected?.startsWith(key)}
          variant={selected?.startsWith(key)?'default':'ghost'} onClick={()=>{
            if (!years&&monthOnly) return onPick(key)
            setPage(years?key+page.slice(4):key)
            setMode(years?'months':'days')
          }}>{years?key:name}</Button>
      })}
    </div>}
    {timed&&<div className="mt-2 flex items-center gap-2">
      <TimeField aria-label="Время готовности" value={time} onChange={e=>setTime(e.target.value)}/>
      <Button type="button" disabled={!pending||!time||!inside(pending+'T'+time,min,max)}
        onClick={()=>onPick(pending+'T'+time)}>Выбрать</Button>
    </div>}
    <div className="mt-2 flex items-center justify-between border-t pt-2">
      <Button type="button" variant="ghost" size="sm" className="text-muted-foreground" onClick={()=>onPick('')}>Очистить</Button>
      <Button type="button" variant="ghost" size="sm" className="text-primary" disabled={!inRange(now)}
        onClick={()=>{if(timed){setPage(today.slice(0,7));setMode('days')}chooseDay(now)}}>{monthOnly?'Этот месяц':'Сегодня'}</Button>
    </div>
  </>
}

export function CalendarField({id,type,value,defaultValue,name,onChange,min,max,disabled,readOnly,quickDays=false,...props}) {
  const month=type==='month'
  const timed=type==='datetime-local'
  const pattern=month?'мм.гггг':timed?'дд.мм.гггг чч:мм':'дд.мм.гггг'
  const [local,setLocal]=useState(defaultValue??'')
  const current=value??local
  const [draft,setDraft]=useState(null)
  const [open,setOpen]=useState(false)
  const [touched,setTouched]=useState(false)
  const anchor=useRef(null)
  const input=useRef(null)
  const popup=useRef(null)
  const errorId=useId()
  const text=draft?.base===current?draft.text:display(current)
  const parsed=parse(text,month,timed)
  const error=!text?'':!parsed||parsed.startsWith('0000-')?'Укажите дату в формате '+pattern:
    !inside(parsed,min,max)?(min&&parsed<min?'Не раньше '+display(min):'Не позже '+display(max)):''
  useLayoutEffect(()=>{input.current.setCustomValidity(error)},[error])
  function emit(next) {
    if (value==null) setLocal(next)
    if (next!==current) onChange?.({target:{name,value:next}})
  }
  function edit(raw) {
    const next=formatInput(raw,month,timed)
    const iso=parse(next,month,timed)
    const valid=inside(iso,min,max)&&!iso.startsWith('0000-')?iso:''
    setDraft({base:valid,text:next})
    setTouched(false)
    emit(valid)
  }
  function pick(next) {
    setOpen(false)
    setDraft(null)
    setTouched(false)
    input.current?.focus({preventScroll:true})
    emit(next)
  }
  return <Popover open={open&&!disabled&&!readOnly} onOpenChange={setOpen}>
    <PopoverAnchor asChild>
      <div className="relative min-w-0" ref={anchor}>
        {name&&<input type="hidden" name={name} disabled={disabled} value={error?'':parsed}/>}
        <Input {...props} ref={input} id={id} type="text" inputMode="numeric" autoComplete="off" disabled={disabled}
          readOnly={readOnly} placeholder={pattern} value={text} className="pr-10 proportional-nums"
          aria-haspopup="dialog" aria-expanded={open} aria-invalid={touched&&!!error} aria-describedby={touched&&error?errorId:undefined}
          onClick={()=>{if(!readOnly)setOpen(true)}} onBlur={()=>setTouched(true)}
          onChange={e=>edit(e.target.value)}
          onKeyDown={e=>{
            if (e.key==='ArrowDown'&&!readOnly) {
              e.preventDefault()
              setOpen(true)
              requestAnimationFrame(()=>{
                const menu=popup.current
                const target=menu?.querySelector('[data-day][tabindex="0"],[aria-pressed=true]')??menu?.querySelector('button:not(:disabled)')
                target?.focus({preventScroll:true})
              })
            }
            if (e.key==='Enter'&&open) {e.preventDefault();setOpen(false);setTouched(true)}
          }}/>
        <button type="button" aria-label="Открыть календарь" disabled={disabled||readOnly}
          className="absolute inset-y-0 right-0 grid w-10 place-items-center text-muted-foreground hover:text-primary disabled:opacity-50"
          onClick={()=>setOpen(!open)}><CalendarDays className="size-4"/></button>
      </div>
    </PopoverAnchor>
    {touched&&error&&<p id={errorId} className="text-xs text-destructive">{error}</p>}
    {quickDays&&type==='date'&&!readOnly&&<div className="flex flex-wrap gap-1" role="group" aria-label="Быстрый выбор срока">
      {['Сегодня','Завтра'].map((title,offset)=>{
        const day=shift(labDay(),offset)
        return <Button key={title} type="button" size="sm" variant={parsed===day?'secondary':'ghost'}
          className="min-w-0 flex-1 px-2 text-primary" aria-label={'Срок на '+title.toLowerCase()}
          disabled={disabled||!inside(day,min,max)} aria-pressed={parsed===day}
          onClick={()=>{const next=shift(labDay(),offset);if (inside(next,min,max)) pick(next)}}>{title}</Button>
      })}
    </div>}
    <PopoverContent ref={popup} align="start" sideOffset={5} collisionPadding={8} aria-label="Календарь"
      onEscapeKeyDown={()=>input.current?.focus({preventScroll:true})}
      onInteractOutside={e=>{if(anchor.current?.contains(e.target))e.preventDefault()}}
      onOpenAutoFocus={e=>e.preventDefault()} onCloseAutoFocus={e=>e.preventDefault()}
      className="max-h-[var(--radix-popover-content-available-height)] w-[min(316px,calc(100vw-16px))] overflow-auto overscroll-contain rounded-xl p-3">
      <Calendar key={current} value={current} monthOnly={month} timed={timed} min={min} max={max} onPick={pick}/>
    </PopoverContent>
  </Popover>
}
