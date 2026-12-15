import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { Button } from '@/components/ui/button'

// Offer plain-language choices only when a possible FDI code is entered.
// The choice is part of the query so reload, history and copied links agree.
export function OrderLookup({value,choose}) {
  const match=value.trim().match(/^(?:(№|#|наряд\s*№?|зуб\s*№?|fdi\s*№?)\s*)?([1-4][1-8])$/iu)
  if (!match) return null
  const [,prefix,n]=match
  const active=!prefix?'all':/^(зуб|fdi)/iu.test(prefix)?'tooth':'number'
  return <div role="group" aria-label="Где искать номер" className="flex flex-wrap gap-2 px-5 py-3 max-sm:px-3">
    {[['all','Везде',n],['number','Наряд № '+n,'№ '+n],['tooth','Зуб '+n,'зуб '+n]].map(([key,title,query])=>
      <Button key={key} type="button" size="sm" variant={active===key?'default':'secondary'}
        className="px-3 max-lg:min-h-11 max-sm:px-2" aria-pressed={active===key} onClick={()=>choose(query)}>{title}</Button>)}
  </div>
}

// A number on a paper order can recur in another clinic and year. Keep
// the original digits (including zeros) next to the new working number.
export function PreviousOrder({row}) {
  if (!row.legacy_number) return null
  const number=String(row.legacy_number).replace(/^№\s*/,'')
  return <span data-previous-order="" className="mt-1 block text-xs font-normal text-muted-foreground [overflow-wrap:anywhere]">
    Прежний № {number}{row.legacy_year&&' · '+row.legacy_year+' г.'}{row.prior_case&&<>
      {' · '}<bdi className="inline-block max-w-full">{row.prior_case}</bdi></>}
  </span>
}

export function hasClinicNumber(row) {
  return !!row.clinic_reference&&row.clinic_reference!==row.legacy_number?.replace(/^№\s*/,'')
}

// Measure the available panel, not the viewport or a table widened by
// optional columns. Changing the sidebar should not squeeze the same grid.
export function useRegisterWidth(active=true) {
  const ref=useRef(null)
  const [width,setWidth]=useState(0)
  useLayoutEffect(()=>{
    const node=ref.current
    if (!active||!node) return
    const measure=()=>setWidth(node.clientWidth)
    measure()
    const observer=new ResizeObserver(measure)
    observer.observe(node)
    return ()=>observer.disconnect()
  },[active])
  return [ref,width]
}

export function orderCaption(row) {
  const name=row.work?.name
  if (!name) return row.title
  const fold=s=>String(s??'').trim().replace(/\s+/g,' ').toLowerCase().replaceAll('ё','е')
  // The form suggests the first work followed by the number of other
  // constructions. Keep custom titles and search matches on another work.
  const title=fold(row.title)
  if (title===fold(name)||row.work.others>0&&title.replace(/ и еще \d+$/,'')===fold(name)) return ''
  return row.title
}

export function OrderWork({row,separate=false}) {
  const w=row.work
  if (!w) return null
  const line=[(separate||orderCaption(row))&&w.name,w.code,w.teeth,w.shade,w.others>0&&'ещё '+w.others].filter(Boolean)
  if (!line.length) return null
  return <div data-order-work="" className="mt-1 text-sm leading-5">{line.join(' · ')}</div>
}

// Kept in memory by the current workspace, scoped to the exact register URL.
// Only refocus after a fresh, authorised result. Never restore cached rows.
export function useOrderReturn(saved,here,rows) {
  const root=useRef(null)
  const fallback=useRef(null)
  const [outside,setOutside]=useState(null)
  function rememberRow(row,paid=false) {
    const link=root.current?.querySelector('[data-order-link="'+row.id+'"]')
    if (saved&&link) saved.current={id:row.id,number:row.number,top:link.getBoundingClientRect().top,here,paid}
  }
  function remember(event,row) {
    if (!saved||event.ctrlKey||event.metaKey||event.altKey||event.shiftKey||event.button!==0) return
    if (!event.target.closest('a[href]')) return
    rememberRow(row)
  }
  useEffect(()=>{
    if (!saved?.current) return
    if (saved.current.here!==here) { saved.current=null;return }
    if (!rows) return
    const frame=requestAnimationFrame(()=>{
      if (!root.current||!saved.current) return
      const {id,number,top,paid}=saved.current
      saved.current=null
      const link=root.current.querySelector('[data-order-link="'+id+'"]')
      if (!link) { setOutside({id,number,here,paid});return }
      link.focus({preventScroll:true})
      if (top>=0&&top<innerHeight-30) window.scrollBy(0,link.getBoundingClientRect().top-top)
      link.scrollIntoView({block:'nearest',inline:'nearest'})
    })
    return ()=>cancelAnimationFrame(frame)
  },[saved,here,rows])
  useEffect(()=>{setOutside(null)},[here])
  useEffect(()=>{fallback.current?.focus()},[outside])
  return {root,remember,rememberRow,fallback,clear:()=>setOutside(null),
    outside:outside?.here===here&&rows&&!rows.some(r=>r.id===outside.id)?outside:null}
}
