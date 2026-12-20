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

export function QuantityMismatch({kind,quantity,selected,index,update}) {
  const left=quantity-selected
  const last=selected%10
  const teen=selected>=11&&selected<=14
  const caption=last===1&&!teen?'Указан '+selected+' зуб':'Указано '+selected+(last>=2&&last<=4&&!teen?' зуба':' зубов')
  const focusNumbers=event=>event.currentTarget.form?.elements.namedItem('teeth'+index)?.focus()
  return <div className="flex flex-wrap items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
    <span role="status">{left>0?caption+' из '+quantity:'Выбрано больше зубов, чем указано в количестве.'}</span>
    <Button type="button" className="max-lg:min-h-11" variant="outline" size="sm" onClick={focusNumbers}>
      {left>0?'Указать ещё '+left:'Проверить номера'}
    </Button>
    {(kind!=='bridge'||selected>=2)&&<Button type="button" className="max-lg:min-h-11" variant="outline" size="sm"
      onClick={()=>update({count:kind==='bridge'?'':'1',manual_count:undefined})}>
      Изменить количество на {selected}
    </Button>}
  </div>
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
  // Match keyboard navigation to actual wrapping in the current card.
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

// Incisors, canine, premolars and molars. Mirror the roots on the lower jaw.
const shapes=[
  'M6 22Q8 16 11 4Q13 -1 15 4L20 22Q22 26 21 32Q13 35 5 32Q4 26 6 22Z',
  'M7 22Q8 13 12 4Q14 1 15 5L19 22Q21 27 19 32Q13 35 7 32Q5 27 7 22Z',
  'M6 22Q9 13 11 3Q13 -1 15 3L20 22Q22 27 19 30L13 34L7 30Q4 27 6 22Z',
  'M5 21Q8 15 7 5Q8 0 11 5L13 14Q16 10 17 4Q19 1 20 5L20 20Q24 26 20 32L14 34L8 32Q2 33 5 21Z',
  'M4 20Q5 14 4 5Q4 1 7 4L12 14Q13 17 15 12L19 4Q23 1 22 6L22 20Q26 26 22 32Q18 35 13 32Q9 35 4 32Q0 26 4 20Z'
]

function ToothIcon({number,lower}) {
  const pos=Number(number[1])
  return <svg aria-hidden="true" focusable="false" viewBox="0 0 26 36" fill="none"
    stroke="currentColor" strokeWidth="1.45" strokeLinejoin="round" strokeLinecap="round">
    <g transform={lower?'translate(0 36) scale(1 -1)':undefined}>
      <path d={shapes[pos<=3?pos-1:pos<6?3:4]} fill="currentColor" fillOpacity=".08"/>
      <path d={pos>5?'M4 21Q12 18 22 21M13 32L13 28':pos>3?'M6 21Q13 19 20 21M14 33L14 30':'M7 22Q13 20 19 22'} opacity=".65"/>
    </g>
  </svg>
}

export function ToothGrid({teeth,toggle,disabled=false,conflicts=[],conflictId,focused,assigned=[],focusOnly=false}) {
  const [active,setActive]=useState(null)
  const current=active||teeth[0]||'11'
  const hint=useId()
  return <div className="fdi-grid" role="group" aria-label="Зубная формула" aria-describedby={hint} onKeyDown={moveFocus}>
    <span id={hint} className="sr-only">{focusOnly?'Стрелки для перемещения, пробел открывает работы выбранного зуба.':'Вид спереди. Стрелки для перемещения, пробел для выбора или снятия отметки.'}</span>
    {arches.map((arch,lower)=><div className="fdi-jaw" key={arch} role="group" aria-label={lower?'Нижняя челюсть':'Верхняя челюсть'}>
      {[0,8].map(side=><div className="fdi-quadrant" key={side}>
        {[side,side+4].map(start=><div className="fdi-four" key={start}>
          {arch.split(' ').slice(start,start+4).map(n=><Button type="button" className={'fdi-tooth '+(lower?'flex-col-reverse':'flex-col')} key={n}
            title={(lower?'Нижняя':'Верхняя')+' челюсть · '+(side?'слева':'справа')+' у пациента · зуб '+n}
            disabled={disabled} tabIndex={current===n?0:-1} onFocus={()=>setActive(n)} aria-pressed={focusOnly?focused===n:teeth.includes(n)}
            data-assigned={assigned.includes(n)||undefined} data-focused={focused===n||undefined}
            aria-invalid={conflicts.includes(n)||undefined} aria-describedby={conflicts.includes(n)?conflictId:undefined}
            variant={conflicts.includes(n)?'destructive':teeth.includes(n)?'default':'outline'} onClick={event=>toggle(n,event)}><ToothIcon number={n} lower={lower}/>{n}</Button>)}
        </div>)}
      </div>)}
    </div>)}
  </div>
}
