import { useId, useLayoutEffect, useRef, useState } from 'react'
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
  // Column pairs follow the same tooth on the opposite jaw at every width.
  const col=index%16
  const destination={
    ArrowLeft:index-(col>0?1:0),ArrowRight:index+(col<15?1:0),
    ArrowUp:index-16,ArrowDown:index+16,Home:index-col,End:index-col+15,
  }[key]
  buttons[destination]?.focus()
}

// Occlusal outlines, from the midline to the molars. Mirror the outlines,
// never the FDI labels. The entire square around each tooth is clickable.
const contours=[
  'M4 13Q5 7 20 7T36 13Q36 28 26 31Q20 34 14 31Q4 28 4 13Z',
  'M6 13Q6 7 20 7T34 13Q35 28 25 31Q20 34 14 31Q5 27 6 13Z',
  'M4 17Q4 10 17 5Q21 3 25 6L33 12Q38 16 34 27Q32 33 21 35Q13 35 7 29Q3 25 4 17Z',
  'M5 11Q10 1 20 5Q31 3 35 14Q38 25 31 32Q26 38 19 35Q11 38 6 30Q1 20 5 11Z',
  'M3 12Q6 1 15 3Q19 5 24 3Q33 1 36 11Q39 17 36 22Q39 29 32 35Q28 39 21 36Q16 35 12 37Q3 36 3 26Q1 20 3 12Z'
]

function positions(width,touch) {
  // On a phone the arch is deeper. Once horizontal space runs out,
  // keep one full touch target between the centres along the side.
  const across=Math.max(1,Math.min(8,Math.floor(width/(touch?90:78))))
  const box=touch?44:Math.min(44,Math.floor(width/(2*across))-2)
  const step=Math.min(across<8?46:51,width/(2*across))
  const bend=across===8?Math.max(42,Math.min(84,(width-660)/3+44)):Math.min(60,16*(across-1))
  const depth=bend+(8-across)*47
  const height=2*(depth+box)+10
  const half=width/2
  function tooth(n,lower) {
    const i=Number(n[1])
    const side=n[0]==='1'||n[0]==='4'?-1:1
    const front=Math.min(across,i)
    const x=(front-.5)*step+(i-front)*(half-box/2-(across-.5)*step)/(9-across)
    const y=box/2+bend*((front-1)/Math.max(1,across-1))**1.75+(i-front)*47
    return {left:half+side*x-box/2,top:(lower?height-y:y)-box/2,
      width:box,height:box,'--jaw':lower?-1:1,'--turn':(lower?-1:1)*side*(i>across?75:Math.min(40,(i-1)*5))+'deg'}
  }
  return {height,tooth}
}

export function ToothGrid({teeth,toggle,disabled=false}) {
  const [active,setActive]=useState(null)
  const current=active||teeth[0]||'11'
  const hint=useId()
  const ref=useRef(null)
  const [layout,setLayout]=useState(()=>positions(640,false))
  useLayoutEffect(()=>{
    const grid=ref.current
    const touch=window.matchMedia('(max-width: 1024px), (pointer: coarse)')
    function measure() {
      if (grid.clientWidth) setLayout(positions(grid.clientWidth,touch.matches))
    }
    const observer=new ResizeObserver(measure)
    observer.observe(grid)
    touch.addEventListener('change',measure)
    measure()
    return ()=>{ observer.disconnect(); touch.removeEventListener('change',measure) }
  },[])
  return <div ref={ref} className="fdi-grid" style={{height:layout.height}} role="group" aria-label="Зубная формула" aria-describedby={hint} onKeyDown={moveFocus}>
    <span id={hint} className="sr-only">Вид спереди. Стрелки вправо и влево вдоль дуги, вверх и вниз между челюстями. Пробел для выбора или снятия отметки.</span>
    <div className="fdi-centre" aria-hidden="true">
      <span>Верхняя челюсть</span>
      <span className="fdi-sides"><span>Справа у пациента</span><span>Слева у пациента</span></span>
      <span>Нижняя челюсть</span>
    </div>
    {arches.map((arch,index)=><div key={arch} role="group" aria-label={index?'Нижняя челюсть':'Верхняя челюсть'}>
      {arch.split(' ').map(n=>{
        const i=Number(n[1])
        return <Button type="button" className="fdi-tooth" key={n} style={layout.tooth(n,index)}
          title={(index?'Нижняя':'Верхняя')+' челюсть · '+(n[0]==='1'||n[0]==='4'?'справа':'слева')+' у пациента · зуб '+n}
          disabled={disabled} tabIndex={current===n?0:-1} onFocus={()=>setActive(n)} aria-pressed={teeth.includes(n)}
          variant="ghost" onClick={()=>toggle(n)}>
          <svg aria-hidden="true" focusable="false" viewBox="0 0 40 40">
            <path d={contours[i<4?i-1:i<6?3:4]}/>
          </svg>
          <span>{n}</span>
        </Button>
      })}
    </div>)}
  </div>
}
