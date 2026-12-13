import { useId, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Field } from './ui'

const arches=['18 17 16 15 14 13 12 11 21 22 23 24 25 26 27 28','48 47 46 45 44 43 42 41 31 32 33 34 35 36 37 38']

// Selection order matters for allocation and for the links to individual inputs.
// Never expand a range or guess the second digit of an unfinished number.
export function readFdi(text='',kind) {
  if (text.length>128) return {error:'Сократите список до 32 номеров FDI.'}
  const values=text.trim().split(/[\s,;]+/).filter(Boolean)
  const seen=new Set()
  for (const n of values) {
    if (/^[1-4]$/.test(n)) return {error:'Допишите вторую цифру номера FDI.'}
    if (!/^[1-4][1-8]$/.test(n)) return {error:'Укажите каждый номер FDI отдельно, например 14 15 16.'}
    if (seen.has(n)) return {error:'Зуб '+n+' выбран дважды. Уберите повтор.'}
    seen.add(n)
  }
  if (/^[,;]|[,;]\s*$|[,;]\s*[,;]/.test(text.trim())) return {error:'Проверьте пропущенный номер между разделителями.'}
  if (kind==='single'&&values.length>20) return {error:'В наряде может быть до 20 выдаваемых изделий.'}
  return {values}
}

export function FdiField({value,change,error,name,undo}) {
  const id=useId()
  function paste(event) {
    // A single-line input otherwise joins lines and can silently truncate a list.
    const input=event.currentTarget
    const pasted=event.clipboardData.getData('text')
    if (!pasted) return
    const text=pasted.replace(/\s+/g,' ')
    const next=value.slice(0,input.selectionStart)+text+value.slice(input.selectionEnd)
    if (pasted===text&&next.length<=128) return
    event.preventDefault()
    change(next.length>128?next.slice(0,128)+'…':next)
  }
  return <div className="min-w-0 space-y-1">
    <Field label="Зубы FDI" name={name} value={value} autoComplete="off" placeholder="11, 12" maxLength={128} onPaste={paste}
      aria-invalid={!!error} aria-describedby={error?id:undefined} onChange={event=>change(event.target.value)}
      onKeyDown={event=>{
        if (event.key==='Enter') event.preventDefault()
        if (event.key==='Escape'&&error&&undo) {
          event.preventDefault()
          event.stopPropagation()
          undo()
        }
      }}/>
    {error&&<div className="flex flex-wrap items-center gap-x-3 text-sm text-destructive">
      <span id={id} role="status">{error}</span>
      {undo&&<Button type="button" className="h-auto p-0" variant="link" onClick={undo}>Вернуть выбор</Button>}
    </div>}
  </div>
}

function moveFocus(event) {
  if (event.ctrlKey||event.metaKey||event.altKey||event.shiftKey) return
  const key=event.key
  if (!['ArrowLeft','ArrowRight','ArrowUp','ArrowDown','Home','End'].includes(key)) return
  const grid=event.currentTarget
  const buttons=Array.from(grid.querySelectorAll('button'))
  const index=buttons.indexOf(event.target)
  if (index<0) return
  event.preventDefault()
  // Read the rendered row, including narrow cards and enlarged text.
  const top=buttons[0].getBoundingClientRect().top
  const columns=buttons.findIndex(b=>b.getBoundingClientRect().top>top+1)
  if (columns<1) return
  const col=index%columns
  const destination={
    ArrowLeft:index-(col>0?1:0),ArrowRight:index+(col<columns-1?1:0),
    ArrowUp:index-columns,ArrowDown:index+columns,Home:index-col,End:index-col+columns-1,
  }[key]
  buttons[destination]?.focus()
}

export function ToothGrid({teeth,toggle,disabled=false}) {
  const [active,setActive]=useState(null)
  const current=active||teeth[0]||'11'
  const hint=useId()
  return <div className="fdi-grid space-y-2" role="group" aria-label="Зубная формула" aria-describedby={hint} onKeyDown={moveFocus}>
    <span id={hint} className="sr-only">Стрелки для перемещения, пробел для выбора или снятия отметки.</span>
    {arches.map((arch,index)=><div className="fdi-arch" key={arch}
      role="group" aria-label={index?'Нижняя челюсть':'Верхняя челюсть'}>
      {[0,8].map(start=><div className="fdi-quadrant" key={start}>
        {arch.split(' ').slice(start,start+8).map(n=><Button type="button" className="min-w-0 px-0" key={n}
          disabled={disabled} tabIndex={current===n?0:-1} onFocus={()=>setActive(n)} aria-pressed={teeth.includes(n)}
          variant={teeth.includes(n)?'default':'outline'} onClick={()=>toggle(n)}>{n}</Button>)}
      </div>)}
    </div>)}
  </div>
}
