import { useEffect, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { api } from './api'
import { Problem, date, statusLabels } from './ui'

export function useClinicReference(clinic,initial,{office=false,enabled=true}={}) {
  const [reference,setReference]=useState(initial||'')
  const [reply,setReply]=useState(null)
  const [approved,approve]=useState(null)
  const [version,refresh]=useState(0)
  const input=useRef(null)
  const value=reference.trim()
  const lookup=enabled&&!!clinic&&!!value
  const key=JSON.stringify([clinic,value,version,office])
  const result=lookup&&reply?.key===key?reply.data:null
  const confirmed=!!result?.confirmation&&approved===result
  useEffect(()=>{
    if (!lookup) return
    const controller=new AbortController()
    const {signal}=controller
    const timer=setTimeout(async()=>{
      try {
        const data=await api(office?'order-reference':'journal-reference',{clinic,reference:value},{signal})
        if (!signal.aborted) setReply({key,data})
      } catch (error) {
        if (!signal.aborted) setReply({key,data:{error:error.message}})
      }
    },220)
    return ()=>{clearTimeout(timer);controller.abort()}
  },[lookup,key,clinic,value,office])
  function reset() {
    setReply(null)
    approve(null)
    refresh(n=>n+1)
  }
  function focus() {
    const details=input.current?.closest('details')
    if (details) details.open=true
    input.current?.scrollIntoView({block:'center'})
    input.current?.focus({preventScroll:true})
  }
  return {input,reference,result,office,confirmed,confirm:on=>approve(on?result:null),lookup,focus,
    change:next=>{setReference(next);reset()},
    retry:()=>{reset();requestAnimationFrame(focus)},
    ready:!enabled||!value||!!result?.matches&&(!result.matches.length||confirmed),
    payload:{reference,reference_confirmation:confirmed?result.confirmation:null}}
}

function workSummary(items) {
  const groups=new Map()
  for (const {name,teeth,shade} of items||[]) {
    const key=JSON.stringify([name,shade])
    if (!groups.has(key)) groups.set(key,{name,shade,positions:[]})
    if (teeth) groups.get(key).positions.push(teeth)
  }
  return Array.from(groups.values(),g=>[g.name,g.positions.join(', '),g.shade].filter(Boolean).join(' · ')).join(' / ')
}

export function ReferenceField({check}) {
  const {input,reference,change,result,confirmed,confirm,retry,office,lookup}=check
  return <div className="min-w-0 space-y-2">
    <div className="field sm:max-w-sm">
      <Label htmlFor="clinic-reference">Номер работы в клинике</Label>
      <Input id="clinic-reference" ref={input} name={office?'case_code':undefined} value={reference} autoComplete="off" maxLength={80}
        placeholder="Если есть · без ФИО пациента" onChange={event=>change(event.target.value)} />
    </div>
    <div className="text-sm" aria-live="polite">
      {lookup&&!result&&<p className="text-muted-foreground">Проверяем номер…</p>}
      {result?.error&&<><Problem>{result.error}</Problem><Button variant="outline" type="button" onClick={retry}>Повторить проверку</Button></>}
      {!!result?.matches?.length&&<div className="space-y-3 rounded-lg border bg-muted/40 p-3 [overflow-wrap:anywhere]">
        <p className="font-medium">В этой клинике уже есть наряд с таким номером</p>
        {result.matches.length===10&&<p className="text-muted-foreground">Показаны 10 последних нарядов</p>}
        <ul className="divide-y">{result.matches.map(row=><li key={row.id} className="space-y-1 py-2">
          <div className="flex flex-wrap items-baseline justify-between gap-x-2">
            <a className="font-semibold text-primary hover:underline" href={(office?'#/orders/':'#/journal/')+row.id} target="_blank" rel="noopener">Открыть наряд № {row.number}</a>
            <span className="text-muted-foreground">{statusLabels[row.status]}</span>
          </div>
          <p>{workSummary(row.items)}</p>
          <p className="text-muted-foreground">{[row.doctor,'срок '+date(row.due_on)].filter(Boolean).join(' · ')}</p>
        </li>)}</ul>
        <Label className="flex min-h-11 cursor-pointer items-center gap-2 leading-5"><Checkbox checked={confirmed} onCheckedChange={v=>confirm(v===true)} />
          Это другая работа с тем же номером</Label>
      </div>}
    </div>
  </div>
}
