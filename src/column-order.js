import { useLayoutEffect } from 'react'
import { flushSync } from 'react-dom'

// Temporarily absent fields (filters, density, permissions) retain their places.
// Insert new fields next to the following known neighbour, in source order.
export function mergeOrder(saved,keys) {
  const result=[...new Set(saved)]
  for (let i=keys.length-1;i>=0;i--) {
    if (result.includes(keys[i])) continue
    const next=result.indexOf(keys[i+1])
    result.splice(next<0?result.length:next,0,keys[i])
  }
  return result
}

export function moveColumn(order,from,target,after) {
  if (from===target||!order.includes(from)||!order.includes(target)) return order
  const next=order.filter(key=>key!==from)
  next.splice(next.indexOf(target)+Number(after),0,from)
  return next
}

// Render in the same order in every row, including rows loaded after a search.
// Print and narrow card layouts use the original source order.
export function useTableOrder(setOrder,columns,cards) {
  const sequence=cards?'':columns.map(c=>c.index).join(',')
  useLayoutEffect(()=>{
    const next=sequence?sequence.split(',').map(Number):[]
    const changed=next.some((value,i)=>value!==i)
    const update=order=>setOrder(prev=>prev.length===order.length&&prev.every((n,i)=>n===order[i])?prev:order)
    if (!changed) {update([]);return}
    const media=window.matchMedia('print')
    const sync=()=>update(media.matches?[]:next)
    const before=()=>flushSync(()=>update([]))
    const after=()=>update(next)
    sync()
    media.addEventListener('change',sync)
    window.addEventListener('beforeprint',before)
    window.addEventListener('afterprint',after)
    return ()=>{
      media.removeEventListener('change',sync)
      window.removeEventListener('beforeprint',before)
      window.removeEventListener('afterprint',after)
    }
  },[setOrder,sequence])
}

const instructions='Перетащите заголовок или нажмите Alt и стрелку влево или вправо.'

export function useColumnDrag(table,visible,move,resizeDrag) {
  useLayoutEffect(()=>{
    if (visible.length<2) return
    const head=table.tHead
    let source=null
    let marker=null
    const column=event=>visible.find(c=>c.cell===event.target.closest('th'))
    function clearMarker() {
      if (marker) delete marker.dataset.columnDrop
      marker=null
    }
    function clear() {
      clearMarker()
      if (source) delete source.cell.dataset.columnDragging
      source=null
    }
    function start(event) {
      const col=column(event)
      if (!col||resizeDrag.current||event.target.closest('.column-grip')) {
        event.preventDefault()
        return
      }
      source=col
      event.dataTransfer.effectAllowed='move'
      event.dataTransfer.setData('application/x-dental-column','move')
      col.cell.dataset.columnDragging=''
    }
    function target(event) {
      const dest=column(event)
      if (!dest||dest===source) return null
      const box=dest.cell.getBoundingClientRect()
      const progress=(event.clientX-box.left)/box.width
      // At the centre, take the place of the hovered heading in either direction.
      const after=progress>.55||(progress>=.45&&visible.indexOf(source)<visible.indexOf(dest))
      return {dest,after}
    }
    function over(event) {
      if (!source) return
      event.preventDefault()
      const place=target(event)
      clearMarker()
      event.dataTransfer.dropEffect=place?'move':'none'
      if (!place) return
      marker=place.dest.cell
      marker.dataset.columnDrop=place.after?'after':'before'
    }
    function drop(event) {
      if (!source) return
      event.preventDefault()
      const place=target(event)
      const from=source
      clear()
      if (place) move(from,place.dest,place.after)
    }
    function leave(event) {
      if (!head.contains(event.relatedTarget)) clearMarker()
    }
    function keyboard(event) {
      if (!event.altKey||!['ArrowLeft','ArrowRight'].includes(event.key)) return
      const col=column(event)
      if (!col) return
      event.preventDefault()
      const after=event.key==='ArrowRight'
      const dest=visible[visible.indexOf(col)+(after?1:-1)]
      if (dest) move(col,dest,after)
    }
    const restore=visible.map(({cell})=>{
      const attrs=['draggable','title','tabindex','aria-keyshortcuts']
      const original=attrs.map(name=>cell.getAttribute(name))
      cell.draggable=true
      if (!cell.title) cell.title=instructions
      if (!cell.querySelector('button,a,input')&&!cell.hasAttribute('tabindex')) cell.tabIndex=0
      cell.setAttribute('aria-keyshortcuts','Alt+ArrowLeft Alt+ArrowRight')
      return ()=>attrs.forEach((name,i)=>original[i]===null?cell.removeAttribute(name):cell.setAttribute(name,original[i]))
    })
    const handlers={dragstart:start,dragover:over,dragleave:leave,drop,dragend:clear,keydown:keyboard}
    for (const [type,fn] of Object.entries(handlers)) head.addEventListener(type,fn)
    return ()=>{
      clear()
      for (const [type,fn] of Object.entries(handlers)) head.removeEventListener(type,fn)
      restore.forEach(fn=>fn())
    }
  },[table,visible,move,resizeDrag])
}
