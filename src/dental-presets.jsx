import { useEffect, useId, useRef, useState } from 'react'
import { ChevronDown, Check } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { useQuery } from './api'

const materials=['Диоксид циркония','Дисиликат лития','Керамика','Металлокерамика','Композит','Кобальт-хром','Титан','ПММА','Фотополимер','Воск']
const shades=['A1','A2','A3','A3.5','A4','B1','B2','B3','B4','C1','C2','C3','C4','D2','D3','D4','BL1','BL2','BL3','BL4']

function MaterialList({value,pick}) {
  const catalog=useQuery('catalog',{materials:1})
  const [query,search]=useState('')
  const entries=[...new Set([...(catalog.data?.materials||[]),...materials])]
    .filter(option=>option.toLowerCase().includes(query.trim().toLowerCase()))
  return <>
    <Input className="shrink-0" aria-label="Поиск материала" placeholder="Найти материал" value={query} onChange={event=>search(event.target.value)}
      onKeyDown={event=>{if(event.key==='Enter'){event.preventDefault();if(entries.length===1)pick(entries[0])}}}/>
    <div className="mt-2 grid min-h-24 max-h-60 overflow-y-auto">
      {entries.map(option=><Button key={option} size="sm" type="button" className="h-auto min-h-9 justify-between whitespace-normal text-left [overflow-wrap:anywhere] max-lg:min-h-11"
        variant={value===option?'secondary':'ghost'} onClick={()=>pick(option)}>
        {option}{value===option&&<Check/>}
      </Button>)}
      {!entries.length&&<p className="p-2 text-sm text-muted-foreground">Введите своё название в поле «Материал».</p>}
    </div>
    {catalog.error&&<p className="text-xs text-muted-foreground">Не удалось загрузить названия из прайса. Показаны стандартные варианты.</p>}
  </>
}

// The text input remains the actual form field. Choosing a preset and typing
// a custom lab code use the same path for validation and draft storage.
export function PresetField({shade=false,value,defaultValue='',onValueChange,readOnly=false,...props}) {
  const id=useId()
  const ref=useRef(null)
  const [local,setLocal]=useState(defaultValue||'')
  const [open,setOpen]=useState(false)
  // If the screen shrinks while the list is open, its anchor can end up
  // outside the viewport. Keep it visible so Radix can place the actions.
  useEffect(()=>{
    if (!open) return
    const reveal=()=>ref.current?.scrollIntoView({block:'nearest',inline:'nearest'})
    window.addEventListener('resize',reveal)
    return ()=>window.removeEventListener('resize',reveal)
  },[open])
  const current=value??local
  const label=shade?'Оттенок':'Материал'
  const change=next=>onValueChange?onValueChange(next):setLocal(next)
  function pick(next) {
    change(next)
    setOpen(false)
  }
  return <div className="field">
    <Label htmlFor={id}>{label}</Label>
    <div className="relative min-w-0">
      <Input {...props} id={id} ref={ref} value={current} maxLength={shade?40:80} readOnly={readOnly}
        placeholder={readOnly?undefined:'Выбрать'} autoComplete="off"
        className={readOnly?'bg-muted/50':'pr-11'} onChange={event=>change(event.target.value)}
        onKeyDown={event=>{if (!readOnly&&event.key==='ArrowDown'){event.preventDefault();setOpen(true)}}}/>
      {!readOnly&&<Popover open={open} onOpenChange={setOpen}>
        <PopoverTrigger asChild>
          <Button type="button" variant="ghost" size="icon" className="absolute inset-y-0 right-0 h-full text-muted-foreground" aria-label={shade?'Выбрать оттенок':'Выбрать материал'}>
            <ChevronDown/>
          </Button>
        </PopoverTrigger>
        <PopoverContent align="end" className="flex max-h-[var(--radix-popover-content-available-height)] flex-col w-[min(320px,calc(100vw-24px))] overflow-auto p-3"
          aria-label={shade?'Оттенки':'Материалы'} onCloseAutoFocus={event=>{event.preventDefault();ref.current?.focus({preventScroll:true})}}>
          {shade?<div className="grid grid-cols-5 gap-2">
            {shades.map(option=><Button key={option} type="button" variant={current===option?'default':'outline'}
              className="px-1 max-lg:min-h-11" aria-pressed={current===option} onClick={()=>pick(option)}>{option}</Button>)}
          </div>:<MaterialList value={current} pick={pick}/>}
          <div className="mt-2 flex shrink-0 justify-between border-t pt-2">
            <Button type="button" variant="ghost" size="sm" onClick={()=>{setOpen(false);ref.current?.select()}}>Ввести своё</Button>
            {current&&<Button type="button" variant="ghost" size="sm" onClick={()=>pick('')}>Очистить</Button>}
          </div>
        </PopoverContent>
      </Popover>}
    </div>
  </div>
}
